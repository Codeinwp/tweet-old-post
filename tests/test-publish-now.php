<?php
/**
 * ROP publish now (instant sharing) queue tests.
 *
 * Covers the queue defects from issue #1102: stale entries expiring instead of
 * sharing, the drain batch size, orphaned entries, and edits of already
 * published posts re-queueing shares — plus regression guards for the sharing
 * paths that must keep working.
 *
 * @package     ROP
 * @subpackage  Tests
 */

require_once dirname( __FILE__ ) . '/helpers/class-setup-accounts.php';

/**
 * Test publish now queue behavior.
 */
class Test_RopPublishNow extends WP_UnitTestCase {

	/**
	 * The `rop_data` option before a test connected extra accounts.
	 *
	 * @var mixed
	 */
	private $rop_data_before = null;

	/**
	 * Init test accounts.
	 */
	public static function setUpBeforeClass(): void {
		Rop_InitAccounts::init();
	}

	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( 1 );
	}

	public function tearDown(): void {
		if ( null !== $this->rop_data_before ) {
			update_option( 'rop_data', $this->rop_data_before, false );
			$this->rop_data_before = null;
		}
		unset( $_POST['publish_now'], $_POST['publish_now_accounts'], $_POST['rop_publish_now_loaded'], $_POST['rop_publish_now_nonce'] );
		unset( $GLOBALS['post'] );
		parent::tearDown();
	}

	/**
	 * Create a published post queued for instant sharing.
	 *
	 * @param int  $age_seconds  How long ago the entry was queued.
	 * @param bool $with_history Whether to write the sharing history entry.
	 *
	 * @return int The post ID.
	 */
	private function queue_post( $age_seconds = 0, $with_history = true ) {
		$account_id = Rop_InitAccounts::get_account_id();
		$post_id    = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		update_post_meta( $post_id, 'rop_publish_now', 'yes' );
		update_post_meta( $post_id, 'rop_publish_now_status', 'queued' );
		update_post_meta( $post_id, 'rop_publish_now_accounts', array( $account_id => '' ) );

		if ( $with_history ) {
			update_post_meta(
				$post_id,
				'rop_publish_now_history',
				array(
					array(
						'account'   => $account_id,
						'service'   => 'twitter',
						'timestamp' => time() - $age_seconds,
						'status'    => 'queued',
					),
				)
			);
		}

		return $post_id;
	}

	/**
	 * Create an already published post and clear the throttling transient, so
	 * the next save runs `maybe_publish_now` for real.
	 *
	 * Publishing sets `rop_maybe_publish_now_<id>` for a minute; a later edit
	 * of an archive post — the scenario in #1102 — never sees it.
	 *
	 * @return int The post ID.
	 */
	private function published_post_ready_for_edit() {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		delete_transient( 'rop_maybe_publish_now_' . $post_id );

		return $post_id;
	}

	/**
	 * A freshly queued post ends up in the publish now queue.
	 */
	public function test_fresh_entry_is_queued() {
		$account_id = Rop_InitAccounts::get_account_id();
		$post_id    = $this->queue_post();

		$queue = ( new Rop_Queue_Model() )->build_queue_publish_now();

		$this->assertArrayHasKey( $account_id, $queue );
		$event = reset( $queue[ $account_id ] );
		$this->assertEquals( array( $post_id ), $event['post'] );
	}

	/**
	 * Entries older than the expiration threshold are dropped, marked expired
	 * and no longer reported as queued.
	 */
	public function test_stale_entry_expires_instead_of_sharing() {
		$post_id = $this->queue_post( 2 * DAY_IN_SECONDS );

		$queue = ( new Rop_Queue_Model() )->build_queue_publish_now();

		$this->assertEmpty( $queue, 'Stale entries must not be shared.' );
		$this->assertNotEquals( 'queued', get_post_meta( $post_id, 'rop_publish_now_status', true ) );

		$history = get_post_meta( $post_id, 'rop_publish_now_history', true );
		$this->assertEquals( 'expired', $history[0]['status'] );
	}

	/**
	 * The core symptom of #1102: a backlog of stale entries must not hold up
	 * the post that was just published.
	 */
	public function test_backlog_does_not_delay_fresh_post() {
		$account_id = Rop_InitAccounts::get_account_id();

		for ( $i = 0; $i < 3; $i ++ ) {
			$this->queue_post( 60 * DAY_IN_SECONDS );
		}
		$fresh_id = $this->queue_post();

		$queue = ( new Rop_Queue_Model() )->build_queue_publish_now();

		$this->assertCount( 1, $queue[ $account_id ], 'Only the fresh post may be shared.' );
		$event = reset( $queue[ $account_id ] );
		$this->assertEquals( array( $fresh_id ), $event['post'] );
	}

	/**
	 * The expiration threshold is filterable.
	 */
	public function test_expiration_is_filterable() {
		$this->queue_post( HOUR_IN_SECONDS );

		add_filter(
			'rop_publish_now_expiration',
			function () {
				return 10 * MINUTE_IN_SECONDS;
			}
		);

		$queue = ( new Rop_Queue_Model() )->build_queue_publish_now();

		$this->assertEmpty( $queue );
	}

	/**
	 * Legacy entries without a sharing history are stale by definition.
	 */
	public function test_entry_without_history_expires() {
		$post_id = $this->queue_post( 0, false );

		$queue = ( new Rop_Queue_Model() )->build_queue_publish_now();

		$this->assertEmpty( $queue );
		$this->assertNotEquals( 'queued', get_post_meta( $post_id, 'rop_publish_now_status', true ) );
	}

	/**
	 * Entries without accounts are skipped AND their status is cleared, so
	 * they do not linger as queued forever.
	 */
	public function test_orphan_entry_clears_status() {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_post_meta( $post_id, 'rop_publish_now', 'yes' );
		update_post_meta( $post_id, 'rop_publish_now_status', 'queued' );

		$queue = ( new Rop_Queue_Model() )->build_queue_publish_now();

		$this->assertEmpty( $queue );
		$this->assertNotEquals( 'queued', get_post_meta( $post_id, 'rop_publish_now_status', true ) );
	}

	/**
	 * An orphaned entry must also retire its history rows. The editor treats a
	 * `queued` history row as an active share regardless of the top level
	 * status, so leaving one behind spins the sidebar forever.
	 */
	public function test_orphan_entry_retires_history() {
		$post_id = $this->queue_post();
		delete_post_meta( $post_id, 'rop_publish_now_accounts' );

		( new Rop_Queue_Model() )->build_queue_publish_now();

		$history = get_post_meta( $post_id, 'rop_publish_now_history', true );
		$statuses = wp_list_pluck( is_array( $history ) ? $history : array(), 'status' );
		$this->assertNotContains( 'queued', $statuses );
	}

	/**
	 * A full batch schedules another drain, so a fresh post sitting behind a
	 * backlog bigger than one batch is not stranded.
	 */
	public function test_full_batch_schedules_another_pass() {
		add_filter( 'rop_publish_now_batch_size', function () {
			return 2;
		} );

		for ( $i = 0; $i < 3; $i ++ ) {
			$this->queue_post();
		}

		wp_clear_scheduled_hook( 'rop_cron_job_publish_now' );
		( new Rop_Queue_Model() )->build_queue_publish_now();

		$this->assertNotFalse(
			wp_next_scheduled( 'rop_cron_job_publish_now' ),
			'A full batch must schedule a follow-up drain.'
		);
	}

	/**
	 * A partial batch means the queue is drained, so nothing is rescheduled.
	 */
	public function test_partial_batch_does_not_reschedule() {
		add_filter( 'rop_publish_now_batch_size', function () {
			return 10;
		} );

		$this->queue_post();

		wp_clear_scheduled_hook( 'rop_cron_job_publish_now' );
		( new Rop_Queue_Model() )->build_queue_publish_now();

		$this->assertFalse( wp_next_scheduled( 'rop_cron_job_publish_now' ) );
	}

	/**
	 * The drain batch is not capped by the site posts_per_page option
	 * (WP_Query ignores the numberposts argument the query used to pass).
	 */
	public function test_batch_size_exceeds_posts_per_page_option() {
		$account_id     = Rop_InitAccounts::get_account_id();
		$posts_per_page = (int) get_option( 'posts_per_page' );
		$count          = $posts_per_page + 5;

		for ( $i = 0; $i < $count; $i ++ ) {
			$this->queue_post();
		}

		$queue = ( new Rop_Queue_Model() )->build_queue_publish_now();

		$this->assertCount( $count, $queue[ $account_id ] );
	}

	/**
	 * Editing an already-published post must not queue a share from leftover
	 * meta.
	 */
	public function test_editing_published_post_does_not_requeue() {
		$account_id = Rop_InitAccounts::get_account_id();
		$post_id    = $this->published_post_ready_for_edit();

		// Leftover meta from a share that never drained.
		update_post_meta( $post_id, 'rop_publish_now', 'yes' );
		update_post_meta( $post_id, 'rop_publish_now_accounts', array( $account_id => '' ) );

		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Routine edit',
			)
		);

		$this->assertNotEquals( 'queued', get_post_meta( $post_id, 'rop_publish_now_status', true ) );
		$this->assertEmpty( get_post_meta( $post_id, 'rop_publish_now_history', true ) );
	}

	/**
	 * Publishing a draft with instant sharing enabled still queues the share.
	 */
	public function test_publishing_draft_queues_share() {
		$account_id = Rop_InitAccounts::get_account_id();
		$post_id    = self::factory()->post->create( array( 'post_status' => 'draft' ) );

		update_post_meta( $post_id, 'rop_publish_now', 'yes' );
		update_post_meta( $post_id, 'rop_publish_now_accounts', array( $account_id => '' ) );

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		$this->assertEquals( 'queued', get_post_meta( $post_id, 'rop_publish_now_status', true ) );

		$history = get_post_meta( $post_id, 'rop_publish_now_history', true );
		$this->assertEquals( 'queued', $history[0]['status'] );
		$this->assertEquals( $account_id, $history[0]['account'] );
	}

	/**
	 * A scheduled post going live still queues the share.
	 */
	public function test_scheduled_post_going_live_queues_share() {
		$account_id = Rop_InitAccounts::get_account_id();
		$post_id    = self::factory()->post->create(
			array(
				'post_status' => 'future',
				'post_date'   => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
			)
		);

		update_post_meta( $post_id, 'rop_publish_now', 'yes' );
		update_post_meta( $post_id, 'rop_publish_now_accounts', array( $account_id => '' ) );

		wp_publish_post( $post_id );

		$this->assertEquals( 'queued', get_post_meta( $post_id, 'rop_publish_now_status', true ) );
	}

	/**
	 * A cron-published scheduled post still queues the share when a racing
	 * request has put the pre-publish copy back in the object cache.
	 */
	public function test_scheduled_post_shares_with_stale_status_cache(): void {
		$account_id = Rop_InitAccounts::get_account_id();
		$post_id    = self::factory()->post->create(
			array(
				'post_status' => 'future',
				'post_date'   => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
			)
		);

		update_post_meta( $post_id, 'rop_publish_now', 'yes' );
		update_post_meta( $post_id, 'rop_publish_now_accounts', array( $account_id => '' ) );

		$cache_stale_copy = static function ( string $new_status, string $old_status, WP_Post $post ): void {
			$stale              = clone $post;
			$stale->post_status = $old_status;
			wp_cache_set( $post->ID, $stale, 'posts' );
		};

		wp_set_current_user( 0 );
		add_filter( 'wp_doing_cron', '__return_true' );
		add_action( 'transition_post_status', $cache_stale_copy, 5, 3 );

		wp_publish_post( $post_id );

		remove_action( 'transition_post_status', $cache_stale_copy, 5 );
		remove_filter( 'wp_doing_cron', '__return_true' );
		clean_post_cache( $post_id );

		$this->assertSame( 'queued', get_post_meta( $post_id, 'rop_publish_now_status', true ) );
	}

	/**
	 * The Classic Editor metabox is an explicit opt-in, so submitting it on an
	 * already-published post must still share.
	 */
	public function test_explicit_metabox_submit_shares_published_post() {
		$account_id = Rop_InitAccounts::get_account_id();
		$post_id    = $this->published_post_ready_for_edit();

		$_POST['publish_now']          = '1';
		$_POST['publish_now_accounts'] = array( $account_id );

		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Deliberate re-share',
			)
		);

		$this->assertEquals( 'queued', get_post_meta( $post_id, 'rop_publish_now_status', true ) );
	}

	/**
	 * The Classic metabox stays checked while a share is pending, so ordinary
	 * saves of such a post keep submitting `publish_now`. That must not refresh
	 * the queue timestamp, or a long-stalled entry would never expire.
	 */
	public function test_saving_a_pending_share_does_not_refresh_its_timestamp() {
		$post_id = $this->queue_post( 5 * DAY_IN_SECONDS );
		delete_transient( 'rop_maybe_publish_now_' . $post_id );

		$history  = get_post_meta( $post_id, 'rop_publish_now_history', true );
		$queued_at = $history[0]['timestamp'];

		$_POST['publish_now']          = '1';
		$_POST['publish_now_accounts'] = array( Rop_InitAccounts::get_account_id() );

		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Routine edit while queued',
			)
		);

		$history = get_post_meta( $post_id, 'rop_publish_now_history', true );
		$this->assertEquals( $queued_at, $history[0]['timestamp'], 'The queue timestamp must not be refreshed.' );

		// And it must therefore still expire rather than be shared.
		$this->assertEmpty( ( new Rop_Queue_Model() )->build_queue_publish_now() );
	}

	/**
	 * The Block Editor re-share button posts to the REST share endpoint, which
	 * fires `rop_publish_now_instant_share`. That path must keep sharing
	 * already-published posts.
	 */
	public function test_reshare_action_shares_published_post() {
		$account_id = Rop_InitAccounts::get_account_id();
		$post_id    = $this->published_post_ready_for_edit();

		update_post_meta( $post_id, 'rop_publish_now', 'yes' );
		update_post_meta( $post_id, 'rop_publish_now_accounts', array( $account_id => '' ) );

		do_action( 'rop_publish_now_instant_share', $post_id, true );

		$this->assertEquals( 'queued', get_post_meta( $post_id, 'rop_publish_now_status', true ) );
	}

	/**
	 * The REST callback must not let an Editor or Contributor queue a post that
	 * they cannot edit, even though the route itself is available to editors.
	 */
	public function test_reshare_rest_callback_rejects_post_without_edit_access() {
		$owner_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$user_id  = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$post_id  = self::factory()->post->create(
			array(
				'post_author' => $owner_id,
				'post_status' => 'publish',
			)
		);
		wp_set_current_user( $user_id );

		$request = new WP_REST_Request( 'POST', '/tweet-old-post/v8/share/' . $post_id );
		$request->set_param( 'id', $post_id );
		$request->set_body(
			wp_json_encode(
				array(
					'rop_publish_now_accounts' => array( Rop_InitAccounts::get_account_id() => '' ),
				)
			)
		);
		$publish_now_before = get_post_meta( $post_id, 'rop_publish_now', true );
		$accounts_before    = get_post_meta( $post_id, 'rop_publish_now_accounts', true );

		$response = ( new Rop_Rest_Api() )->share( $request );

		$this->assertWPError( $response );
		$this->assertSame( 403, $response->get_error_data()['status'] );
		$this->assertSame( $publish_now_before, get_post_meta( $post_id, 'rop_publish_now', true ) );
		$this->assertSame( $accounts_before, get_post_meta( $post_id, 'rop_publish_now_accounts', true ) );
	}

	/**
	 * The metabox checkbox is not pre-checked when editing a published post
	 * that has no share pending — this is what re-queued the archive content.
	 */
	public function test_metabox_not_prechecked_on_published_post() {
		$GLOBALS['post'] = get_post( self::factory()->post->create( array( 'post_status' => 'publish' ) ) );

		$attributes = ( new Rop_Admin() )->publish_now_attributes( array() );

		$this->assertFalse( $attributes['action'] );
	}

	/**
	 * A published post whose share is still pending keeps the box checked.
	 */
	public function test_metabox_prechecked_while_share_pending() {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_post_meta( $post_id, 'rop_publish_now', 'yes' );

		$GLOBALS['post'] = get_post( $post_id );

		$attributes = ( new Rop_Admin() )->publish_now_attributes( array() );

		$this->assertTrue( $attributes['action'] );
	}

	/**
	 * Drafts keep the "instant share by default" behaviour.
	 */
	public function test_metabox_prechecked_on_draft() {
		$GLOBALS['post'] = get_post( self::factory()->post->create( array( 'post_status' => 'draft' ) ) );

		$attributes = ( new Rop_Admin() )->publish_now_attributes( array() );

		$this->assertTrue( $attributes['action'] );
	}

	/**
	 * Saving a draft from the Classic metabox with the share box unticked keeps the
	 * default account selection for when the box is ticked later (#1134).
	 */
	public function test_draft_saved_without_share_keeps_default_accounts() {
		$account_id = Rop_InitAccounts::get_account_id();
		$admin      = new Rop_Admin();
		$admin->register_meta();
		$post_id = self::factory()->post->create( array( 'post_status' => 'draft' ) );

		$_POST['rop_publish_now_nonce'] = wp_create_nonce( 'rop_publish_now_nonce' );
		$admin->maybe_publish_now( $post_id );

		$GLOBALS['post'] = get_post( $post_id );
		$attributes      = $admin->publish_now_attributes( array() );

		$this->assertArrayHasKey( $account_id, $attributes['page_active_accounts'] );
	}

	/**
	 * A selection saved earlier survives a draft save with the share box unticked.
	 */
	public function test_draft_saved_without_share_keeps_saved_selection() {
		$admin   = new Rop_Admin();
		$post_id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		update_post_meta( $post_id, 'rop_publish_now_accounts', array( 'facebook_1_1' => 'Custom message' ) );

		$_POST['rop_publish_now_nonce'] = wp_create_nonce( 'rop_publish_now_nonce' );
		$admin->maybe_publish_now( $post_id );

		$GLOBALS['post'] = get_post( $post_id );
		$attributes      = $admin->publish_now_attributes( array() );

		$this->assertSame( array( 'facebook_1_1' => 'Custom message' ), $attributes['page_active_accounts'] );
	}

	/**
	 * Register the plugin meta with exactly one share variation sanitizer.
	 *
	 * The test case unregisters meta keys between tests while restoring hooks,
	 * so a sanitizer can be left over or missing; neither must hide the result.
	 */
	private function register_share_variations_meta() {
		remove_all_filters( 'sanitize_post_meta_rop_custom_messages_group' );
		unregister_meta_key( 'post', 'rop_custom_messages_group' );
		( new Rop_Admin() )->register_meta();
	}

	/**
	 * Store share variations through the registered meta sanitizer.
	 *
	 * @param mixed $messages The raw meta value.
	 *
	 * @return mixed The stored meta value.
	 */
	private function store_share_variations( $messages ) {
		$this->register_share_variations_meta();
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, 'rop_custom_messages_group', $messages );

		return get_post_meta( $post_id, 'rop_custom_messages_group', true );
	}

	/**
	 * Build the shared text for a post whose only share variation is given.
	 *
	 * @param string $description The variation text.
	 *
	 * @return string The shared text.
	 */
	private function share_variation( $description ) {
		$settings      = new Rop_Settings_Model();
		$settings_data = $settings->get_settings();
		$settings_data['custom_messages'] = true;
		$settings->save_settings( $settings_data );
		$this->register_share_variations_meta();
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, 'rop_custom_messages_group', array( array( 'rop_custom_description' => $description ) ) );

		$helper = new Rop_Post_Format_Helper();
		$helper->set_post_format( Rop_InitAccounts::get_account_id() );
		$content = $helper->build_content( $post_id );

		return $content['display_content'];
	}

	/**
	 * Share variations are social-network text and must be normalized as text
	 * when they cross the post-meta boundary.
	 */
	public function test_custom_share_messages_are_stored_as_plain_text() {
		$this->assertSame(
			array(
				array( 'rop_custom_description' => "A useful update\n" ),
			),
			$this->store_share_variations(
				array(
					array( 'rop_custom_description' => "A <strong>useful</strong> update\n<script>globalThis.rop = 1;</script>" ),
				)
			)
		);
	}

	/**
	 * A tag split around another tag is still removed.
	 */
	public function test_custom_share_messages_strip_tag_rebuilt_from_fragments() {
		$this->assertSame(
			array(
				array( 'rop_custom_description' => 'Before  after' ),
			),
			$this->store_share_variations(
				array(
					array( 'rop_custom_description' => 'Before <<b>script> after' ),
				)
			)
		);
	}

	/**
	 * Entries that are not variations are dropped and the list is re-indexed.
	 */
	public function test_custom_share_messages_drop_entries_without_text() {
		$this->assertSame(
			array(
				array( 'rop_custom_description' => 'ok' ),
			),
			$this->store_share_variations(
				array(
					'junk',
					array( 'other' => 'x' ),
					array( 'rop_custom_description' => array( 'nested' ) ),
					array( 'rop_custom_description' => 'ok' ),
				)
			)
		);
	}

	/**
	 * A value that is not a list stores an empty list.
	 */
	public function test_custom_share_messages_non_list_is_stored_empty() {
		$this->assertSame( array(), $this->store_share_variations( 'junk' ) );
	}

	/**
	 * Text, a "<" that opens no tag, ampersands, entities typed as text, percent-encoded
	 * sequences and edge whitespace are stored as typed.
	 */
	public function test_custom_share_messages_keep_typed_text() {
		$typed = "  We <3 our customers & friends -> shop now\nPrice <50 and >20\nI </3 Mondays -> coffee\n50%2F off at https://example.com/caf%C3%A9\nWrite &lt;b&gt; here, \"quoted\" 'text'\nends with a <b\n";

		$this->assertSame(
			array( array( 'rop_custom_description' => $typed ) ),
			$this->store_share_variations( array( array( 'rop_custom_description' => $typed ) ) )
		);
	}

	/**
	 * The block editor reads back the variation it saved, as typed.
	 */
	public function test_custom_share_message_round_trips_through_rest_api() {
		$this->register_share_variations_meta();
		$post_id = self::factory()->post->create();
		$typed   = 'We <3 our customers & friends';

		$save = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
		$save->set_body_params( array( 'meta' => array( 'rop_custom_messages_group' => array( array( 'rop_custom_description' => $typed ) ) ) ) );
		$this->assertSame( 200, rest_do_request( $save )->get_status() );

		$read = new WP_REST_Request( 'GET', '/wp/v2/posts/' . $post_id );
		$read->set_param( 'context', 'edit' );
		$data = rest_do_request( $read )->get_data();

		$this->assertSame( array( array( 'rop_custom_description' => $typed ) ), $data['meta']['rop_custom_messages_group'] );
	}

	/**
	 * A variation is shared without its tags, and a lone "<" and an ampersand are shared as typed.
	 */
	public function test_custom_share_message_keeps_less_than_sign_when_shared() {
		$this->assertSame( 'We <3 our customers & friends', $this->share_variation( '<em>We</em> <3 our customers & friends' ) );
	}

	/**
	 * A variation that contains an entity typed as text is shared unchanged.
	 */
	public function test_custom_share_message_keeps_typed_entity_when_shared() {
		$this->assertStringContainsString( 'Write &lt;b&gt; here', $this->share_variation( 'Write &lt;b&gt; here' ) );
	}

	/**
	 * Connect two more active accounts to the test service.
	 *
	 * @return array{0: string, 1: string} The new account IDs.
	 */
	private function connect_extra_accounts(): array {
		$this->rop_data_before = get_option( 'rop_data' );

		$service_key = Rop_InitAccounts::ROP_TEST_SERVICE_NAME . '_' . Rop_InitAccounts::ROP_TEST_SERVICE_ID;
		$defaults    = ( new Rop_Services_Factory() )->build( 'twitter' )->user_default;
		$accounts    = array();
		foreach ( array( Rop_InitAccounts::ROP_TEST_ACCOUNT_ID, 'extra1', 'extra2' ) as $id ) {
			$accounts[] = wp_parse_args(
				array(
					'account' => 'test account ' . $id,
					'user'    => '@' . $id,
					'id'      => $id,
					'service' => 'twitter',
				),
				$defaults
			);
		}

		( new Rop_Services_Model() )->add_authenticated_service(
			array(
				$service_key => array(
					'id'                 => Rop_InitAccounts::ROP_TEST_SERVICE_ID,
					'service'            => 'twitter',
					'credentials'        => array(),
					'public_credentials' => false,
					'available_accounts' => $accounts,
				),
			)
		);

		return array( $service_key . '_extra1', $service_key . '_extra2' );
	}

	/**
	 * Share a published post through the REST share endpoint.
	 *
	 * @param int                  $post_id  The post ID.
	 * @param array<string, mixed> $accounts Custom messages, keyed by account ID.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	private function rest_share( int $post_id, array $accounts ) {
		$request = new WP_REST_Request( 'POST', '/tweet-old-post/v8/share/' . $post_id );
		$request->set_param( 'id', $post_id );
		$request->set_body( wp_json_encode( array( 'rop_publish_now_accounts' => $accounts ) ) );

		return ( new Rop_Rest_Api() )->share( $request );
	}

	/**
	 * Two publish-share abilities run before the cron both get shared, and a
	 * selection left over from an earlier save is not shared with them.
	 */
	public function test_successive_ability_shares_keep_earlier_accounts(): void {
		$first   = Rop_InitAccounts::get_account_id();
		$extra   = $this->connect_extra_accounts();
		$post_id = $this->published_post_ready_for_edit();
		update_post_meta( $post_id, 'rop_publish_now_accounts', array( $extra[1] => '' ) );

		$abilities = new Rop_Abilities();
		$this->assertSame( 'queued', $abilities->publish_share( array( 'post_id' => $post_id, 'account_id' => $first ) )['status'] );
		$this->assertSame( 'queued', $abilities->publish_share( array( 'post_id' => $post_id, 'account_id' => $extra[0], 'message' => 'Second' ) )['status'] );

		$queue = ( new Rop_Queue_Model() )->build_queue_publish_now();

		$this->assertEqualsCanonicalizing( array( $first, $extra[0] ), array_keys( $queue ) );
		$this->assertSame( 'Second', reset( $queue[ $extra[0] ] )['custom_instant_share_message'] );
	}

	/**
	 * Two REST shares sent before the cron both get shared.
	 */
	public function test_successive_rest_shares_keep_earlier_accounts(): void {
		$first   = Rop_InitAccounts::get_account_id();
		$extra   = $this->connect_extra_accounts();
		$post_id = $this->published_post_ready_for_edit();

		$this->assertTrue( $this->rest_share( $post_id, array( $first => '' ) )->get_data()['success'] );
		$this->assertTrue( $this->rest_share( $post_id, array( $extra[0] => '' ) )->get_data()['success'] );

		$queue = ( new Rop_Queue_Model() )->build_queue_publish_now();

		$this->assertEqualsCanonicalizing( array( $first, $extra[0] ), array_keys( $queue ) );
	}

	/**
	 * Whether the per-post instant share lock is free right now.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return string|null '1' when free, '0' when held.
	 */
	private function share_lock_is_free( int $post_id ): ?string {
		global $wpdb;

		return $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', 'rop_publish_now_' . md5( 'wptests_' . $post_id ) ) );
	}

	/**
	 * A share request keeps other requests and the cron out of the pending
	 * accounts until it has queued them, and lets them in afterwards.
	 */
	public function test_share_request_holds_the_post_lock_while_queueing(): void {
		$post_id   = $this->published_post_ready_for_edit();
		$lock_free = array();
		$probe     = function () use ( $post_id, &$lock_free ): void {
			$lock_free[] = $this->share_lock_is_free( $post_id );
		};
		add_action( 'rop_publish_now_instant_share', $probe, 0 );

		$this->rest_share( $post_id, array( Rop_InitAccounts::get_account_id() => '' ) );
		remove_action( 'rop_publish_now_instant_share', $probe, 0 );

		$this->assertSame( array( '0' ), $lock_free );
		$this->assertSame( '1', $this->share_lock_is_free( $post_id ) );
	}

	/**
	 * The cron takes a post's pending accounts under the same lock, so a share
	 * request landing at that moment is not deleted unseen.
	 */
	public function test_cron_drain_takes_pending_accounts_under_the_post_lock(): void {
		$post_id   = $this->queue_post();
		$lock_free = array();
		$probe     = function ( $meta_ids, $object_id, $meta_key ) use ( $post_id, &$lock_free ): void {
			if ( $post_id === $object_id && 'rop_publish_now_accounts' === $meta_key ) {
				$lock_free[] = $this->share_lock_is_free( $post_id );
			}
		};
		add_action( 'delete_post_meta', $probe, 10, 3 );

		( new Rop_Queue_Model() )->build_queue_publish_now();
		remove_action( 'delete_post_meta', $probe, 10 );

		$this->assertSame( array( '0' ), $lock_free );
		$this->assertSame( '1', $this->share_lock_is_free( $post_id ) );
	}

	/**
	 * Recording a share result rewrites the history under the post lock, so a
	 * share queued meanwhile keeps its queued entry and the post is not marked done.
	 */
	public function test_history_update_holds_the_post_lock(): void {
		$post_id   = $this->queue_post();
		$lock_free = array();
		$probe     = function ( $meta_id, $object_id, $meta_key ) use ( $post_id, &$lock_free ): void {
			if ( $post_id === $object_id && 'rop_publish_now_history' === $meta_key ) {
				$lock_free[] = $this->share_lock_is_free( $post_id );
			}
		};
		add_action( 'update_post_meta', $probe, 10, 3 );

		( new Rop_Admin() )->update_publish_now_history(
			$post_id,
			array(
				'account'   => Rop_InitAccounts::get_account_id(),
				'service'   => 'twitter',
				'timestamp' => time(),
				'status'    => 'success',
			)
		);
		remove_action( 'update_post_meta', $probe, 10 );

		$this->assertSame( array( '0' ), $lock_free );
		$this->assertSame( '1', $this->share_lock_is_free( $post_id ) );
	}

	/**
	 * A share sent after the earlier one expired does not bring it back.
	 */
	public function test_new_share_does_not_revive_an_expired_share(): void {
		$extra   = $this->connect_extra_accounts();
		$post_id = $this->queue_post( 2 * DAY_IN_SECONDS );

		$this->assertTrue( $this->rest_share( $post_id, array( $extra[0] => '' ) )->get_data()['success'] );

		$this->assertSame( array( $extra[0] ), array_keys( ( new Rop_Queue_Model() )->build_queue_publish_now() ) );
		$history = get_post_meta( $post_id, 'rop_publish_now_history', true );
		$this->assertSame( 'expired', $history[0]['status'] );
	}

	/**
	 * A share request with one message that is not text is refused, and nothing is stored for any account.
	 */
	public function test_share_request_refuses_a_message_that_is_not_text(): void {
		$post_id = $this->published_post_ready_for_edit();

		$extra    = $this->connect_extra_accounts();
		$response = $this->rest_share( $post_id, array( $extra[0] => 'Valid', $extra[1] => array( 'x' ) ) );

		$this->assertWPError( $response );
		$this->assertSame( 'rop_invalid_share_message', $response->get_error_code() );
		$this->assertSame( 400, $response->get_error_data()['status'] );
		$this->assertFalse( metadata_exists( 'post', $post_id, 'rop_publish_now_accounts' ) );
		$this->assertNotSame( 'yes', get_post_meta( $post_id, 'rop_publish_now', true ) );
	}

	/**
	 * A stored message that is not text counts as no message, and the other messages are kept.
	 */
	public function test_drain_finishes_a_stored_message_that_is_not_text(): void {
		$account_id = Rop_InitAccounts::get_account_id();
		$expected   = array();
		foreach ( array( array( array( 'x' ), '' ), array( '0', '' ), array( 'Second', 'Second' ) ) as list( $stored, $shared ) ) {
			$post_id              = $this->queue_post();
			$expected[ $post_id ] = $shared;
			update_post_meta( $post_id, 'rop_publish_now_accounts', array( $account_id => $stored ) );
		}
		$messages = array();
		$record   = static function ( $message, $event ) use ( &$messages ) {
			$messages[ $event['post'][0] ] = $message;
			return $message;
		};
		add_filter( 'rop_instant_share_message', $record, 10, 2 );
		add_filter( 'pre_http_request', array( $this, 'block_http' ) );

		( new Rop_Admin() )->rop_cron_job_publish_now();
		remove_filter( 'pre_http_request', array( $this, 'block_http' ) );
		remove_filter( 'rop_instant_share_message', $record, 10 );

		$this->assertEquals( $expected, $messages );
		foreach ( array_keys( $expected ) as $post_id ) {
			$this->assertSame( 'done', get_post_meta( $post_id, 'rop_publish_now_status', true ) );
		}
	}

	/**
	 * An account removed before the cron runs gets an error result, and the
	 * other accounts of the run still get theirs.
	 */
	public function test_drain_records_a_result_for_a_removed_account(): void {
		$account_id = Rop_InitAccounts::get_account_id();
		$removed    = 'twitter_removed_1';
		$post_id    = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$queued     = array();
		foreach ( array( $removed, $account_id ) as $id ) {
			$queued[] = array(
				'account'   => $id,
				'service'   => 'twitter',
				'timestamp' => time(),
				'status'    => 'queued',
			);
		}
		update_post_meta( $post_id, 'rop_publish_now', 'yes' );
		update_post_meta( $post_id, 'rop_publish_now_status', 'queued' );
		update_post_meta( $post_id, 'rop_publish_now_accounts', array( $removed => '', $account_id => '' ) );
		update_post_meta( $post_id, 'rop_publish_now_history', $queued );
		add_filter( 'pre_http_request', array( $this, 'block_http' ) );

		( new Rop_Admin() )->rop_cron_job_publish_now();
		remove_filter( 'pre_http_request', array( $this, 'block_http' ) );

		$history = get_post_meta( $post_id, 'rop_publish_now_history', true );
		$this->assertSame( 'error', $history[0]['status'] );
		$this->assertNotSame( 'queued', $history[1]['status'] );
		$this->assertSame( 'done', get_post_meta( $post_id, 'rop_publish_now_status', true ) );
	}

	/**
	 * Answer outgoing requests without the network.
	 *
	 * @return WP_Error
	 */
	public function block_http(): WP_Error {
		return new WP_Error( 'http_blocked', 'Blocked in tests.' );
	}

	/**
	 * An account shared to again while the cron is sending its earlier share
	 * is shared again by the next run.
	 */
	public function test_share_sent_during_the_drain_is_shared_by_the_next_run(): void {
		$account_id = Rop_InitAccounts::get_account_id();
		$post_id    = $this->queue_post();
		( new Rop_Queue_Model() )->build_queue_publish_now();

		$this->assertTrue( $this->rest_share( $post_id, array( $account_id => 'Again' ) )->get_data()['success'] );
		( new Rop_Admin() )->update_publish_now_history(
			$post_id,
			array(
				'account'   => $account_id,
				'service'   => 'twitter',
				'timestamp' => time(),
				'status'    => 'success',
			)
		);

		$queue = ( new Rop_Queue_Model() )->build_queue_publish_now();
		$this->assertArrayHasKey( $account_id, $queue );
		$this->assertSame( 'Again', reset( $queue[ $account_id ] )['custom_instant_share_message'] );
	}

	/**
	 * Saving the post from an editor opened before a share does not undo the share.
	 */
	public function test_editor_save_with_stale_meta_keeps_the_pending_share(): void {
		( new Rop_Admin() )->register_meta();
		$account_id = Rop_InitAccounts::get_account_id();
		$post_id    = $this->queue_post();

		$save = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
		$save->set_body_params(
			array(
				'title' => 'Edited',
				'meta'  => array(
					'rop_publish_now'          => 'no',
					'rop_publish_now_accounts' => new stdClass(),
					'rop_publish_now_status'   => 'pending',
					'rop_publish_now_history'  => array(),
				),
			)
		);
		$this->assertSame( 200, rest_do_request( $save )->get_status() );

		$this->assertSame( 'Edited', get_the_title( $post_id ) );
		$this->assertSame( 'queued', get_post_meta( $post_id, 'rop_publish_now_status', true ) );
		$this->assertArrayHasKey( $account_id, ( new Rop_Queue_Model() )->build_queue_publish_now() );
	}

	/**
	 * Hold a post's instant share lock from another database connection, as a concurrent request would.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return wpdb The connection holding the lock; close it to release the lock.
	 */
	private function hold_share_lock_elsewhere( int $post_id ): wpdb {
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', 'rop_publish_now_' . md5( 'wptests_' . $post_id ) ) );

		return $other;
	}

	/**
	 * A share is refused, not run unlocked, while another request holds the post.
	 */
	public function test_share_is_refused_while_another_request_holds_the_post(): void {
		$post_id = $this->published_post_ready_for_edit();
		$other   = $this->hold_share_lock_elsewhere( $post_id );

		$response = $this->rest_share( $post_id, array( Rop_InitAccounts::get_account_id() => '' ) );
		$other->close();

		$this->assertWPError( $response );
		$this->assertSame( 'rop_share_busy', $response->get_error_code() );
		$this->assertNotSame( 'queued', get_post_meta( $post_id, 'rop_publish_now_status', true ) );
	}

	/**
	 * The lock still works when the table prefix is long.
	 */
	public function test_lock_is_taken_with_a_long_table_prefix(): void {
		global $wpdb;

		$prefix      = $wpdb->prefix;
		$long_prefix = str_repeat( 'p', 60 );
		$wpdb->prefix = $long_prefix;
		try {
			$lock_free = Rop_Queue_Model::with_publish_now_lock(
				7,
				function () use ( $wpdb, $long_prefix ) {
					return $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', 'rop_publish_now_' . md5( $long_prefix . '7' ) ) );
				},
				'__return_null'
			);
		} finally {
			$wpdb->prefix = $prefix;
		}

		$this->assertSame( '0', $lock_free );
	}

	/**
	 * A share to an unpublished post is refused instead of reported as shared.
	 */
	public function test_rest_share_refuses_an_unpublished_post(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'draft' ) );

		$response = $this->rest_share( $post_id, array( Rop_InitAccounts::get_account_id() => '' ) );

		$this->assertWPError( $response );
		$this->assertSame( 400, $response->get_error_data()['status'] );
	}

	/**
	 * Publishing a post queues its share under the post lock.
	 */
	public function test_publishing_queues_the_share_under_the_post_lock(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		update_post_meta( $post_id, 'rop_publish_now', 'yes' );
		update_post_meta( $post_id, 'rop_publish_now_accounts', array( Rop_InitAccounts::get_account_id() => '' ) );
		$lock_free = array();
		$probe     = function ( $object_id, $meta_key ) use ( $post_id, &$lock_free ): void {
			if ( $post_id === $object_id && 'rop_publish_now_status' === $meta_key ) {
				$lock_free[] = $this->share_lock_is_free( $post_id );
			}
		};
		add_action( 'add_post_meta', $probe, 10, 2 );

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);
		remove_action( 'add_post_meta', $probe, 10 );

		$this->assertSame( array( '0' ), $lock_free );
	}

	/**
	 * Recording history while a share is queued reuses the share's lock instead
	 * of taking it again, which older MySQL versions would free early.
	 */
	public function test_nested_history_write_reuses_the_share_lock(): void {
		$post_id   = $this->published_post_ready_for_edit();
		$get_locks = 0;
		$count     = function ( $query ) use ( &$get_locks ) {
			if ( false !== strpos( $query, 'GET_LOCK(' ) ) {
				++$get_locks;
			}

			return $query;
		};
		add_filter( 'query', $count );

		$this->rest_share( $post_id, array( Rop_InitAccounts::get_account_id() => '' ) );
		remove_filter( 'query', $count );

		$this->assertSame( 1, $get_locks );
	}

	/**
	 * The publish-share ability reports a busy post instead of a generic failure.
	 */
	public function test_ability_share_reports_busy_lock(): void {
		$post_id = $this->published_post_ready_for_edit();
		$other   = $this->hold_share_lock_elsewhere( $post_id );

		$result = ( new Rop_Abilities() )->publish_share(
			array(
				'post_id'    => $post_id,
				'account_id' => Rop_InitAccounts::get_account_id(),
			)
		);
		$other->close();

		$this->assertWPError( $result );
		$this->assertSame( 'rop_share_busy', $result->get_error_code() );
	}

	/**
	 * A share for another account does not keep an older pending account alive
	 * past its own cutoff.
	 */
	public function test_new_share_does_not_extend_an_older_pending_account(): void {
		$first   = Rop_InitAccounts::get_account_id();
		$extra   = $this->connect_extra_accounts();
		$post_id = $this->queue_post( 23 * HOUR_IN_SECONDS );

		$this->assertTrue( $this->rest_share( $post_id, array( $extra[0] => '' ) )->get_data()['success'] );

		$expiration = static function (): int {
			return 22 * HOUR_IN_SECONDS;
		};
		add_filter( 'rop_publish_now_expiration', $expiration );
		$queue = ( new Rop_Queue_Model() )->build_queue_publish_now();
		remove_filter( 'rop_publish_now_expiration', $expiration );

		$this->assertSame( array( $extra[0] ), array_keys( $queue ) );
		$history = get_post_meta( $post_id, 'rop_publish_now_history', true );
		$this->assertSame( $first, $history[0]['account'] );
		$this->assertSame( 'expired', $history[0]['status'] );
	}

	/**
	 * A post the cron could not take because a share request held it is taken
	 * by the next run.
	 */
	public function test_busy_post_is_taken_by_the_next_drain(): void {
		$account_id = Rop_InitAccounts::get_account_id();
		$post_id    = $this->queue_post();
		$other      = $this->hold_share_lock_elsewhere( $post_id );

		$this->assertSame( array(), ( new Rop_Queue_Model() )->build_queue_publish_now() );
		$other->close();

		$this->assertSame( 'queued', get_post_meta( $post_id, 'rop_publish_now_status', true ) );
		$this->assertArrayHasKey( $account_id, ( new Rop_Queue_Model() )->build_queue_publish_now() );
	}

	/**
	 * When an account is shared to again during the cron, the history lists the
	 * earlier result before the later one, so the newest entry is the latest result.
	 */
	public function test_history_lists_results_in_the_order_they_arrive(): void {
		$account_id = Rop_InitAccounts::get_account_id();
		$post_id    = $this->queue_post();
		$admin      = new Rop_Admin();
		$result     = function ( string $status ) use ( $admin, $post_id, $account_id ): void {
			$admin->update_publish_now_history(
				$post_id,
				array(
					'account'   => $account_id,
					'service'   => 'twitter',
					'timestamp' => time(),
					'status'    => $status,
				)
			);
		};

		( new Rop_Queue_Model() )->build_queue_publish_now();
		$this->rest_share( $post_id, array( $account_id => 'Again' ) );
		$result( 'error' );
		( new Rop_Queue_Model() )->build_queue_publish_now();
		$result( 'success' );

		$history = get_post_meta( $post_id, 'rop_publish_now_history', true );
		$this->assertSame( array( 'error', 'success' ), wp_list_pluck( $history, 'status' ) );
	}

	/**
	 * With the plugin's meta registered, a share that the cron sent is marked
	 * done, and a new share is not merged with the registered default selection.
	 */
	public function test_registered_meta_default_is_not_a_pending_share(): void {
		( new Rop_Admin() )->register_meta();
		$account_id = Rop_InitAccounts::get_account_id();
		$extra      = $this->connect_extra_accounts();
		$post_id    = $this->queue_post();

		( new Rop_Queue_Model() )->build_queue_publish_now();
		$this->assertTrue( $this->rest_share( $post_id, array( $extra[0] => '' ) )->get_data()['success'] );
		$this->assertSame( array( $extra[0] ), array_keys( get_post_meta( $post_id, 'rop_publish_now_accounts', true ) ) );

		( new Rop_Admin() )->update_publish_now_history(
			$post_id,
			array(
				'account'   => $account_id,
				'service'   => 'twitter',
				'timestamp' => time(),
				'status'    => 'success',
			)
		);

		$this->assertSame( array( 'success', 'queued' ), wp_list_pluck( get_post_meta( $post_id, 'rop_publish_now_history', true ), 'status' ) );
	}

	/**
	 * Whether this connection holds the post's instant share lock.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return string '1' when held here.
	 */
	private function share_lock_is_mine( int $post_id ): string {
		global $wpdb;

		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', 'rop_publish_now_' . md5( 'wptests_' . $post_id ) ) );
	}

	/**
	 * Hold a post's instant share lock from another process for longer than the lock timeout.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return resource The process; proc_close() waits until it releases the lock.
	 */
	private function hold_share_lock_past_timeout( int $post_id ) {
		$host    = explode( ':', DB_HOST );
		$code    = '$db = mysqli_connect( getenv( "H" ), getenv( "U" ), getenv( "P" ), getenv( "N" ), (int) getenv( "O" ) );'
			. ' mysqli_query( $db, "SELECT GET_LOCK(\'" . getenv( "L" ) . "\', 0)" ); echo "held\n"; sleep( 7 );';
		$env     = array(
			'H' => $host[0],
			'O' => $host[1] ?? '3306',
			'U' => DB_USER,
			'P' => DB_PASSWORD,
			'N' => DB_NAME,
			'L' => 'rop_publish_now_' . md5( 'wptests_' . $post_id ),
		);
		$process = proc_open( array( PHP_BINARY, '-r', $code ), array( 1 => array( 'pipe', 'w' ) ), $pipes, null, $env );
		$this->assertIsResource( $process );
		$this->assertSame( "held\n", fgets( $pipes[1] ) );

		return $process;
	}

	/**
	 * A share result waits for a slow request to release the post instead of
	 * being written without the lock.
	 */
	public function test_history_write_waits_for_the_post_lock(): void {
		$post_id = $this->queue_post();
		$owned   = array();
		$probe   = function ( $meta_id, $object_id, $meta_key ) use ( $post_id, &$owned ): void {
			if ( $post_id === $object_id && 'rop_publish_now_history' === $meta_key ) {
				$owned[] = $this->share_lock_is_mine( $post_id );
			}
		};
		$holder  = $this->hold_share_lock_past_timeout( $post_id );
		add_action( 'update_post_meta', $probe, 10, 3 );

		( new Rop_Admin() )->update_publish_now_history(
			$post_id,
			array(
				'account'   => Rop_InitAccounts::get_account_id(),
				'service'   => 'twitter',
				'timestamp' => time(),
				'status'    => 'success',
			)
		);
		remove_action( 'update_post_meta', $probe, 10 );
		proc_close( $holder );

		$this->assertSame( array( '1' ), $owned );
	}

	/**
	 * Publishing waits for a slow request to release the post instead of
	 * queueing the share without the lock.
	 */
	public function test_publishing_waits_for_the_post_lock(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		update_post_meta( $post_id, 'rop_publish_now', 'yes' );
		update_post_meta( $post_id, 'rop_publish_now_accounts', array( Rop_InitAccounts::get_account_id() => '' ) );
		$owned  = array();
		$probe  = function ( $object_id, $meta_key ) use ( $post_id, &$owned ): void {
			if ( $post_id === $object_id && 'rop_publish_now_status' === $meta_key ) {
				$owned[] = $this->share_lock_is_mine( $post_id );
			}
		};
		$holder = $this->hold_share_lock_past_timeout( $post_id );
		add_action( 'add_post_meta', $probe, 10, 2 );

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);
		remove_action( 'add_post_meta', $probe, 10 );
		proc_close( $holder );

		$this->assertSame( array( '1' ), $owned );
	}

	/**
	 * An editor save that starts before a share is queued does not undo the share.
	 */
	public function test_editor_save_racing_a_share_keeps_the_share(): void {
		( new Rop_Admin() )->register_meta();
		$account_id = Rop_InitAccounts::get_account_id();
		$post_id    = $this->published_post_ready_for_edit();
		$share      = static function ( $response ) use ( $post_id, $account_id ) {
			Rop_Admin::queue_instant_share( $post_id, array( $account_id => '' ) );

			return $response;
		};
		add_filter( 'rest_request_before_callbacks', $share, 11 );

		$save = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
		$save->set_body_params(
			array(
				'meta' => array(
					'rop_publish_now'          => 'no',
					'rop_publish_now_accounts' => new stdClass(),
				),
			)
		);
		$status = rest_do_request( $save )->get_status();
		remove_filter( 'rest_request_before_callbacks', $share, 11 );

		$this->assertSame( 200, $status );
		$this->assertArrayHasKey( $account_id, ( new Rop_Queue_Model() )->build_queue_publish_now() );
	}

	/**
	 * With the plugin's meta registered, a queued post with no stored accounts is
	 * retired, not shared to every active account.
	 */
	public function test_drain_does_not_share_the_registered_default_accounts(): void {
		( new Rop_Admin() )->register_meta();
		$post_id = $this->queue_post();
		delete_post_meta( $post_id, 'rop_publish_now_accounts' );

		$this->assertSame( array(), ( new Rop_Queue_Model() )->build_queue_publish_now() );
		$this->assertNotSame( 'queued', get_post_meta( $post_id, 'rop_publish_now_status', true ) );
	}

	/**
	 * A drain that finds the post busy does not switch sharing back on after
	 * the drain holding the post has taken its accounts.
	 */
	public function test_busy_drain_does_not_rearm_a_taken_share(): void {
		$account_id = Rop_InitAccounts::get_account_id();
		$post_id    = $this->queue_post();
		$other      = $this->hold_share_lock_elsewhere( $post_id );
		$taken      = false;
		$take       = static function ( $query ) use ( $post_id, &$taken ) {
			if ( ! $taken && false !== strpos( $query, 'GET_LOCK(' ) ) {
				$taken = true;
				// The other drain claims the post while this one waits.
				update_post_meta( $post_id, 'rop_publish_now', 'no' );
				delete_post_meta( $post_id, 'rop_publish_now_accounts' );
			}

			return $query;
		};
		add_filter( 'query', $take );

		$queue = ( new Rop_Queue_Model() )->build_queue_publish_now();
		remove_filter( 'query', $take );
		$other->close();

		( new Rop_Admin() )->update_publish_now_history(
			$post_id,
			array(
				'account'   => $account_id,
				'service'   => 'twitter',
				'timestamp' => time(),
				'status'    => 'success',
			)
		);

		$this->assertSame( array(), $queue );
		$this->assertSame( 'done', get_post_meta( $post_id, 'rop_publish_now_status', true ) );
		$this->assertSame( 'no', get_post_meta( $post_id, 'rop_publish_now', true ) );
	}

	/**
	 * A share pending when the post is unpublished is closed, so republishing
	 * with another selection shares that selection and nothing stays queued.
	 */
	public function test_unpublishing_closes_the_pending_share(): void {
		$account_id = Rop_InitAccounts::get_account_id();
		$extra      = $this->connect_extra_accounts();
		$post_id    = $this->published_post_ready_for_edit();
		$this->rest_share( $post_id, array( $account_id => '' ) );

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'draft',
			)
		);
		update_post_meta( $post_id, 'rop_publish_now', 'yes' );
		update_post_meta( $post_id, 'rop_publish_now_accounts', array( $extra[0] => '' ) );
		delete_transient( 'rop_maybe_publish_now_' . $post_id );
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		$queue = ( new Rop_Queue_Model() )->build_queue_publish_now();
		$this->assertSame( array( $extra[0] ), array_keys( $queue ) );

		( new Rop_Admin() )->update_publish_now_history(
			$post_id,
			array(
				'account'   => $extra[0],
				'service'   => 'twitter',
				'timestamp' => time(),
				'status'    => 'success',
			)
		);
		$history = wp_list_pluck( get_post_meta( $post_id, 'rop_publish_now_history', true ), 'status', 'account' );
		$this->assertSame( 'expired', $history[ $account_id ] );
		$this->assertSame( 'done', get_post_meta( $post_id, 'rop_publish_now_status', true ) );
	}

	/**
	 * A share result read inside the lock sees a share another request saved
	 * after this request cached the post's meta.
	 */
	public function test_history_write_reads_meta_saved_by_another_request(): void {
		global $wpdb;
		$account_id = Rop_InitAccounts::get_account_id();
		$extra      = $this->connect_extra_accounts();
		$post_id    = $this->queue_post();
		$history    = get_post_meta( $post_id, 'rop_publish_now_history', true );
		$history[]  = array(
			'account'   => $extra[0],
			'service'   => 'twitter',
			'timestamp' => time(),
			'status'    => 'queued',
		);
		$saved      = array(
			'rop_publish_now_history'  => $history,
			'rop_publish_now_accounts' => array( $extra[0] => '' ),
		);
		foreach ( $saved as $meta_key => $meta_value ) {
			$wpdb->update(
				$wpdb->postmeta,
				array( 'meta_value' => maybe_serialize( $meta_value ) ),
				array(
					'post_id'  => $post_id,
					'meta_key' => $meta_key,
				)
			);
		}

		( new Rop_Admin() )->update_publish_now_history(
			$post_id,
			array(
				'account'   => $account_id,
				'service'   => 'twitter',
				'timestamp' => time(),
				'status'    => 'success',
			)
		);

		$this->assertSame( 'queued', get_post_meta( $post_id, 'rop_publish_now_status', true ) );
		$this->assertSame( array( $extra[0] ), array_keys( ( new Rop_Queue_Model() )->build_queue_publish_now() ) );
	}

	/**
	 * Publishing a scheduled post through REST shares the selection the request saves.
	 *
	 * @dataProvider data_wordpress_hooks
	 *
	 * @param bool $before_wp_5_6 Whether to use the hooks of WordPress < 5.6.
	 */
	public function test_rest_publish_of_scheduled_post_shares_the_saved_selection( bool $before_wp_5_6 ): void {
		( new Rop_Admin() )->register_meta();
		if ( $before_wp_5_6 ) {
			$this->use_hooks_before_wp_5_6();
		}
		$extra   = $this->connect_extra_accounts();
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'future',
				'post_date'   => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		update_post_meta( $post_id, 'rop_publish_now', 'yes' );
		update_post_meta( $post_id, 'rop_publish_now_accounts', array( Rop_InitAccounts::get_account_id() => '' ) );

		$publish = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
		$publish->set_body_params(
			array(
				'status'   => 'publish',
				'date_gmt' => gmdate( 'Y-m-d H:i:s' ),
				'meta'     => array( 'rop_publish_now_accounts' => array( $extra[0] => '' ) ),
			)
		);
		$this->assertSame( 200, rest_do_request( $publish )->get_status() );

		$this->assertSame( array( $extra[0] ), array_keys( ( new Rop_Queue_Model() )->build_queue_publish_now() ) );
	}

	/**
	 * Create a post through REST.
	 *
	 * @param string               $status The post status.
	 * @param array<string, mixed> $meta   The meta to save with it.
	 *
	 * @return WP_REST_Response
	 */
	private function rest_create_post( string $status, array $meta ): WP_REST_Response {
		$create = new WP_REST_Request( 'POST', '/wp/v2/posts' );
		$create->set_body_params(
			array(
				'title'   => 'REST test',
				'content' => 'x',
				'status'  => $status,
				'meta'    => $meta,
			)
		);

		return rest_do_request( $create );
	}

	/**
	 * Creating a published post through REST queues the share it asks for, and
	 * leaves the selection closed to other writers afterwards.
	 */
	public function test_rest_create_of_published_post_queues_the_share(): void {
		( new Rop_Admin() )->register_meta();

		$response = $this->rest_create_post( 'publish', array( 'rop_publish_now' => 'yes' ) );

		$this->assertSame( 201, $response->get_status() );
		$post_id = $response->get_data()['id'];
		$this->assertSame( 'yes', get_post_meta( $post_id, 'rop_publish_now', true ) );
		$this->assertSame( 'queued', get_post_meta( $post_id, 'rop_publish_now_status', true ) );
		$this->assertArrayHasKey( Rop_InitAccounts::get_account_id(), ( new Rop_Queue_Model() )->build_queue_publish_now() );
		$this->assertFalse( current_user_can( 'edit_post_meta', $post_id, 'rop_publish_now' ) );
	}

	/**
	 * Queue shares the way the plugin does on WordPress < 5.6.
	 */
	private function use_hooks_before_wp_5_6(): void {
		$admin = new Rop_Admin();
		remove_all_actions( 'wp_after_insert_post' );
		add_action( 'post_updated', array( $admin, 'keep_post_before_update' ), 10, 3 );
		add_action( 'save_post', array( $admin, 'maybe_publish_now_on_save' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( $admin, 'queue_rest_share' ), 10, 3 );
	}

	/**
	 * Whether to use the hooks of WordPress < 5.6.
	 *
	 * @return array<string, array{bool}>
	 */
	public function data_wordpress_hooks(): array {
		return array(
			'current WordPress' => array( false ),
			'WordPress < 5.6'   => array( true ),
		);
	}

	/**
	 * Creating a published post through REST shares only to the accounts it names.
	 *
	 * @dataProvider data_wordpress_hooks
	 *
	 * @param bool $before_wp_5_6 Whether to use the hooks of WordPress < 5.6.
	 */
	public function test_rest_create_of_published_post_shares_to_the_named_accounts( bool $before_wp_5_6 ): void {
		( new Rop_Admin() )->register_meta();
		if ( $before_wp_5_6 ) {
			$this->use_hooks_before_wp_5_6();
		}
		$extra = $this->connect_extra_accounts();

		$response = $this->rest_create_post(
			'publish',
			array(
				'rop_publish_now'          => 'yes',
				'rop_publish_now_accounts' => array( $extra[0] => '' ),
			)
		);

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( array( $extra[0] ), array_keys( ( new Rop_Queue_Model() )->build_queue_publish_now() ) );
	}

	/**
	 * A REST create that fails on another meta value queues nothing.
	 *
	 * @dataProvider data_wordpress_hooks
	 *
	 * @param bool $before_wp_5_6 Whether to use the hooks of WordPress < 5.6.
	 */
	public function test_failed_rest_create_of_published_post_queues_nothing( bool $before_wp_5_6 ): void {
		( new Rop_Admin() )->register_meta();
		if ( $before_wp_5_6 ) {
			$this->use_hooks_before_wp_5_6();
		}

		$response = $this->rest_create_post(
			'publish',
			array(
				'rop_publish_now'           => 'yes',
				'rop_publish_now_accounts'  => array( Rop_InitAccounts::get_account_id() => '' ),
				'rop_custom_messages_group' => 'invalid',
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$post_ids = get_posts(
			array(
				'title'  => 'REST test',
				'fields' => 'ids',
			)
		);
		$this->assertCount( 1, $post_ids );
		$this->assertFalse( metadata_exists( 'post', $post_ids[0], 'rop_publish_now_status' ) );
		$this->assertSame( array(), ( new Rop_Queue_Model() )->build_queue_publish_now() );
		$this->assertFalse( current_user_can( 'edit_post_meta', $post_ids[0], 'rop_publish_now' ) );
	}

	/**
	 * A REST create that sends the Classic metabox fields queues its share only when it succeeds.
	 *
	 * @dataProvider data_wordpress_hooks
	 *
	 * @param bool $before_wp_5_6 Whether to use the hooks of WordPress < 5.6.
	 */
	public function test_rest_create_with_metabox_fields_queues_only_on_success( bool $before_wp_5_6 ): void {
		( new Rop_Admin() )->register_meta();
		if ( $before_wp_5_6 ) {
			$this->use_hooks_before_wp_5_6();
		}
		$account_id                    = Rop_InitAccounts::get_account_id();
		$_POST['publish_now']          = '1';
		$_POST['publish_now_accounts'] = array( $account_id );

		$failed = $this->rest_create_post( 'publish', array( 'rop_custom_messages_group' => 'invalid' ) );
		$this->assertSame( 400, $failed->get_status() );
		$this->assertSame( array(), ( new Rop_Queue_Model() )->build_queue_publish_now() );

		$this->assertSame( 201, $this->rest_create_post( 'publish', array() )->get_status() );
		$this->assertSame( array( $account_id ), array_keys( ( new Rop_Queue_Model() )->build_queue_publish_now() ) );
	}

	/**
	 * A post published, rescheduled and published again through REST within a minute is shared.
	 *
	 * @dataProvider data_wordpress_hooks
	 *
	 * @param bool $before_wp_5_6 Whether to use the hooks of WordPress < 5.6.
	 */
	public function test_quick_rest_republish_of_scheduled_post_queues_the_share( bool $before_wp_5_6 ): void {
		( new Rop_Admin() )->register_meta();
		if ( $before_wp_5_6 ) {
			$this->use_hooks_before_wp_5_6();
		}
		$account_id = Rop_InitAccounts::get_account_id();
		$post_id    = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$tomorrow   = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
		wp_update_post(
			array(
				'ID'            => $post_id,
				'post_status'   => 'future',
				'post_date'     => $tomorrow,
				'post_date_gmt' => $tomorrow,
				'edit_date'     => true,
			)
		);
		$this->assertSame( 'future', get_post_status( $post_id ) );
		update_post_meta( $post_id, 'rop_publish_now', 'yes' );
		update_post_meta( $post_id, 'rop_publish_now_accounts', array( $account_id => '' ) );

		$publish = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
		$publish->set_body_params(
			array(
				'status'   => 'publish',
				'date_gmt' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$this->assertSame( 200, rest_do_request( $publish )->get_status() );

		$this->assertSame( array( $account_id ), array_keys( ( new Rop_Queue_Model() )->build_queue_publish_now() ) );
	}

	/**
	 * A REST request that publishes a draft but fails on another meta value queues nothing.
	 *
	 * @dataProvider data_wordpress_hooks
	 *
	 * @param bool $before_wp_5_6 Whether to use the hooks of WordPress < 5.6.
	 */
	public function test_failed_rest_publish_of_draft_queues_nothing( bool $before_wp_5_6 ): void {
		( new Rop_Admin() )->register_meta();
		if ( $before_wp_5_6 ) {
			$this->use_hooks_before_wp_5_6();
		}
		$post_id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		update_post_meta( $post_id, 'rop_publish_now', 'yes' );
		update_post_meta( $post_id, 'rop_publish_now_accounts', array( Rop_InitAccounts::get_account_id() => '' ) );

		$publish = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
		$publish->set_body_params(
			array(
				'status' => 'publish',
				'meta'   => array( 'rop_custom_messages_group' => 'invalid' ),
			)
		);
		$this->assertSame( 400, rest_do_request( $publish )->get_status() );

		$this->assertSame( 'publish', get_post_status( $post_id ) );
		$this->assertSame( array(), ( new Rop_Queue_Model() )->build_queue_publish_now() );
	}

	/**
	 * Publishing a draft through REST queues the selection of that request on WordPress < 5.6.
	 */
	public function test_rest_publish_of_draft_queues_the_saved_selection_before_wp_5_6(): void {
		( new Rop_Admin() )->register_meta();
		$this->use_hooks_before_wp_5_6();
		$extra   = $this->connect_extra_accounts();
		$post_id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		update_post_meta( $post_id, 'rop_publish_now', 'yes' );
		update_post_meta( $post_id, 'rop_publish_now_accounts', array( Rop_InitAccounts::get_account_id() => '' ) );

		$publish = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
		$publish->set_body_params(
			array(
				'status' => 'publish',
				'meta'   => array( 'rop_publish_now_accounts' => array( $extra[0] => '' ) ),
			)
		);
		$this->assertSame( 200, rest_do_request( $publish )->get_status() );

		$this->assertSame( array( $extra[0] ), array_keys( ( new Rop_Queue_Model() )->build_queue_publish_now() ) );
	}

	/**
	 * Editing a published post queues nothing on WordPress < 5.6, even when
	 * another plugin saves the post again during the edit.
	 */
	public function test_editing_published_post_does_not_requeue_before_wp_5_6(): void {
		$this->use_hooks_before_wp_5_6();
		$post_id = $this->published_post_ready_for_edit();
		update_post_meta( $post_id, 'rop_publish_now', 'yes' );
		update_post_meta( $post_id, 'rop_publish_now_accounts', array( Rop_InitAccounts::get_account_id() => '' ) );
		$save_again = static function ( int $saved_id ) use ( &$save_again, $post_id ): void {
			// The edit saves a revision first.
			if ( $saved_id !== $post_id ) {
				return;
			}
			remove_action( 'save_post', $save_again, 5 );
			wp_update_post(
				array(
					'ID'           => $saved_id,
					'post_excerpt' => 'Nested',
				)
			);
		};
		add_action( 'save_post', $save_again, 5 );

		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Edited',
			)
		);

		$this->assertSame( 'Nested', get_post( $post_id )->post_excerpt );
		$this->assertFalse( metadata_exists( 'post', $post_id, 'rop_publish_now_status' ) );
	}

	/**
	 * A share without a stored account selection goes to every active account
	 * when WordPress has no registered default for it.
	 */
	public function test_share_without_selection_uses_every_active_account(): void {
		remove_all_filters( 'default_post_metadata' );
		$extra   = $this->connect_extra_accounts();
		$post_id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		update_post_meta( $post_id, 'rop_publish_now', 'yes' );

		wp_publish_post( $post_id );

		$queue = ( new Rop_Queue_Model() )->build_queue_publish_now();
		$this->assertArrayHasKey( Rop_InitAccounts::get_account_id(), $queue );
		$this->assertArrayHasKey( $extra[0], $queue );
	}

	/**
	 * Share status and history sent with a new post are ignored, not refused.
	 */
	public function test_rest_create_ignores_share_status_and_history(): void {
		( new Rop_Admin() )->register_meta();

		$response = $this->rest_create_post(
			'draft',
			array(
				'rop_publish_now_status'  => 'done',
				'rop_publish_now_history' => array(),
			)
		);

		$this->assertSame( 201, $response->get_status() );
		$post_id = $response->get_data()['id'];
		$this->assertFalse( metadata_exists( 'post', $post_id, 'rop_publish_now_status' ) );
		$this->assertFalse( metadata_exists( 'post', $post_id, 'rop_publish_now_history' ) );
	}

	/**
	 * Saving stale values through the classic Custom Fields box does not undo a queued share.
	 */
	public function test_custom_fields_save_keeps_the_pending_share(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/post.php';
		$account_id = Rop_InitAccounts::get_account_id();
		$post_id    = $this->published_post_ready_for_edit();
		update_post_meta( $post_id, 'rop_publish_now', 'no' );
		update_post_meta( $post_id, 'rop_publish_now_status', 'done' );
		$loaded = array();
		foreach ( array( 'rop_publish_now', 'rop_publish_now_status' ) as $meta_key ) {
			$meta_id            = (int) $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM $wpdb->postmeta WHERE post_id = %d AND meta_key = %s", $post_id, $meta_key ) );
			$loaded[ $meta_id ] = array(
				'key'   => $meta_key,
				'value' => get_post_meta( $post_id, $meta_key, true ),
			);
		}
		$this->rest_share( $post_id, array( $account_id => '' ) );

		$_POST = array(
			'post_ID'   => $post_id,
			'post_type' => 'post',
			'meta'      => $loaded,
		);
		edit_post();
		$_POST = array();

		$this->assertSame( 'queued', get_post_meta( $post_id, 'rop_publish_now_status', true ) );
		$this->assertArrayHasKey( $account_id, ( new Rop_Queue_Model() )->build_queue_publish_now() );
	}

	/**
	 * A REST update that publishes a scheduled post but fails on another meta value queues nothing.
	 *
	 * @dataProvider data_wordpress_hooks
	 *
	 * @param bool $before_wp_5_6 Whether to use the hooks of WordPress < 5.6.
	 */
	public function test_failed_rest_publish_of_scheduled_post_queues_nothing( bool $before_wp_5_6 ): void {
		( new Rop_Admin() )->register_meta();
		if ( $before_wp_5_6 ) {
			$this->use_hooks_before_wp_5_6();
		}
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'future',
				'post_date'   => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		update_post_meta( $post_id, 'rop_publish_now', 'yes' );
		update_post_meta( $post_id, 'rop_publish_now_accounts', array( Rop_InitAccounts::get_account_id() => '' ) );

		$reschedule = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
		$reschedule->set_body_params(
			array(
				'date_gmt' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
				'meta'     => array( 'rop_custom_messages_group' => 'invalid' ),
			)
		);
		$this->assertSame( 400, rest_do_request( $reschedule )->get_status() );

		$this->assertSame( 'publish', get_post_status( $post_id ) );
		$this->assertFalse( metadata_exists( 'post', $post_id, 'rop_publish_now_status' ) );
		$this->assertSame( array(), ( new Rop_Queue_Model() )->build_queue_publish_now() );
	}

	/**
	 * A drain's result fills the entry that drain took, not the entry of a later
	 * request for the same account that another drain is still sending.
	 */
	public function test_result_fills_the_entry_its_drain_took(): void {
		$account_id = Rop_InitAccounts::get_account_id();
		$post_id    = $this->queue_post();

		$first = ( new Rop_Queue_Model() )->build_queue_publish_now();
		$this->rest_share( $post_id, array( $account_id => '' ) );
		( new Rop_Queue_Model() )->build_queue_publish_now();
		( new Rop_Admin() )->update_publish_now_history(
			$post_id,
			array(
				'account'   => $account_id,
				'service'   => 'twitter',
				'timestamp' => time(),
				'status'    => 'success',
				'claim'     => reset( $first[ $account_id ] )['claim'] ?? '',
			)
		);

		$this->assertSame( array( 'success', 'queued' ), wp_list_pluck( get_post_meta( $post_id, 'rop_publish_now_history', true ), 'status' ) );
		$this->assertSame( 'queued', get_post_meta( $post_id, 'rop_publish_now_status', true ) );
	}

	/**
	 * A drain that never reports does not keep a later share of the same account from completing.
	 */
	public function test_share_after_a_drain_that_never_reported_completes(): void {
		$account_id = Rop_InitAccounts::get_account_id();
		$post_id    = $this->queue_post();

		( new Rop_Queue_Model() )->build_queue_publish_now();
		$this->rest_share( $post_id, array( $account_id => '' ) );
		$queue = ( new Rop_Queue_Model() )->build_queue_publish_now();
		( new Rop_Admin() )->update_publish_now_history(
			$post_id,
			array(
				'account'   => $account_id,
				'service'   => 'twitter',
				'timestamp' => time(),
				'status'    => 'success',
				'claim'     => reset( $queue[ $account_id ] )['claim'] ?? '',
			)
		);

		$this->assertSame( array( 'expired', 'success' ), wp_list_pluck( get_post_meta( $post_id, 'rop_publish_now_history', true ), 'status' ) );
		$this->assertSame( 'done', get_post_meta( $post_id, 'rop_publish_now_status', true ) );
	}

	/**
	 * Custom fields sent back over XML-RPC do not undo a queued share.
	 */
	public function test_xmlrpc_custom_fields_keep_the_pending_share(): void {
		global $wpdb;
		require_once ABSPATH . WPINC . '/class-IXR.php';
		require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';
		( new Rop_Admin() )->register_meta();
		$account_id = Rop_InitAccounts::get_account_id();
		$post_id    = $this->published_post_ready_for_edit();
		update_post_meta( $post_id, 'rop_publish_now', 'no' );
		update_post_meta( $post_id, 'rop_publish_now_status', 'done' );
		update_post_meta( $post_id, 'rop_publish_now_accounts', array() );
		$loaded = array();
		foreach ( array( 'rop_publish_now', 'rop_publish_now_status', 'rop_publish_now_accounts' ) as $meta_key ) {
			$loaded[] = array(
				'id'    => (int) $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM $wpdb->postmeta WHERE post_id = %d AND meta_key = %s", $post_id, $meta_key ) ),
				'key'   => $meta_key,
				'value' => get_post_meta( $post_id, $meta_key, true ),
			);
		}
		$this->rest_share( $post_id, array( $account_id => '' ) );

		( new wp_xmlrpc_server() )->set_custom_fields( $post_id, $loaded );

		$this->assertSame( 'queued', get_post_meta( $post_id, 'rop_publish_now_status', true ) );
		$this->assertArrayHasKey( $account_id, ( new Rop_Queue_Model() )->build_queue_publish_now() );
	}

	/**
	 * A drain's result fills its own account's entry, not another account's entry of the same drain.
	 */
	public function test_result_fills_only_its_own_accounts_entry(): void {
		$account_id = Rop_InitAccounts::get_account_id();
		$extra      = $this->connect_extra_accounts();
		$post_id    = $this->published_post_ready_for_edit();
		$this->rest_share( $post_id, array( $account_id => '' ) );
		$this->rest_share( $post_id, array( $extra[0] => '' ) );

		$queue = ( new Rop_Queue_Model() )->build_queue_publish_now();
		( new Rop_Admin() )->update_publish_now_history(
			$post_id,
			array(
				'account'   => $extra[0],
				'service'   => 'twitter',
				'timestamp' => time(),
				'status'    => 'success',
				'claim'     => reset( $queue[ $extra[0] ] )['claim'] ?? '',
			)
		);

		$history = wp_list_pluck( get_post_meta( $post_id, 'rop_publish_now_history', true ), 'status', 'account' );
		$this->assertSame( 'queued', $history[ $account_id ] ?? null );
		$this->assertSame( 'success', $history[ $extra[0] ] );
	}

	/**
	 * A Classic save that adds an account while a share is queued queues that
	 * account, and leaves the queued one with its own timestamp.
	 */
	public function test_metabox_save_adds_an_account_to_a_queued_share(): void {
		$account_id = Rop_InitAccounts::get_account_id();
		$extra      = $this->connect_extra_accounts();
		$post_id    = $this->queue_post( HOUR_IN_SECONDS );
		$queued_at  = get_post_meta( $post_id, 'rop_publish_now_history', true )[0]['timestamp'];

		$_POST['publish_now']          = '1';
		$_POST['publish_now_accounts'] = array( $account_id, $extra[0] );
		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Shared to another account',
			)
		);

		$history = get_post_meta( $post_id, 'rop_publish_now_history', true );
		$this->assertSame( array( $account_id, $extra[0] ), wp_list_pluck( $history, 'account' ) );
		$this->assertSame( array( 'queued', 'queued' ), wp_list_pluck( $history, 'status' ) );
		$this->assertSame( $queued_at, $history[0]['timestamp'] );
		$this->assertSame( array( $account_id, $extra[0] ), array_keys( ( new Rop_Queue_Model() )->build_queue_publish_now() ) );
	}

	/**
	 * A Classic save sent while the cron is sharing a post queues only the added
	 * account, so the account being sent is not shared twice.
	 */
	public function test_metabox_save_during_the_drain_queues_only_the_added_account(): void {
		$account_id = Rop_InitAccounts::get_account_id();
		$extra      = $this->connect_extra_accounts();
		$post_id    = $this->queue_post();
		( new Rop_Queue_Model() )->build_queue_publish_now();

		$_POST['publish_now']          = '1';
		$_POST['publish_now_accounts'] = array( $account_id, $extra[0] );
		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Shared to another account',
			)
		);

		$this->assertSame( array( $extra[0] ), array_keys( ( new Rop_Queue_Model() )->build_queue_publish_now() ) );
	}

	/**
	 * Open a post in the Classic editor.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return array<string> The accounts the share box submits as already queued.
	 */
	private function load_metabox( int $post_id ): array {
		$GLOBALS['post'] = get_post( $post_id );
		ob_start();
		( new Rop_Admin() )->rop_publish_now_metabox_html();
		preg_match_all( '/name="rop_publish_now_loaded\[\]" value="([^"]+)"/', (string) ob_get_clean(), $loaded );

		return $loaded[1];
	}

	/**
	 * Save a post from the Classic editor with accounts ticked in the share box.
	 *
	 * @param int           $post_id  The post ID.
	 * @param array<string> $accounts The ticked account IDs.
	 * @param array<string> $loaded   What load_metabox() returned for the form.
	 */
	private function save_metabox( int $post_id, array $accounts, array $loaded ): void {
		$_POST['publish_now']            = '1';
		$_POST['publish_now_accounts']   = $accounts;
		$_POST['rop_publish_now_loaded'] = $loaded;
		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Saved from the Classic editor',
			)
		);
		unset( $_POST['publish_now'], $_POST['publish_now_accounts'], $_POST['rop_publish_now_loaded'] );
	}

	/**
	 * Record a successful share.
	 *
	 * @param int                                             $post_id    The post ID.
	 * @param string                                          $account_id The account ID.
	 * @param array<string, array<int, array<string, mixed>>> $queue      The drain that sent it.
	 */
	private function record_success( int $post_id, string $account_id, array $queue ): void {
		( new Rop_Admin() )->update_publish_now_history(
			$post_id,
			array(
				'account'   => $account_id,
				'service'   => 'twitter',
				'timestamp' => time(),
				'status'    => 'success',
				'claim'     => reset( $queue[ $account_id ] )['claim'],
			)
		);
	}

	/**
	 * A Classic form loaded before the drain does not share again to an account
	 * the drain already sent, also when another account was queued after that.
	 */
	public function test_metabox_save_does_not_repeat_an_account_already_sent(): void {
		$first         = Rop_InitAccounts::get_account_id();
		list( $b, $c ) = $this->connect_extra_accounts();
		$post_id       = $this->published_post_ready_for_edit();
		$this->rest_share(
			$post_id,
			array(
				$first => '',
				$b     => '',
			)
		);
		$loaded = $this->load_metabox( $post_id );
		$queue  = ( new Rop_Queue_Model() )->build_queue_publish_now();
		$this->record_success( $post_id, $first, $queue );

		$this->save_metabox( $post_id, array( $first, $b, $c ), $loaded );
		$this->assertSame( array( $c ), array_keys( get_post_meta( $post_id, 'rop_publish_now_accounts', true ) ) );

		$this->record_success( $post_id, $b, $queue );
		$this->save_metabox( $post_id, array( $first, $b ), $loaded );
		$this->assertSame( array( $c ), array_keys( ( new Rop_Queue_Model() )->build_queue_publish_now() ) );
	}

	/**
	 * A Classic form loaded while a share was queued does not repeat the share
	 * once it is done, and still shares to an account added in the form.
	 */
	public function test_metabox_save_after_the_share_is_done_shares_only_new_accounts(): void {
		$account_id = Rop_InitAccounts::get_account_id();
		$extra      = $this->connect_extra_accounts();
		$post_id    = $this->published_post_ready_for_edit();
		$this->rest_share( $post_id, array( $account_id => '' ) );
		$loaded = $this->load_metabox( $post_id );
		$this->record_success( $post_id, $account_id, ( new Rop_Queue_Model() )->build_queue_publish_now() );
		delete_transient( 'rop_maybe_publish_now_' . $post_id );

		$this->save_metabox( $post_id, array( $account_id ), $loaded );
		$this->assertSame( 'done', get_post_meta( $post_id, 'rop_publish_now_status', true ) );

		$this->save_metabox( $post_id, array( $account_id, $extra[0] ), $loaded );
		$this->assertSame( array( $extra[0] ), array_keys( ( new Rop_Queue_Model() )->build_queue_publish_now() ) );
	}

	/**
	 * An account sent by a finished share can be added to a queued one, even
	 * when both happened in the same second.
	 */
	public function test_metabox_save_adds_an_account_from_a_finished_share(): void {
		$account_id = Rop_InitAccounts::get_account_id();
		$extra      = $this->connect_extra_accounts();
		$post_id    = $this->queue_post();
		$history    = get_post_meta( $post_id, 'rop_publish_now_history', true );
		array_unshift(
			$history,
			array(
				'account'   => $extra[0],
				'service'   => 'twitter',
				'timestamp' => $history[0]['timestamp'],
				'status'    => 'success',
			)
		);
		update_post_meta( $post_id, 'rop_publish_now_history', $history );

		$this->save_metabox( $post_id, array( $account_id, $extra[0] ), $this->load_metabox( $post_id ) );

		$this->assertSame( array( $account_id, $extra[0] ), array_keys( ( new Rop_Queue_Model() )->build_queue_publish_now() ) );
	}

	/**
	 * The share box ticked without accounts still shares to the stored selection.
	 */
	public function test_metabox_save_without_accounts_uses_the_stored_selection(): void {
		$account_id = Rop_InitAccounts::get_account_id();
		$post_id    = $this->published_post_ready_for_edit();
		update_post_meta( $post_id, 'rop_publish_now_accounts', array( $account_id => '' ) );

		$this->save_metabox( $post_id, array(), $this->load_metabox( $post_id ) );

		$this->assertSame( array( $account_id ), array_keys( ( new Rop_Queue_Model() )->build_queue_publish_now() ) );
	}

	/**
	 * Unpublishing closes the entry of an account the cron took but never
	 * reported, so a later share of the post completes.
	 */
	public function test_unpublishing_closes_an_entry_the_drain_never_reported(): void {
		$account_id = Rop_InitAccounts::get_account_id();
		$extra      = $this->connect_extra_accounts();
		$post_id    = $this->queue_post();
		$taken      = ( new Rop_Queue_Model() )->build_queue_publish_now();

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'draft',
			)
		);
		$this->assertSame( array( 'expired' ), wp_list_pluck( get_post_meta( $post_id, 'rop_publish_now_history', true ), 'status' ) );

		wp_publish_post( $post_id );
		$this->rest_share( $post_id, array( $extra[0] => '' ) );
		$this->record_success( $post_id, $extra[0], ( new Rop_Queue_Model() )->build_queue_publish_now() );
		$this->assertSame( 'done', get_post_meta( $post_id, 'rop_publish_now_status', true ) );

		// The first drain was only slow.
		$this->record_success( $post_id, $account_id, $taken );
		$this->assertSame( array( 'success', 'success' ), wp_list_pluck( get_post_meta( $post_id, 'rop_publish_now_history', true ), 'status' ) );
	}
}
