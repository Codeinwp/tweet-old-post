<?php
/**
 * Tests for the address that a sign-in returns to.
 *
 * @package ROP
 */

/**
 * The address says that an account was connected only when it was stored.
 */
class Test_Rop_Sign_In_Return extends WP_UnitTestCase {

	/**
	 * Finish a sign-in and read where it leads.
	 *
	 * @param class-string<Rop_Services_Abstract> $class_name       The service.
	 * @param bool                                $is_authenticated Whether the network accepted it.
	 * @return string The address, or an empty string without a redirect.
	 */
	private function get_return_address( $class_name, $is_authenticated ) {
		$data    = array( 'id' => '42', 'service' => 'example', 'credentials' => array(), 'available_accounts' => array() );
		$service = $this->getMockBuilder( $class_name )->onlyMethods( array( 'maybe_authenticate', 'get_service' ) )->getMock();
		$service->method( 'maybe_authenticate' )->willReturn( $is_authenticated );
		$service->method( 'get_service' )->willReturn( $data );
		$property = new ReflectionProperty( $class_name, 'service' );
		$property->setAccessible( true );
		$property->setValue( $service, $is_authenticated ? $data : null );

		$leave = function ( $location ) {
			throw new RuntimeException( $location ); // Before the exit().
		};
		add_filter( 'wp_redirect', $leave );
		try {
			@$service->authorize(); // @ hides the notices about headers that PHPUnit already sent.
			return '';
		} catch ( RuntimeException $exception ) {
			return $exception->getMessage();
		} finally {
			remove_filter( 'wp_redirect', $leave );
		}
	}

	public function test_x_says_that_the_account_was_connected() {
		$_GET['code']  = 'example';
		$_GET['state'] = 'example';
		try {
			$this->assertStringContainsString( 'page=TweetOldPost&rop_connected=1', $this->get_return_address( Rop_Twitter_Service::class, true ) );
			$this->assertSame( '', $this->get_return_address( Rop_Twitter_Service::class, false ) );
		} finally {
			unset( $_GET['code'], $_GET['state'] );
		}
	}

	public function test_mastodon_says_it_only_for_a_stored_account() {
		add_filter( 'pre_http_request', '__return_empty_array' );
		$credentials = array( 'rop_mastodon_credentials' => array( 'md_domain' => 'https://example.test', 'consumer_key' => 'key', 'consumer_secret' => 'secret' ) );
		$original    = isset( $_SESSION ) ? $_SESSION : array();
		try {
			$_SESSION = $credentials;
			$this->assertStringContainsString( 'page=TweetOldPost&rop_connected=1', $this->get_return_address( Rop_Mastodon_Service::class, true ) );
			$_SESSION = $credentials;
			$this->assertStringEndsWith( 'page=TweetOldPost', $this->get_return_address( Rop_Mastodon_Service::class, false ) );
		} finally {
			$_SESSION = $original;
		}
	}
}
