<?php
/**
 * ROP share history tests.
 *
 * @package     ROP
 * @subpackage  Tests
 */

require_once dirname( __FILE__ ) . '/helpers/class-setup-accounts.php';

if ( ! class_exists( 'Rop_Pro_Instagram_Service' ) ) {
	/**
	 * Stands in for the Instagram service of the Pro plugin.
	 */
	class Rop_Pro_Instagram_Service {

		/**
		 * The result of the next share.
		 *
		 * @var array{id: string, error: string, code: int}
		 */
		public static $result;

		/**
		 * Share a post.
		 *
		 * @return bool
		 */
		public static function share() {
			return '' !== self::$result['id'];
		}

		/**
		 * The result of the last share.
		 *
		 * @return array{id: string, error: string, code: int}
		 */
		public static function get_share_result() {
			return self::$result;
		}
	}
}

/**
 * Test what the share history keeps, shows and deletes.
 */
class Test_RopShareHistory extends WP_UnitTestCase {

	/**
	 * What the networks answer: an HTTP response array or a WP_Error.
	 *
	 * @var array<string, mixed>|WP_Error
	 */
	private $answer;

	/**
	 * The `rop_data` option before the test.
	 *
	 * @var mixed
	 */
	private $rop_data_before;

	/**
	 * Connect two accounts and answer every request locally.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->rop_data_before = get_option( 'rop_data' );
		wp_set_current_user( 1 );
		Rop_InitAccounts::init();
		( new Rop_Services_Model() )->add_authenticated_service(
			array(
				'telegram_9' => array(
					'id'                 => '9',
					'service'            => 'telegram',
					'credentials'        => array(
						'chat_id'      => '@demo',
						'access_token' => 'telegram-secret',
					),
					'available_accounts' => array(
						array(
							'id'      => '9',
							'user'    => 'Demo channel',
							'service' => 'telegram',
							'active'  => false,
						),
					),
				),
			)
		);
		$this->set_x_credentials();

		$this->answer = $this->x_answer( array( 'data' => array( 'id' => '77' ) ) );
		add_filter( 'rop_dont_work_on_staging', '__return_false' );
		add_filter( 'pre_http_request', array( $this, 'answer_request' ), 10, 3 );
	}

	/**
	 * Restore the accounts of the other tests.
	 */
	public function tearDown(): void {
		update_option( 'rop_data', $this->rop_data_before, false );
		parent::tearDown();
	}

	/**
	 * Answer a request without sending it.
	 *
	 * @param mixed                $preempt Ignored.
	 * @param array<string, mixed> $args    Ignored.
	 * @param string               $url     The address.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function answer_request( $preempt, $args, $url ) {
		return ROP_POST_LOGS_API === $url ? $this->http_answer( array( 'status' => 'success' ) ) : $this->answer;
	}

	/**
	 * An HTTP response.
	 *
	 * @param mixed                 $body    The body, sent as JSON.
	 * @param int                   $status  The HTTP status.
	 * @param array<string, string> $headers The headers.
	 *
	 * @return array<string, mixed>
	 */
	private function http_answer( $body, int $status = 200, array $headers = array() ): array {
		return array(
			'headers'  => $headers,
			'body'     => null === $body ? '' : wp_json_encode( $body ),
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * What X answers, as the Revive Social server passes it on.
	 *
	 * @param array<string, mixed> $body The answer of X.
	 *
	 * @return array<string, mixed>
	 */
	private function x_answer( array $body ): array {
		return $this->http_answer(
			array(
				'api_body'    => $body,
				'api_headers' => array(),
			)
		);
	}

	/**
	 * Connect the X account through the Revive Social server, so that it shares over the WordPress HTTP API.
	 */
	private function set_x_credentials(): void {
		$data = get_option( 'rop_data' );
		$data['services'][ 'twitter_' . Rop_InitAccounts::ROP_TEST_SERVICE_ID ]['credentials'] = array( 'rop_auth_token' => 'x-secret' );
		update_option( 'rop_data', $data, false );
	}

	/**
	 * Share a post with the instant sharing job.
	 *
	 * @param string $title The post title.
	 *
	 * @return int The post ID.
	 */
	private function share_instantly( string $title = 'Instant post' ): int {
		$account_id = Rop_InitAccounts::get_account_id();
		$post_id    = self::factory()->post->create( array( 'post_title' => $title ) );
		update_post_meta( $post_id, 'rop_publish_now', 'yes' );
		update_post_meta( $post_id, 'rop_publish_now_status', 'queued' );
		update_post_meta( $post_id, 'rop_publish_now_accounts', array( $account_id => '' ) );
		update_post_meta(
			$post_id,
			'rop_publish_now_history',
			array(
				array(
					'account'   => $account_id,
					'service'   => 'twitter',
					'timestamp' => time(),
					'status'    => 'queued',
				),
			)
		);

		( new Rop_Admin() )->rop_cron_job_publish_now();

		return $post_id;
	}

	/**
	 * Share one post with the scheduled job.
	 *
	 * @param int $planned When the share was planned, in the time of the scheduler.
	 *
	 * @return int The post ID.
	 */
	private function share_automatically( int $planned ): int {
		$account_id = Rop_InitAccounts::get_account_id();
		$post_id    = self::factory()->post->create( array( 'post_date' => gmdate( 'Y-m-d H:i:s', strtotime( '-2 month' ) ) ) );
		$scheduler  = new Rop_Scheduler_Model();
		( new Rop_Queue_Model() )->build_queue();

		$events    = $scheduler->get_upcoming_events( $account_id );
		$events[0] = $planned;
		$scheduler->update_timeline( $events, $account_id );

		( new Rop_Admin() )->rop_cron_job();

		return $post_id;
	}

	/**
	 * Add a share to the history.
	 *
	 * @param string               $account_id The account ID.
	 * @param array<string, mixed> $share      What differs from a successful share.
	 */
	private function add( string $account_id, array $share = array() ): void {
		Rop_Share_History_Model::add(
			$account_id,
			$share + array(
				'post'    => 1,
				'service' => 'twitter',
				'source'  => 'automatic',
				'planned' => 1000,
				'sent'    => 1000.5,
				'success' => true,
				'id'      => '',
				'url'     => '',
				'error'   => '',
			)
		);
	}

	/**
	 * The stored records of an account.
	 *
	 * @param string $account_id The account ID.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function records( string $account_id ): array {
		return get_option( 'rop_share_history_' . md5( $account_id ), array( 'records' => array() ) )['records'];
	}

	/**
	 * Ask the REST API for the history.
	 *
	 * @param array<string, mixed> $filters The request data.
	 *
	 * @return array<string, mixed>
	 */
	private function request( array $filters = array() ): array {
		$request = new WP_REST_Request( 'POST', '/tweet-old-post/v8/api' );
		$request->set_query_params( array( 'req' => 'get_share_history' ) );
		$request->set_body( wp_json_encode( $filters ) );

		return rest_do_request( $request )->get_data();
	}

	/**
	 * A scheduled share leaves one record, with its planned time in UTC.
	 */
	public function test_automatic_share_is_recorded(): void {
		update_option( 'gmt_offset', 5 );
		$planned = time() - MINUTE_IN_SECONDS;
		$post_id = $this->share_automatically( $planned + 5 * HOUR_IN_SECONDS );

		$records = $this->records( Rop_InitAccounts::get_account_id() );

		$this->assertCount( 1, $records );
		$this->assertEqualsWithDelta( time(), $records[0]['sent'], 10 );
		$this->assertEqualsWithDelta( $planned, $records[0]['planned'], 1 );
		unset( $records[0]['sent'], $records[0]['planned'] );
		$this->assertSame(
			array(
				'post'    => $post_id,
				'service' => 'twitter',
				'source'  => 'automatic',
				'success' => true,
				'id'      => '77',
				'url'     => 'https://x.com/i/web/status/77',
				'error'   => '',
			),
			$records[0]
		);
	}

	/**
	 * An instant share leaves one record.
	 */
	public function test_instant_share_is_recorded(): void {
		$post_id = $this->share_instantly();

		$records = $this->records( Rop_InitAccounts::get_account_id() );

		$this->assertCount( 1, $records );
		$this->assertSame( $post_id, $records[0]['post'] );
		$this->assertSame( 'instant', $records[0]['source'] );
		$this->assertTrue( $records[0]['success'] );
	}

	/**
	 * A refused share keeps the reason, and nothing of the answer, the post or the keys.
	 */
	public function test_refused_share_keeps_only_a_short_reason(): void {
		$this->answer = $this->x_answer(
			array(
				'status' => 401,
				'detail' => 'Unauthorized raw-answer',
			)
		);
		$this->share_instantly( 'Private words' );

		$records = $this->records( Rop_InitAccounts::get_account_id() );
		$stored  = wp_json_encode( get_option( 'rop_share_history_' . md5( Rop_InitAccounts::get_account_id() ) ) );

		$this->assertCount( 1, $records );
		$this->assertFalse( $records[0]['success'] );
		$this->assertSame( 'The network refused the account. Reconnect it.', $records[0]['error'] );
		$this->assertStringNotContainsString( 'raw-answer', $stored );
		$this->assertStringNotContainsString( 'Private words', $stored );
		$this->assertStringNotContainsString( 'x-secret', $stored );
	}

	/**
	 * A network that does not answer fails the share with a reason, without stopping the job.
	 */
	public function test_timeout_is_recorded(): void {
		$this->answer = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 100000 milliseconds' );
		$post_id      = $this->share_instantly();

		$this->assertSame( 'The network did not answer in time.', $this->records( Rop_InitAccounts::get_account_id() )[0]['error'] );
		$this->assertSame( 'error', get_post_meta( $post_id, 'rop_publish_now_history', true )[0]['status'] );
	}

	/**
	 * A service that throws still leaves a record, and the job handles the exception as before.
	 */
	public function test_share_that_throws_is_recorded(): void {
		$throw = static function (): void {
			throw new Exception( 'User authorization failed: access_token was given to another ip address.' );
		};
		add_filter( 'rop_post_sharing_api_args', $throw );
		$post_id = $this->share_instantly();

		$records = $this->records( Rop_InitAccounts::get_account_id() );

		$this->assertCount( 1, $records );
		$this->assertSame( 'The network refused the account. Reconnect it.', $records[0]['error'] );
		$this->assertSame( 'error', get_post_meta( $post_id, 'rop_publish_now_history', true )[0]['status'] );
	}

	/**
	 * A share that the plugin stopped itself has a reason too.
	 */
	public function test_share_without_a_reason_points_to_the_logs(): void {
		$this->add( 'twitter_1_1', array( 'success' => false ) );

		$this->assertSame( 'The post was not shared. See Sharing Logs for the details.', $this->records( 'twitter_1_1' )[0]['error'] );
	}

	/**
	 * Each account keeps its newest 100 shares.
	 */
	public function test_only_the_newest_100_shares_of_an_account_are_kept(): void {
		$this->add( 'telegram_9_9', array( 'post' => 500 ) );
		for ( $i = 1; $i <= 101; $i++ ) {
			$this->add( 'twitter_1_1', array( 'post' => $i ) );
		}

		$posts = array_column( $this->records( 'twitter_1_1' ), 'post' );

		$this->assertSame( range( 2, 101 ), $posts );
		$this->assertSame( array( 500 ), array_column( $this->records( 'telegram_9_9' ), 'post' ) );
	}

	/**
	 * The last successful share keeps its date after 100 failures.
	 */
	public function test_last_success_survives_100_failures(): void {
		$account_id = Rop_InitAccounts::get_account_id();
		$this->add( $account_id, array( 'sent' => (float) strtotime( '2026-12-27 04:41:00 UTC' ) ) );
		for ( $i = 0; $i < 100; $i++ ) {
			$this->add( $account_id, array( 'success' => false ) );
		}
		update_option( 'date_format', 'Y-m-d' );
		update_option( 'time_format', 'H:i' );

		$account = $this->request()['data']['accounts'][0];

		$this->assertSame(
			array(
				'id'           => $account_id,
				'name'         => 'X (Twitter): @roptest',
				'shared'       => 0,
				'failed'       => 100,
				'last_success' => '2026-12-27 04:41',
			),
			$account
		);
	}

	/**
	 * A share saved by another request is not lost, even when this one has the option cached.
	 */
	public function test_share_of_another_request_is_kept(): void {
		global $wpdb;

		$option = 'rop_share_history_' . md5( 'twitter_1_1' );
		$this->assertFalse( get_option( $option ) );
		$this->add( 'twitter_2_2', array( 'post' => 1 ) );
		$other = get_option( 'rop_share_history_' . md5( 'twitter_2_2' ) );
		// Written past the cache of this request, as another process does.
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => $option,
				'option_value' => serialize( $other ),
				'autoload'     => 'no',
			)
		);

		$this->add( 'twitter_1_1', array( 'post' => 2 ) );

		$this->assertSame( array( 1, 2 ), array_column( $this->records( 'twitter_1_1' ), 'post' ) );

		$wpdb->update( $wpdb->options, array( 'option_value' => serialize( $other ) ), array( 'option_name' => $option ) );
		$this->add( 'twitter_1_1', array( 'post' => 3 ) );

		$this->assertSame( array( 1, 3 ), array_column( $this->records( 'twitter_1_1' ), 'post' ) );
	}

	/**
	 * A share is left out while another request keeps the lock.
	 */
	public function test_share_is_left_out_while_the_history_is_locked(): void {
		global $wpdb;

		$lock  = 'rop_' . md5( $wpdb->prefix . 'rop_share_history_' . md5( 'twitter_1_1' ) );
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) );

		$this->add( 'twitter_1_1' );
		$this->assertSame( array(), $this->records( 'twitter_1_1' ) );

		$other->close();
		$this->add( 'twitter_1_1' );
		$this->assertCount( 1, $this->records( 'twitter_1_1' ) );
		$this->assertSame( '1', $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', $lock ) ) );
	}

	/**
	 * Sharing goes on when the history cannot be saved.
	 */
	public function test_failure_to_save_does_not_stop_sharing(): void {
		$thrown = 0;
		$throw  = static function () use ( &$thrown ): void {
			++$thrown;
			throw new Exception( 'The database is gone.' );
		};
		add_filter( 'pre_update_option_rop_share_history_' . md5( Rop_InitAccounts::get_account_id() ), $throw );

		$post_id = $this->share_instantly();

		$this->assertSame( 1, $thrown );
		$this->assertSame( 'success', get_post_meta( $post_id, 'rop_publish_now_history', true )[0]['status'] );
	}

	/**
	 * The records are not loaded on other admin pages.
	 */
	public function test_history_is_not_autoloaded(): void {
		$this->add( 'twitter_1_1' );
		wp_cache_delete( 'alloptions', 'options' );

		$this->assertArrayNotHasKey( 'rop_share_history_' . md5( 'twitter_1_1' ), wp_load_alloptions() );
	}

	/**
	 * The list holds all accounts in the order the shares happened, ten at a time.
	 */
	public function test_list_is_merged_sorted_and_paged(): void {
		$x = Rop_InitAccounts::get_account_id();
		for ( $i = 1; $i <= 12; $i++ ) {
			$post_id = self::factory()->post->create( array( 'post_title' => 'Share &amp; ' . $i ) );
			$this->add( $i % 2 ? $x : 'telegram_9_9', array(
				'post' => $post_id,
				'sent' => 1000 + $i / 100,
			) );
		}

		$first  = $this->request()['data'];
		$second = $this->request( array( 'page' => 2 ) )['data'];

		$this->assertSame(
			array( 'Share & 12', 'Share & 11', 'Share & 10', 'Share & 9', 'Share & 8', 'Share & 7', 'Share & 6', 'Share & 5', 'Share & 4', 'Share & 3' ),
			array_column( $first['records'], 'post' )
		);
		$this->assertSame( array( 'Telegram: Demo channel', 'X (Twitter): @roptest' ), array_slice( array_column( $first['records'], 'account' ), 0, 2 ) );
		$this->assertTrue( $first['has_more'] );
		$this->assertSame( array( 'Share & 2', 'Share & 1' ), array_column( $second['records'], 'post' ) );
		$this->assertFalse( $second['has_more'] );
	}

	/**
	 * The filters limit the list, not the totals of the accounts.
	 */
	public function test_list_is_filtered_by_account_and_result(): void {
		$x = Rop_InitAccounts::get_account_id();
		$this->add( $x );
		$this->add( $x, array( 'success' => false ) );
		$this->add( 'telegram_9_9', array( 'success' => false ) );

		$account = $this->request( array( 'account' => $x ) )['data'];
		$errors  = $this->request( array( 'result' => 'error' ) )['data'];
		$both    = $this->request( array( 'account' => 'telegram_9_9', 'result' => 'success' ) )['data'];

		$this->assertSame( array( 'X (Twitter): @roptest', 'X (Twitter): @roptest' ), array_column( $account['records'], 'account' ) );
		$this->assertSame( array( false, false ), array_column( $errors['records'], 'success' ) );
		$this->assertSame( array(), $both['records'] );
		$this->assertSame( array( 1, 0 ), array_column( $both['accounts'], 'shared' ) );
		$this->assertSame( array( 1, 1 ), array_column( $both['accounts'], 'failed' ) );
	}

	/**
	 * A deleted post is shown by its ID.
	 */
	public function test_deleted_post_is_shown_by_its_id(): void {
		$this->add( Rop_InitAccounts::get_account_id(), array( 'post' => 987654 ) );

		$this->assertSame( '#987654', $this->request()['data']['records'][0]['post'] );
	}

	/**
	 * Only administrators can read the history.
	 */
	public function test_history_needs_an_administrator(): void {
		$this->add( Rop_InitAccounts::get_account_id() );
		$this->assertCount( 1, $this->request()['data']['records'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 'rest_forbidden', $this->request()['code'] );
	}

	/**
	 * Removing an account deletes its history, and only that.
	 */
	public function test_removing_an_account_deletes_its_history(): void {
		$x = Rop_InitAccounts::get_account_id();
		$this->add( $x );
		$this->add( 'telegram_9_9' );
		$model = new Rop_Services_Model();

		$model->delete_active_accounts( $x );
		$this->assertCount( 1, $this->records( $x ), 'Turning an account off keeps its history.' );

		$model->remove_service_account( $x );
		$this->assertSame( array(), $this->records( $x ) );
		$this->assertCount( 1, $this->records( 'telegram_9_9' ) );

		$model->reset_authenticated_services();
		$this->assertSame( array(), $this->records( 'telegram_9_9' ) );
	}

	/**
	 * Uninstalling deletes the history when Housekeeping is on.
	 */
	public function test_uninstall_deletes_the_history_with_housekeeping(): void {
		global $wpdb;

		$this->add( 'twitter_1_1' );
		$data                                    = get_option( 'rop_data' );
		$data['general_settings']['housekeeping'] = true;
		update_option( 'rop_data', $data, false );
		defined( 'WP_UNINSTALL_PLUGIN' ) || define( 'WP_UNINSTALL_PLUGIN', 'tweet-old-post/tweet-old-post.php' );

		include dirname( __DIR__ ) . '/uninstall.php';

		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->options WHERE option_name LIKE 'rop\\_share\\_history\\_%'" ) );
	}

	/**
	 * What the networks answer, and what the service must pass on.
	 *
	 * @return array<string, array{0: string, 1: mixed, 2: array{id: string, url: string, error: string}}>
	 */
	public function network_answers(): array {
		$reconnect = 'The network refused the account. Reconnect it.';
		$limit     = 'The posting limit of the network was reached.';
		$duplicate = 'The network refused the post because it was already shared there.';
		$timeout   = 'The network did not answer in time.';
		$timed_out = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 5001 milliseconds' );
		$shared    = static function ( string $id, string $url = '' ): array {
			return array(
				'id'    => $id,
				'url'   => $url,
				'error' => '',
			);
		};
		$failed    = static function ( string $error ): array {
			return array(
				'id'    => '',
				'url'   => '',
				'error' => $error,
			);
		};

		return array(
			'Facebook shares'             => array( 'facebook', $this->http_answer( array( 'id' => '5_6' ) ), $shared( '5_6', 'https://www.facebook.com/5_6' ) ),
			'Facebook refuses the token'  => array( 'facebook', $this->http_answer( array( 'error' => array( 'message' => 'Any words', 'code' => 190 ) ), 400 ), $failed( $reconnect ) ),
			'Facebook is over its limit'  => array( 'facebook', $this->http_answer( array( 'error' => array( 'message' => 'Any words', 'code' => 32 ) ), 400 ), $failed( $limit ) ),
			'Facebook does not answer'    => array( 'facebook', $timed_out, $failed( $timeout ) ),
			'LinkedIn shares'             => array( 'linkedin', $this->http_answer( null, 201, array( 'x-restli-id' => 'urn:li:share:8' ) ), $shared( 'urn:li:share:8', 'https://www.linkedin.com/feed/update/urn:li:share:8' ) ),
			'LinkedIn refuses the token'  => array( 'linkedin', $this->http_answer( array( 'message' => 'The token used in the request has expired', 'status' => 401 ), 401 ), $failed( $reconnect ) ),
			'LinkedIn finds a duplicate'  => array( 'linkedin', $this->http_answer( array( 'message' => 'Content is a duplicate of urn:li:share:7' ), 422 ), $failed( $duplicate ) ),
			'LinkedIn does not answer'    => array( 'linkedin', $timed_out, $failed( $timeout ) ),
			'X is over its limit'         => array( 'twitter', $this->http_answer( array( 'server' => array( 'code' => 'limit_reached', 'message' => 'Any words' ) ) ), $failed( $limit ) ),
			'X finds a duplicate'         => array( 'twitter', $this->x_answer( array( 'status' => 403, 'detail' => 'You are not allowed to create a Tweet with duplicate content.' ) ), $failed( $duplicate ) ),
			'X is down'                   => array( 'twitter', $this->x_answer( array( 'status' => 503 ) ), $failed( 'The network could not be reached.' ) ),
			'Mastodon shares'             => array( 'mastodon', $this->http_answer( array( 'id' => '12', 'url' => 'https://m.test/@demo/12' ) ), $shared( '12', 'https://m.test/@demo/12' ) ),
			'Mastodon refuses the length' => array( 'mastodon', $this->http_answer( array( 'error' => 'Validation failed: Text character limit of 500 exceeded' ), 422 ), $failed( 'The text is too long for the network.' ) ),
			'Mastodon answers oddly'      => array( 'mastodon', $this->http_answer( array( 'id' => '12', 'url' => array( 'a' => 1 ) ) ), $shared( '12' ) ),
			'Mastodon adds a key'         => array( 'mastodon', $this->http_answer( array( 'id' => '12', 'url' => 'https://m.test/@demo/12?access_token=secret' ) ), $shared( '12', 'https://m.test/@demo/12' ) ),
			'Facebook answers oddly'      => array( 'facebook', $this->http_answer( array( 'error' => array( 'message' => 'Any words', 'code' => array( 1 ) ) ), 400 ), $failed( 'The post was not shared. See Sharing Logs for the details.' ) ),
			'Telegram does not answer'    => array( 'telegram', $timed_out, $failed( $timeout ) ),
			'Telegram refuses the token'  => array( 'telegram', $this->http_answer( array( 'ok' => false, 'error_code' => 401, 'description' => 'Any words' ), 401 ), $failed( $reconnect ) ),
			'Bluesky does not answer'     => array( 'bluesky', $timed_out, $failed( $timeout ) ),
			'Bluesky refuses the token'   => array( 'bluesky', $this->http_answer( array( 'error' => 'ExpiredToken', 'message' => 'Any words' ), 400 ), $failed( $reconnect ) ),
			'Bluesky refuses the post'    => array( 'bluesky', $this->http_answer( array( 'did' => 'did:plc:demo', 'accessJwt' => 'bluesky-secret', 'refreshJwt' => 'bluesky-secret', 'validationStatus' => 'unknown' ) ), $failed( 'The post was not shared. See Sharing Logs for the details.' ) ),
			'Telegram shares'             => array( 'telegram', $this->http_answer( array( 'ok' => true, 'result' => array( 'message_id' => 3 ) ) ), $shared( '3', 'https://t.me/demo/3' ) ),
		);
	}

	/**
	 * Every service passes on the ID and address of the post, or why it was not shared.
	 *
	 * @dataProvider network_answers
	 *
	 * @param string                                       $network  The service.
	 * @param array<string, mixed>|WP_Error                $answer   What the network answers.
	 * @param array{id: string, url: string, error: string} $expected The result.
	 */
	public function test_service_passes_on_the_answer_of_the_network( string $network, $answer, array $expected ): void {
		$this->answer = $answer;
		$credentials  = array(
			'facebook' => array(),
			'linkedin' => 'linkedin-secret',
			'twitter'  => array( 'rop_auth_token' => 'x-secret' ),
			'mastodon' => array(
				'domain'      => 'https://m.test',
				'oauth_token' => 'mastodon-secret',
			),
			'telegram' => array(
				'chat_id'      => '@demo',
				'access_token' => 'telegram-secret',
			),
			'bluesky'  => array(
				'identifier' => 'demo.test',
				'password'   => 'bluesky-secret',
				'did'        => 'did:plc:demo',
				'access_jwt' => 'bluesky-secret',
			),
		);
		update_option( 'rop_facebook_via_rs_app', 'true' );
		delete_transient( 'rop_twitter_limit_reset_' . wp_hash( 'x-secret' ) );
		$post_id = self::factory()->post->create();
		$service = ( new Rop_Services_Factory() )->build( $network );
		$service->set_credentials( (array) $credentials[ $network ] );

		$shared = $service->share(
			array(
				'post_id'           => $post_id,
				'account_id'        => $network . '_1_1',
				'service'           => $network,
				'title'             => 'Title',
				'content'           => 'Text',
				'hashtags'          => '',
				'post_url'          => 'https://example.test/post/',
				'short_url'         => '',
				'short_url_service' => '',
				'post_with_image'   => false,
				'post_image'        => '',
				'mimetype'          => array( 'type' => '' ),
			),
			array(
				'id'           => '1',
				'service'      => $network,
				'user'         => 'Demo',
				'credentials'  => $credentials[ $network ],
				'access_token' => 'facebook-secret',
				'is_company'   => false,
				'account_type' => '',
			)
		);

		$this->assertSame( '' === $expected['error'], (bool) $shared );
		$this->assertSame( $expected, $service->get_share_result() );
	}

	/**
	 * What the Pro plugin reports for an Instagram share, and what the service must pass on.
	 *
	 * @return array<string, array{0: string, 1: int, 2: string}>
	 */
	public function instagram_results(): array {
		return array(
			'shared'            => array( '789', 0, '' ),
			'token refused'     => array( '', 190, 'The network refused the account. Reconnect it.' ),
			'too many requests' => array( '', 4, 'The posting limit of the network was reached.' ),
			'no usable image'   => array( '', 9004, 'The post has no image that the network accepts.' ),
		);
	}

	/**
	 * The Facebook service passes on what the Pro plugin reports for Instagram.
	 *
	 * @dataProvider instagram_results
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @param string $id    The ID of the post.
	 * @param int    $code  The Graph API error code.
	 * @param string $error The reason to keep.
	 */
	public function test_instagram_result_is_passed_on( string $id, int $code, string $error ): void {
		define( 'ROP_PRO_VERSION', '3.1.0' );
		update_option(
			'tweet_old_post_pro_license_data',
			(object) array(
				'license'  => 'valid',
				'price_id' => 2,
			)
		);
		Rop_Pro_Instagram_Service::$result = array(
			'id'    => $id,
			'error' => 'Any words',
			'code'  => $code,
		);
		$service = new Rop_Facebook_Service();

		$service->share(
			array(
				'post_id'         => self::factory()->post->create(),
				'account_id'      => 'facebook_1_1',
				'service'         => 'facebook',
				'content'         => 'Text',
				'hashtags'        => '',
				'post_url'        => '',
				'post_with_image' => false,
			),
			array(
				'id'           => '1',
				'service'      => 'facebook',
				'user'         => 'Demo',
				'account_type' => 'instagram_account',
			)
		);

		$this->assertSame(
			array(
				'id'    => $id,
				'url'   => '',
				'error' => $error,
			),
			$service->get_share_result()
		);
	}
}
