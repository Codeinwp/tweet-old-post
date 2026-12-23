<?php
/**
 * Tests the token checks on the remote cron REST endpoints.
 *
 * @package     ROP
 * @subpackage  Tests
 */

use RopCronSystem\Endpoint_Ping_Server\Rop_Ping_System;
use RopCronSystem\Endpoint_Ping_Server\Rop_Registration_Check;

/**
 * Remote cron endpoint authorization tests.
 */
class Test_RopRemoteCronAuth extends WP_UnitTestCase {

	private const DO_SHARE           = '/share-now/v1/do-share';
	private const REGISTRATION_CHECK = '/tweet-old-post-cron/v1/registration-check';
	private const TOKEN              = '9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08';

	/**
	 * Original $_SERVER values.
	 *
	 * @var array<string, mixed>
	 */
	private array $original_server;

	/**
	 * REST server in place before the test.
	 */
	private ?WP_REST_Server $original_rest_server;

	/**
	 * Register the remote cron routes for a logged-out visitor.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->original_server      = $_SERVER;
		$this->original_rest_server = $GLOBALS['wp_rest_server'] ?? null;

		wp_set_current_user( 0 );

		// Make wp_send_json() throw instead of ending the process.
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', array( $this, 'get_wp_die_handler' ) );

		( new Rop_Ping_System() )->init_rest_api_route();
		( new Rop_Registration_Check() )->init_rest_api_route();

		$GLOBALS['wp_rest_server'] = new WP_REST_Server();
		do_action( 'rest_api_init', $GLOBALS['wp_rest_server'] );
	}

	/**
	 * Restore the globals changed by the test.
	 */
	public function tear_down(): void {
		$_SERVER                   = $this->original_server;
		$GLOBALS['wp_rest_server'] = $this->original_rest_server;

		parent::tear_down();
	}

	/**
	 * Send a POST request and return its status and decoded body.
	 *
	 * @param array<string, mixed> $params Request parameters.
	 *
	 * @return array{status: int, body: mixed}
	 */
	private function post( string $route, array $params = array() ): array {
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_body_params( $params );

		ob_start();
		try {
			$response = rest_do_request( $request );

			return array(
				'status' => $response->get_status(),
				'body'   => $response->get_data(),
			);
		} catch ( WPDieException $exception ) {
			return array(
				'status' => 200,
				'body'   => json_decode( (string) ob_get_contents(), true ),
			);
		} finally {
			ob_end_clean();
		}
	}

	/**
	 * Call the share endpoint with the given authorization data.
	 *
	 * @return array{status: int, body: mixed}
	 */
	private function post_share( string $authorization ): array {
		$_SERVER['HTTP_ROP_AUTHORIZATION'] = base64_encode( $authorization );

		return $this->post( self::DO_SHARE );
	}

	/**
	 * An empty token never authorizes a share, but the stored token does.
	 */
	public function test_share_requires_the_stored_token(): void {
		delete_option( 'rop_access_token' );
		$this->assertSame( 401, $this->post_share( 'token=' )['status'] );
		$this->assertSame( 401, $this->post_share( 'token=' . self::TOKEN )['status'] );

		update_option( 'rop_access_token', self::TOKEN );
		$this->assertSame( 401, $this->post_share( 'token=' )['status'] );
		$this->assertSame( 401, $this->post_share( 'token=wrong' )['status'] );
		$this->assertSame(
			array(
				'status' => 200,
				'body'   => array(
					'success'            => false,
					'next-time-to-share' => false,
				),
			),
			$this->post_share( 'token=' . self::TOKEN ),
			'The stored token must reach the share callback, which has nothing scheduled here.'
		);
	}

	/**
	 * An array token is refused instead of causing a fatal error.
	 */
	public function test_share_refuses_an_array_token(): void {
		update_option( 'rop_access_token', self::TOKEN );

		$this->assertSame( 401, $this->post_share( 'token[]=' . self::TOKEN )['status'] );
	}

	/**
	 * A key that decodes to nothing never matches an empty stored token.
	 */
	public function test_registration_check_requires_the_stored_token(): void {
		update_option( 'rop_access_token', '' );
		$response = $this->post( self::REGISTRATION_CHECK, array( 'registration_key' => '!' ) );
		$this->assertFalse( $response['body']['success'] );

		update_option( 'rop_access_token', self::TOKEN );
		$response = $this->post( self::REGISTRATION_CHECK, array( 'registration_key' => base64_encode( 'wrong' ) ) );
		$this->assertFalse( $response['body']['success'] );

		$response = $this->post( self::REGISTRATION_CHECK, array( 'registration_key' => base64_encode( self::TOKEN ) ) );
		$this->assertTrue( $response['body']['success'] );
	}

	/**
	 * An array key is a bad request instead of a fatal error.
	 */
	public function test_registration_check_refuses_an_array_key(): void {
		$response = $this->post( self::REGISTRATION_CHECK, array( 'registration_key' => array( 'x' ) ) );

		$this->assertSame( 400, $response['status'] );
	}
}
