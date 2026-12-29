<?php
/**
 * ROP Test sharing queue after post format changes for PHPUnit.
 *
 * @package     ROP
 * @subpackage  Tests
 * @license     http://opensource.org/licenses/gpl-2.0.php GNU Public License
 */

/**
 * Tests that queued posts follow the account's saved post format filters.
 *
 * Per-account filters need a Pro plan, so each test defines ROP_PRO_VERSION in its own process.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Test_RopPostFormatQueue extends WP_UnitTestCase {

	/**
	 * The account whose post format changes.
	 */
	const ACCOUNT = 'twitter_1_2';

	/**
	 * An account whose post format is left alone.
	 */
	const OTHER_ACCOUNT = 'twitter_1_3';

	/**
	 * Category the account gets restricted to.
	 *
	 * @var int
	 */
	private $category;

	/**
	 * Posts inside that category, enough to fill the queue.
	 *
	 * @var list<int>
	 */
	private $category_posts;

	/**
	 * Set up two accounts on a Pro plan, and posts inside and outside the category.
	 */
	public function setUp(): void {
		parent::setUp();

		define( 'ROP_PRO_VERSION', '3.1.0' );
		update_option(
			'tweet_old_post_pro_license_data',
			(object) array(
				'license'  => 'valid',
				'price_id' => 2,
			)
		);
		$account = array(
			'service' => 'twitter',
			'user'    => '@roptest',
			'active'  => true,
		);
		update_option(
			'rop_data',
			array(
				'services'        => array(
					'twitter_1' => array(
						'id'                 => '1',
						'service'            => 'twitter',
						'credentials'        => array(),
						'available_accounts' => array(
							array( 'id' => '2' ) + $account,
							array( 'id' => '3' ) + $account,
						),
					),
				),
				'active_accounts' => array(
					self::ACCOUNT       => $account,
					self::OTHER_ACCOUNT => $account,
				),
			)
		);

		// Queue slots are filled at random, so a fixed seed keeps the picks repeatable.
		mt_srand( 1 );
		$date                 = gmdate( 'Y-m-d H:i:s', strtotime( '-2 months' ) );
		$this->category       = self::factory()->category->create();
		$this->category_posts = self::factory()->post->create_many(
			Rop_Scheduler_Model::EVENTS_PER_ACCOUNT,
			array(
				'post_date'     => $date,
				'post_category' => array( $this->category ),
			)
		);
		self::factory()->post->create_many( 12, array( 'post_date' => $date ) );
	}

	/**
	 * Posts queued before the category filter was narrowed are not shared.
	 */
	public function test_narrowed_category_filter_replaces_queued_posts(): void {
		$this->assertNotEmpty( $this->queued_outside_category(), 'The unfiltered queue should hold posts outside the category.' );
		$other_account_posts = $this->queued_posts( self::OTHER_ACCOUNT );

		$this->restrict_account_to_category();

		$this->assertNotEmpty( $this->queued_posts( self::ACCOUNT ) );
		$this->assertSame( array(), $this->queued_outside_category() );
		$this->assertSame( $other_account_posts, $this->queued_posts( self::OTHER_ACCOUNT ) );

		$shared = $this->run_due_share();
		$this->assertCount( 1, $shared );
		$this->assertContains( $shared[0], $this->category_posts );
	}

	/**
	 * Resetting the post format lifts the filter from the queued posts too.
	 */
	public function test_reset_post_format_replaces_queued_posts(): void {
		$this->restrict_account_to_category();
		$this->assertSame( array(), $this->queued_outside_category() );
		$this->assertCount( Rop_Scheduler_Model::EVENTS_PER_ACCOUNT, $this->queued_posts( self::ACCOUNT ), 'The filtered queue should be full.' );

		( new Rop_Post_Format_Model() )->remove_post_format( self::ACCOUNT );

		$this->assertNotEmpty( $this->queued_outside_category() );
	}

	/**
	 * A queued post that the account's filters no longer select is skipped when its share is due.
	 *
	 * @param array<string, mixed> $filters Post format filters, or empty for the test category.
	 * @param array<string, mixed> $update  Post fields to change after queueing.
	 *
	 * @dataProvider provide_edits_that_leave_the_filters
	 */
	public function test_queued_post_leaving_the_filters_is_not_shared( array $filters, array $update ): void {
		if ( empty( $filters ) ) {
			$this->restrict_account_to_category();
		} else {
			( new Rop_Post_Format_Model( 'twitter' ) )->add_update_post_format( self::ACCOUNT, $filters );
		}
		$queued_post = $this->queued_posts( self::ACCOUNT )[0];

		wp_update_post( array( 'ID' => $queued_post ) + $update );

		$this->assertSame( $queued_post, $this->queued_posts( self::ACCOUNT )[0], 'The queue should still hold the post.' );
		$this->assertSame( array(), $this->run_due_share() );
	}

	/**
	 * Filters, and the post edit that stops a queued post from matching them.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>}>
	 */
	public function provide_edits_that_leave_the_filters(): array {
		return array(
			'category filter' => array( array(), array( 'post_category' => array( 1 ) ) ),
			'keyword filter'  => array(
				array(
					'keyword_filter'   => 'outdated',
					'exclude_keywords' => true,
				),
				array( 'post_title' => 'An outdated post' ),
			),
			'minimum age'     => array( array(), array( 'post_date' => gmdate( 'Y-m-d H:i:s' ) ) ),
		);
	}

	/**
	 * Clearing one account keeps what another request saved for the other account in the meantime.
	 */
	public function test_clearing_an_account_keeps_queues_saved_since_load(): void {
		$loaded_before = new Rop_Queue_Model();
		$saved         = array( array( $this->category_posts[0] ) );
		( new Rop_Queue_Model() )->update_queue( array( self::OTHER_ACCOUNT => $saved ) );

		$loaded_before->clear_queue( self::ACCOUNT );

		$this->assertSame( $this->category_posts[0], $this->queued_posts( self::OTHER_ACCOUNT )[0] );
	}

	/**
	 * Clearing one account keeps what another request saves for the other account during the clear.
	 */
	public function test_clearing_an_account_keeps_queue_saved_during_the_clear(): void {
		$this->assertNotEmpty( $this->queued_posts( self::ACCOUNT ) );
		$expected                                 = get_option( 'rop_queue' );
		$expected['queue'][ self::OTHER_ACCOUNT ] = array( array( $this->category_posts[0] ) );
		$this->save_in_another_request( 'rop_set_key_queue', 'rop_queue', $expected );

		( new Rop_Queue_Model() )->clear_queue( self::ACCOUNT );

		$expected['queue'][ self::ACCOUNT ] = array();
		$this->assertSame( $expected, get_option( 'rop_queue' ) );
	}

	/**
	 * Settings that exclude a post while the sharing job runs apply to its next share, and are kept.
	 *
	 * @param 'keyword filter'|'excluded post'|'banned post' $setting The setting that excludes the post.
	 *
	 * @testWith ["keyword filter"]
	 *           ["excluded post"]
	 *           ["banned post"]
	 */
	public function test_settings_saved_during_the_run_apply( string $setting ): void {
		$queued_post = $this->queued_posts( self::ACCOUNT )[0];
		$this->make_first_event_due();
		$settings = array(
			'keyword filter' => array(
				'general_settings' => array(
					'keyword_filter'   => get_the_title( $queued_post ),
					'exclude_keywords' => true,
				),
			),
			'excluded post'  => array( 'general_settings' => array( 'selected_posts' => array( array( 'value' => $queued_post ) ) ) ),
			'banned post'    => array( 'posts_blocked' => array( self::ACCOUNT => array( $queued_post ) ) ),
		);
		$saved    = $settings[ $setting ];
		$this->save_in_another_request( 'rop_set_key_rop_events_timeline', 'rop_data', array_merge( get_option( 'rop_data' ), $saved ) );

		$this->assertSame( array(), $this->run_sharing_job() );
		$this->assertSame( $saved, array_intersect_key( get_option( 'rop_data' ), $saved ) );
	}

	/**
	 * A post format request without an active account changes no queue.
	 *
	 * @param 'save_post_format'|'reset_post_format' $action The API method to request.
	 * @param array{account_id?: string}             $body   The request body.
	 *
	 * @dataProvider provide_requests_without_active_account
	 */
	public function test_request_without_active_account_keeps_queues( string $action, array $body ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$before       = $this->queued_posts( self::ACCOUNT );
		$before_other = $this->queued_posts( self::OTHER_ACCOUNT );

		$request = new WP_REST_Request( 'POST', '/tweet-old-post/v8/api' );
		$request->set_query_params( array( 'req' => $action ) );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		$response = rest_do_request( $request )->get_data();

		$this->assertSame( '400', $response['code'] );
		$this->assertSame( $before, $this->queued_posts( self::ACCOUNT ) );
		$this->assertSame( $before_other, $this->queued_posts( self::OTHER_ACCOUNT ) );
	}

	/**
	 * Post format requests that do not name an active account.
	 *
	 * @return array<string, array{0: 'save_post_format'|'reset_post_format', 1: array{account_id?: string}}>
	 */
	public function provide_requests_without_active_account(): array {
		return array(
			'reset without account' => array( 'reset_post_format', array() ),
			'reset unknown account' => array( 'reset_post_format', array( 'account_id' => 'twitter_9_9' ) ),
			'save without account'  => array( 'save_post_format', array() ),
		);
	}

	/**
	 * Save a post format that only allows the test category.
	 */
	private function restrict_account_to_category(): void {
		( new Rop_Post_Format_Model( 'twitter' ) )->add_update_post_format(
			self::ACCOUNT,
			array(
				'taxonomy_filter'    => array(
					array(
						'value' => $this->category,
						'tax'   => 'category',
					),
				),
				'exclude_taxonomies' => false,
			)
		);
	}

	/**
	 * Posts the refreshed queue holds for an account, in share order.
	 *
	 * @param string $account_id The account ID.
	 *
	 * @return list<int>
	 */
	private function queued_posts( string $account_id ): array {
		$queue = ( new Rop_Queue_Model() )->build_queue();

		return array_merge( ...array_column( $queue[ $account_id ], 'posts' ) );
	}

	/**
	 * Posts queued for the account that are not in the test category.
	 *
	 * @return list<int>
	 */
	private function queued_outside_category(): array {
		return array_values( array_diff( $this->queued_posts( self::ACCOUNT ), $this->category_posts ) );
	}

	/**
	 * Save an option as another request would, unseen by this one's cache, when a hook first runs.
	 *
	 * @param string               $hook   The filter to save on.
	 * @param string               $option The option name.
	 * @param array<string, mixed> $value  The option value.
	 */
	private function save_in_another_request( string $hook, string $option, array $value ): void {
		$save = static function ( $filtered ) use ( &$save, $hook, $option, $value ) {
			global $wpdb;
			remove_filter( $hook, $save );
			$wpdb->update( $wpdb->options, array( 'option_value' => serialize( $value ) ), array( 'option_name' => $option ) );

			return $filtered;
		};
		add_filter( $hook, $save );
	}

	/**
	 * Make the account's first event due and run the sharing job.
	 *
	 * @return list<int> Posts that reached sharing.
	 */
	private function run_due_share(): array {
		$this->make_first_event_due();

		return $this->run_sharing_job();
	}

	/**
	 * Move the account's first event to a minute ago.
	 */
	private function make_first_event_due(): void {
		$scheduler = new Rop_Scheduler_Model();
		$events    = $scheduler->get_upcoming_events( self::ACCOUNT );
		$events[0] = Rop_Scheduler_Model::get_current_time() - MINUTE_IN_SECONDS;
		$scheduler->update_timeline( $events, self::ACCOUNT );
	}

	/**
	 * Run the sharing job, and stop it before the network request.
	 *
	 * @return list<int> Posts that reached sharing.
	 */
	private function run_sharing_job(): array {
		$shared = array();
		add_action(
			'rop_before_prepare_post',
			static function ( int $post_id ) use ( &$shared ): void {
				$shared[] = $post_id;
				throw new Exception( 'Stop before the network request.' );
			}
		);
		( new Rop_Admin() )->rop_cron_job();

		return $shared;
	}
}
