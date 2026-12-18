<?php
/**
 * ROP Test Telegram sharing for PHPUnit.
 *
 * @package     ROP
 * @subpackage  Tests
 */

/**
 * Test the Telegram share payload.
 */
class Test_RopTelegramShare extends WP_UnitTestCase {

	/**
	 * Bodies of the Telegram Bot API requests captured during a share.
	 *
	 * @var list<array<string, mixed>>
	 */
	private $captured_bodies = array();

	/**
	 * Capture every outbound request and answer it with a successful response.
	 *
	 * @param false|array|WP_Error $preempt Whether to preempt the request.
	 * @param array<string, mixed> $args    Request arguments.
	 * @param string               $url     Request URL.
	 * @return array<string, mixed>
	 */
	public function intercept_request( $preempt, array $args, string $url ): array {
		if ( 0 === strpos( $url, 'https://api.telegram.org/' ) ) {
			$this->captured_bodies[] = $args['body'];
		}

		$body = ROP_POST_LOGS_API === $url ? array( 'status' => 'success' ) : array(
			'ok'     => true,
			'result' => array( 'message_id' => 1 ),
		);

		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( $body ),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Intercept HTTP and allow sharing on the test site.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->captured_bodies = array();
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
	 * An image share for a post without an image falls back to a link post to the same chat.
	 *
	 * @covers Rop_Telegram_Service::share
	 */
	public function test_image_share_without_image_falls_back_to_link_post_in_same_chat(): void {
		$post_id = self::factory()->post->create();
		$service = new Rop_Telegram_Service();

		$shared = $service->share(
			array(
				'post_id'         => $post_id,
				'account_id'      => 'telegram_123_456',
				'service'         => 'telegram',
				'title'           => 'Telegram fallback test',
				'content'         => 'Telegram fallback test',
				'hashtags'        => '',
				'post_url'        => get_permalink( $post_id ),
				'post_with_image' => 'yes',
				'post_image'      => '',
			),
			array(
				'user'        => 'Test Channel',
				'credentials' => array(
					'chat_id'      => '-100123',
					'access_token' => 'rop-test-token',
				),
			)
		);

		$this->assertTrue( $shared );
		$this->assertCount( 1, $this->captured_bodies );
		$this->assertSame( '-100123', $this->captured_bodies[0]['chat_id'] );
	}
}
