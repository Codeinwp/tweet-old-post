<?php
/**
 * Test the sign-in callbacks with parameters that fail the checks.
 *
 * @package     ROP
 * @subpackage  Tests
 */

/**
 * Class Test_RopSignInCallback
 *
 * The callbacks need a session, so each test runs in its own process.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Test_RopSignInCallback extends WP_UnitTestCase {

	/**
	 * A failed Facebook sign-in ends with a message, and stores no token.
	 *
	 * @dataProvider provide_facebook_callbacks
	 *
	 * @param array<string, mixed> $query   The callback parameters.
	 * @param string               $message Text of the log entry.
	 *
	 * @covers Rop_Facebook_Service::authorize
	 */
	public function test_failed_facebook_sign_in_is_logged( array $query, string $message ): void {
		session_start();
		$_SESSION['rop_facebook_credentials'] = array(
			'app_id' => '1',
			'secret' => 'secret',
		);
		$_SESSION['FBRLH_state']              = 'expected';
		$_GET                                 = $query;
		add_filter( 'pre_http_request', '__return_empty_array' );

		$this->assertFalse( ( new Rop_Facebook_Service() )->authorize() );

		$this->assertStringContainsString( $message, implode( "\n", wp_list_pluck( ( new Rop_Logger() )->get_logs(), 'message' ) ) );
		$this->assertArrayNotHasKey( 'rop_facebook_token', $_SESSION );
	}

	/**
	 * @return array<string, array{array<string, mixed>, string}>
	 */
	public function provide_facebook_callbacks(): array {
		return array(
			'wrong state'   => array( array( 'code' => 'x', 'state' => 'wrong' ), 'Cross-site request forgery validation failed' ),
			'state is list' => array( array( 'code' => 'x', 'state' => array( 'x' ) ), 'Facebook sign-in failed' ),
			'code is list'  => array( array( 'code' => array( 'x' ), 'state' => 'expected' ), 'Facebook sign-in failed' ),
			'refused'       => array( array( 'error' => 'access_denied', 'state' => 'expected' ), 'access_denied' ),
		);
	}

	/**
	 * Tumblr and Pinterest refuse a parameter that is not text before using their libraries, which only Pro has.
	 *
	 * @dataProvider provide_pro_services
	 *
	 * @param class-string<Rop_Services_Abstract> $service The service class.
	 * @param array<string, mixed>                $session The session of a started sign-in.
	 * @param string                              $param   The callback parameter.
	 * @param string                              $message Text of the log entry.
	 */
	public function test_callback_parameter_that_is_a_list_is_refused( string $service, array $session, string $param, string $message ): void {
		session_start();
		$_SESSION = $session;
		$_GET     = array( $param => array( 'x' ) );

		$this->assertFalse( ( new $service() )->authorize() );

		$this->assertStringContainsString( $message, implode( "\n", wp_list_pluck( ( new Rop_Logger() )->get_logs(), 'message' ) ) );
		$this->assertSame( $session, $_SESSION );
	}

	/**
	 * @return array<string, array{class-string<Rop_Services_Abstract>, array<string, mixed>, string, string}>
	 */
	public function provide_pro_services(): array {
		return array(
			'tumblr'    => array(
				Rop_Tumblr_Service::class,
				array(
					'rop_tumblr_credentials'   => array( 'consumer_key' => 'key', 'consumer_secret' => 'secret' ),
					'rop_tumblr_request_token' => array( 'oauth_token' => 'token', 'oauth_token_secret' => 'secret' ),
				),
				'oauth_verifier',
				'Tumblr sign-in failed',
			),
			'pinterest' => array(
				Rop_Pinterest_Service::class,
				array( 'rop_pinterest_credentials' => array( 'app_id' => '1', 'secret' => 'secret' ) ),
				'code',
				'Pinterest sign-in failed',
			),
		);
	}
}
