<?php
/**
 * Test the order in which the content variations of a post are shared.
 *
 * @package     ROP
 * @subpackage  Tests
 */

/**
 * Class Test_RopVariationOrder
 */
class Test_RopVariationOrder extends WP_UnitTestCase {

	/**
	 * The account that shares.
	 */
	const ACCOUNT = 'telegram_1_2';

	/**
	 * The post with three variations.
	 *
	 * @var int
	 */
	private $post_id;

	/**
	 * Whether Telegram accepts the shares.
	 *
	 * @var bool
	 */
	private $accept = true;

	/**
	 * The bodies of the shares that reached Telegram.
	 *
	 * @var list<string>
	 */
	private $sent = array();

	/**
	 * Set up a Telegram account and a post with variations shared in order, with requests intercepted.
	 */
	public function set_up(): void {
		parent::set_up();

		$account = array(
			'id'      => '2',
			'service' => 'telegram',
			'user'    => 'roptest',
			'active'  => true,
		);
		update_option(
			'rop_data',
			array(
				'services'         => array(
					'telegram_1' => array(
						'id'                 => '1',
						'service'            => 'telegram',
						'credentials'        => array(
							'access_token' => 'token',
							'chat_id'      => '2',
						),
						'available_accounts' => array( $account ),
					),
				),
				'active_accounts'  => array( self::ACCOUNT => $account ),
				'general_settings' => array(
					'custom_messages'             => true,
					'custom_messages_share_order' => true,
				),
			)
		);
		$this->post_id = self::factory()->post->create( array( 'post_date' => gmdate( 'Y-m-d H:i:s', strtotime( '-2 months' ) ) ) );
		$this->set_variations( array( 'First', 'Second', 'Third' ) );

		add_filter( 'rop_dont_work_on_staging', '__return_false' );
		add_filter( 'pre_http_request', array( $this, 'intercept_request' ), 10, 3 );
	}

	/**
	 * Remove the filters added in set_up().
	 */
	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'intercept_request' ), 10 );
		remove_filter( 'rop_dont_work_on_staging', '__return_false' );

		parent::tear_down();
	}

	/**
	 * Answer every outbound request.
	 *
	 * @param false|array|WP_Error $preempt Whether to preempt the request.
	 * @param array<string, mixed> $args    Request arguments.
	 * @param string               $url     Request URL.
	 * @return array<string, mixed>
	 */
	public function intercept_request( $preempt, array $args, string $url ): array {
		$body = array( 'status' => 'success' );
		if ( 0 === strpos( $url, 'https://api.telegram.org/' ) ) {
			$this->sent[] = (string) wp_json_encode( $args['body'] );
			$body = $this->accept ? array( 'ok' => true, 'result' => array( 'message_id' => 1 ) ) : array( 'ok' => false, 'description' => 'Refused' );
		}

		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( $body ),
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Showing the queue does not move the post to another variation.
	 */
	public function test_showing_the_queue_keeps_the_variation(): void {
		( new Rop_Cron_Helper() )->create_cron();

		for ( $i = 0; $i < 3; $i++ ) {
			$queue = ( new Rop_Queue_Model() )->get_ordered_queue();
			$this->assertNotEmpty( $queue );
			$this->assertSame( 'First', $queue[0]['post_data']['content']['content'] );
		}
	}

	/**
	 * A scheduled share moves to the next variation, and a refused one keeps its variation.
	 */
	public function test_scheduled_share_moves_to_the_next_variation(): void {
		// Start at the second variation, so that a reset to the first one would show.
		$this->share_instantly();

		$this->accept = false;
		$this->assertStringContainsString( 'Second', $this->share_on_schedule() );
		$this->assertSame( 'Second', $this->next_content() );

		$this->accept = true;
		$this->assertStringContainsString( 'Second', $this->share_on_schedule() );
		$this->assertSame( 'Third', $this->next_content() );
	}

	/**
	 * Instant shares go through the variations in order, and a refused share keeps its variation.
	 */
	public function test_instant_shares_follow_the_order(): void {
		$this->accept = false;
		$this->share_instantly();
		$this->assertSame( 'First', $this->next_content() );

		$this->accept = true;
		foreach ( array( 'Second', 'Third', 'First' ) as $expected ) {
			$this->share_instantly();
			$this->assertSame( $expected, $this->next_content() );
		}
	}

	/**
	 * A stored position past the last variation starts over.
	 */
	public function test_removed_variation_starts_over(): void {
		update_post_meta( $this->post_id, 'rop_variation_index', array( self::ACCOUNT => 2 ) );
		$this->set_variations( array( 'First', 'Second' ) );

		$this->assertSame( 'First', $this->next_content() );
	}

	/**
	 * Save the variations of the post.
	 *
	 * @param list<string> $texts The variation texts.
	 */
	private function set_variations( array $texts ): void {
		$variations = array();
		foreach ( $texts as $text ) {
			$variations[] = array( 'rop_custom_description' => $text );
		}
		update_post_meta( $this->post_id, 'rop_custom_messages_group', $variations );
	}

	/**
	 * The content the next share will use.
	 */
	private function next_content(): string {
		return ( new Rop_Queue_Model() )->prepare_post_object( $this->post_id, self::ACCOUNT )['content'];
	}

	/**
	 * Make the next scheduled share due and run the job.
	 *
	 * @return string The body that was sent.
	 */
	private function share_on_schedule(): string {
		( new Rop_Queue_Model() )->build_queue();
		$scheduler = new Rop_Scheduler_Model();
		$events    = $scheduler->get_upcoming_events( self::ACCOUNT );
		$events[0] = Rop_Scheduler_Model::get_current_time() - MINUTE_IN_SECONDS;
		$scheduler->update_timeline( $events, self::ACCOUNT );

		$this->sent = array();
		( new Rop_Admin() )->rop_cron_job();
		$this->assertCount( 1, $this->sent, 'The post should reach Telegram once.' );

		return $this->sent[0];
	}

	/**
	 * Queue the post for an instant share and run the job.
	 */
	private function share_instantly(): void {
		update_post_meta( $this->post_id, 'rop_publish_now', 'yes' );
		update_post_meta( $this->post_id, 'rop_publish_now_status', 'queued' );
		update_post_meta( $this->post_id, 'rop_publish_now_accounts', array( self::ACCOUNT => '' ) );
		update_post_meta(
			$this->post_id,
			'rop_publish_now_history',
			array(
				array(
					'account'   => self::ACCOUNT,
					'service'   => 'telegram',
					'timestamp' => time(),
					'status'    => 'queued',
				),
			)
		);
		$this->sent = array();
		( new Rop_Admin() )->rop_cron_job_publish_now();
		$this->assertCount( 1, $this->sent, 'The post should reach Telegram once.' );
	}
}
