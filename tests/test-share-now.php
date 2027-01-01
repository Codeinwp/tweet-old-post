<?php
/**
 * Tests for "Share now" in the sharing queue.
 *
 * @package     ROP
 * @subpackage  Tests
 */

/**
 * Test that a queued post is sent at once, and only once.
 */
class Test_RopShareNow extends WP_UnitTestCase {

	const ACCOUNT = 'telegram_s1_a1';

	/**
	 * Messages sent to the network.
	 *
	 * @var list<string>
	 */
	private $sent = array();

	/**
	 * HTTP status the network answers a message with, and a connection test.
	 *
	 * @var array{send: int, test: int}
	 */
	private $status = array(
		'send' => 200,
		'test' => 200,
	);

	/**
	 * Runs once while the next message is on its way.
	 *
	 * @var callable|null
	 */
	private $during_send = null;

	/**
	 * Connect an account with ten posts, and answer for the network.
	 */
	public function set_up(): void {
		parent::set_up();
		add_filter( 'rop_dont_work_on_staging', '__return_false' );
		add_filter( 'pre_http_request', array( $this, 'answer' ), 10, 3 );

		foreach ( range( 1, 10 ) as $i ) {
			self::factory()->post->create( array( 'post_title' => "Queued $i.", 'post_date' => gmdate( 'Y-m-d H:i:s', strtotime( '-2 months' ) ) ) );
		}
		$services = new Rop_Services_Model();
		$services->add_authenticated_service(
			array(
				'telegram_s1' => array(
					'id'                 => 's1',
					'service'            => 'telegram',
					'credentials'        => array( 'chat_id' => '@demo', 'access_token' => '1:token' ),
					'available_accounts' => array( array( 'id' => 'a1', 'service' => 'telegram', 'active' => true, 'user' => 'Demo', 'account' => '', 'img' => '' ) ),
				),
			)
		);
		$services->add_active_accounts( self::ACCOUNT );
		( new Rop_Queue_Model() )->build_queue();
	}

	/**
	 * Answer for Telegram.
	 *
	 * @param mixed                $preempt Unused.
	 * @param array<string, mixed> $args    Request arguments.
	 * @param string               $url     Request URL.
	 *
	 * @return array<string, mixed>
	 */
	public function answer( $preempt, $args, $url ): array {
		$status = $this->status['test'];
		if ( false !== strpos( $url, '/sendMessage' ) ) {
			$status       = $this->status['send'];
			$this->sent[] = (string) preg_replace( '/(Queued \d+\.).*/s', '$1', $args['body']['text'] );
			if ( $this->during_send ) {
				$during            = $this->during_send;
				$this->during_send = null;
				$during();
			}
		}

		return array( 'response' => array( 'code' => $status ), 'body' => wp_json_encode( array( 'status' => 'success', 'ok' => 200 === $status, 'result' => array( 'message_id' => 1 ) ) ), 'headers' => array() );
	}

	/**
	 * The posts in the saved queue, in the order of their events.
	 *
	 * @return list<int>
	 */
	private function queued(): array {
		return array_merge( array(), ...array_values( get_option( 'rop_queue' )['queue'][ self::ACCOUNT ] ) );
	}

	/**
	 * Make the first events of the queue due.
	 *
	 * @param int $count How many.
	 */
	private function make_due( int $count = 1 ): void {
		$scheduler = new Rop_Scheduler_Model();
		$events    = $scheduler->get_upcoming_events( self::ACCOUNT );
		for ( $i = 0; $i < $count; $i++ ) {
			$events[ $i ] = Rop_Scheduler_Model::get_current_time() - ( $count - $i ) * MINUTE_IN_SECONDS;
		}
		$scheduler->update_timeline( $events, self::ACCOUNT );
	}

	/**
	 * Share a post now.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return string The error message, empty when shared.
	 */
	private function share_now( int $post_id ): string {
		$result = ( new Rop_Admin() )->share_now( $post_id, self::ACCOUNT );

		return is_wp_error( $result ) ? $result->get_error_message() : '';
	}

	/**
	 * Call the dashboard API.
	 *
	 * @param int $post_id The post ID.
	 */
	private function api( int $post_id ): WP_REST_Response {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new WP_REST_Request( 'POST', '/tweet-old-post/v8/api' );
		$request->set_query_params( array( 'req' => 'share_queue_event' ) );
		$request->set_body( wp_json_encode( array( 'post_id' => $post_id, 'account_id' => self::ACCOUNT ) ) );

		return rest_do_request( $request );
	}

	/**
	 * A shared post leaves the queue and counts as shared; the rest of the queue stays.
	 */
	public function test_post_goes_out_once(): void {
		$before = $this->queued();
		$hooks  = array( did_action( 'rop_before_share' ), did_action( 'rop_after_share' ) );

		$this->assertSame( '', $this->share_now( $before[1] ) );

		$this->assertSame( array( get_the_title( $before[1] ) ), $this->sent );
		$this->assertNotContains( $before[1], $this->queued() );
		$this->assertSame( array(), array_diff( $before, $this->queued(), array( $before[1] ) ), 'The other posts must stay.' );
		$this->assertTrue( ( new Rop_Posts_Selector_Model() )->buffer_has_post_id( self::ACCOUNT, $before[1] ) );
		$this->assertSame( array( $hooks[0] + 1, $hooks[1] + 1 ), array( did_action( 'rop_before_share' ), did_action( 'rop_after_share' ) ) );
		$this->assertFalse( wp_next_scheduled( 'rop_cron_job' ), 'Sharing must not start the schedule.' );

		$this->assertStringStartsWith( 'it cannot be shared now', $this->share_now( $before[1] ) );
		$this->assertCount( 1, $this->sent );
	}

	/**
	 * A failed share keeps the post in its place, gives a safe reason, and can be tried again.
	 */
	public function test_failed_share_keeps_the_post(): void {
		$before         = $this->queued();
		$events         = ( new Rop_Scheduler_Model() )->get_upcoming_events( self::ACCOUNT );
		$this->status   = array( 'send' => 401, 'test' => 401 );
		$this->assertSame( 'the account needs to be reconnected.', $this->share_now( $before[0] ) );
		$this->assertSame( $before, $this->queued() );
		$this->assertSame( $events, ( new Rop_Scheduler_Model() )->get_upcoming_events( self::ACCOUNT ) );
		$this->assertFalse( ( new Rop_Posts_Selector_Model() )->buffer_has_post_id( self::ACCOUNT, $before[0] ) );

		$this->status['test'] = 200;
		$this->assertSame( 'see the Sharing Logs for the reason.', $this->share_now( $before[0] ) );

		$break = static function () {
			throw new Error( 'broken' );
		};
		add_action( 'rop_before_share', $break );
		$this->assertSame( 'see the Sharing Logs for the reason.', $this->share_now( $before[0] ) );
		remove_action( 'rop_before_share', $break );

		$this->status['send'] = 200;
		$this->assertSame( '', $this->share_now( $before[0] ) );
	}

	/**
	 * A post outside the queue, or one that was unpublished after it was queued, is not sent.
	 */
	public function test_only_queued_published_posts_are_sent(): void {
		$queued = $this->queued();
		$this->assertNotSame( '', $this->share_now( self::factory()->post->create() ) );
		wp_update_post( array( 'ID' => $queued[0], 'post_status' => 'draft' ) );
		$this->assertNotSame( '', $this->share_now( $queued[0] ) );
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * The sharing job and a second click leave a post alone while it is being sent.
	 *
	 * It also holds when an object cache drops what it has.
	 */
	public function test_nothing_else_sends_the_post_meanwhile(): void {
		$before            = wp_using_ext_object_cache( true );
		$post              = $this->queued()[0];
		$this->during_send = function () use ( $post ) {
			wp_cache_flush();
			// An unchanged option is not saved, so give the claim another end than a second click would.
			update_option( Rop_Queue_Model::CLAIMS_OPTION, array( self::ACCOUNT . '|' . $post => time() + 60 ) );
			$this->assertNotSame( '', $this->share_now( $post ) );
			$this->make_due();
			( new Rop_Admin() )->rop_cron_job();
		};

		$this->assertSame( '', $this->share_now( $post ) );
		$this->assertSame( array( get_the_title( $post ) ), $this->sent );

		// The time slot stays, with another post.
		( new Rop_Admin() )->rop_cron_job();
		wp_using_ext_object_cache( $before );
		$this->assertCount( 2, array_unique( $this->sent ) );
		$this->assertCount( 2, $this->sent );
	}

	/**
	 * When the share fails after its time came, the next run of the job sends the post.
	 */
	public function test_job_sends_the_post_after_a_failed_share(): void {
		$post              = $this->queued()[0];
		$this->status      = array( 'send' => 500, 'test' => 200 );
		$this->during_send = function () {
			$this->make_due();
			( new Rop_Admin() )->rop_cron_job();
		};
		$this->assertNotSame( '', $this->share_now( $post ) );
		$this->assertCount( 1, $this->sent );

		$this->status['send'] = 200;
		( new Rop_Admin() )->rop_cron_job();
		$this->assertSame( array( get_the_title( $post ), get_the_title( $post ) ), $this->sent );
	}

	/**
	 * A job that is already running neither repeats a post shared meanwhile nor puts it back in the queue.
	 * The time slot of that post goes to another one.
	 */
	public function test_running_job_respects_posts_shared_meanwhile(): void {
		list( $first, $second, $third, $later ) = $this->queued();
		$this->make_due( 3 );
		$this->during_send = function () use ( $second, $later ) {
			$this->assertSame( '', $this->share_now( $second ) );
			$this->assertSame( '', $this->share_now( $later ) );
		};

		( new Rop_Admin() )->rop_cron_job();

		$this->assertCount( 5, $this->sent );
		$this->assertCount( 5, array_unique( $this->sent ) );
		$this->assertSame( array_map( 'get_the_title', array( $first, $second, $later ) ), array_slice( $this->sent, 0, 3 ) );
		$this->assertSame( get_the_title( $third ), $this->sent[4] );
		$this->assertSame( array(), array_intersect( array( $first, $second, $later ), $this->queued() ) );
	}

	/**
	 * A job that loaded the queue before "Share now" changed it does not save the old queue again.
	 */
	public function test_running_job_keeps_the_changed_queue(): void {
		list( $first, , , $later ) = $this->queued();
		$this->make_due();
		$time = ( new Rop_Scheduler_Model() )->get_upcoming_events( self::ACCOUNT )[0];
		$job  = new Rop_Queue_Model();
		$this->assertSame( '', $this->share_now( $later ) );

		$this->assertSame( array( $first ), $job->take_event( $time, self::ACCOUNT ) );
		$this->assertNotContains( $first, $this->queued() );
		$this->assertNotContains( $later, $this->queued() );
	}

	/**
	 * The API refuses without the Business features.
	 */
	public function test_api_needs_the_plan(): void {
		$this->assertSame( 403, $this->api( $this->queued()[0] )->get_status() );
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * With the plan the API shares the post, and explains a failure.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_api_shares_with_the_plan(): void {
		define( 'ROP_PRO_VERSION', '3.1.0' );
		update_option( 'tweet_old_post_pro_license_data', (object) array( 'license' => 'valid', 'price_id' => 2 ) );
		eval( 'class Rop_Pro_Api {}' );
		$post = $this->queued()[0];

		$this->status = array( 'send' => 401, 'test' => 401 );
		$this->assertSame( array( 'shared' => false, 'message' => 'Could not share this post: the account needs to be reconnected.' ), $this->api( $post )->get_data()['data'] );
		$this->status['send'] = 200;
		$this->assertSame( array( 'shared' => true, 'message' => 'Shared' ), $this->api( $post )->get_data()['data'] );
	}
}
