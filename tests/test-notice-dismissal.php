<?php
/**
 * Admin notice dismissal tests.
 *
 * @package     ROP
 * @subpackage  Tests
 */

/**
 * Thrown in place of the redirect, so the handler's exit never runs.
 */
class Rop_Test_Redirect extends Exception {}

/**
 * The `rop_notice_dismissed` request handler.
 */
class Test_RopNoticeDismissal extends WP_UnitTestCase {

	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( 1 );
		add_filter( 'wp_redirect', array( $this, 'stop_redirect' ) );
	}

	public function tearDown(): void {
		remove_filter( 'wp_redirect', array( $this, 'stop_redirect' ) );
		$_REQUEST = array();
		unset( $_SERVER['HTTP_REFERER'] );
		parent::tearDown();
	}

	/**
	 * Report the redirect location instead of redirecting.
	 *
	 * @param string $location Redirect location.
	 *
	 * @throws Rop_Test_Redirect Always.
	 */
	public function stop_redirect( $location ) {
		throw new Rop_Test_Redirect( $location );
	}

	public function test_request_without_a_nonce_is_refused() {
		$_REQUEST = array( 'rop_notice_id' => 'rop_test_notice' );

		$this->expectException( WPDieException::class );
		Rop_Admin_Notices_Helpers::rop_notice_dismissed();
	}

	public function test_dismissal_without_a_referer_returns_to_the_dashboard() {
		$this->assertTrue( Rop_Admin_Notices_Helpers::rop_should_show_notice( 1, 'rop_test_notice' ) );

		$_REQUEST = array(
			'rop_notice_id'    => 'rop_test_notice',
			'rop_notice_nonce' => wp_create_nonce( 'rop_notice_nonce_value' ),
		);

		try {
			Rop_Admin_Notices_Helpers::rop_notice_dismissed();
			$this->fail( 'The dismissal must redirect.' );
		} catch ( Rop_Test_Redirect $redirect ) {
			$this->assertSame( admin_url(), $redirect->getMessage() );
		}
		$this->assertFalse( Rop_Admin_Notices_Helpers::rop_should_show_notice( 1, 'rop_test_notice' ), 'The notice stays dismissed.' );
	}

	public function test_dismissal_with_an_off_site_referer_returns_to_the_dashboard() {
		$_REQUEST                = array(
			'rop_notice_id'    => 'rop_test_notice',
			'rop_notice_nonce' => wp_create_nonce( 'rop_notice_nonce_value' ),
		);
		$_SERVER['HTTP_REFERER'] = 'https://evil.example/';

		try {
			Rop_Admin_Notices_Helpers::rop_notice_dismissed();
			$this->fail( 'The dismissal must redirect.' );
		} catch ( Rop_Test_Redirect $redirect ) {
			$this->assertSame( admin_url(), $redirect->getMessage() );
		}
	}

	public function test_dismissal_returns_to_the_referring_admin_page() {
		$_REQUEST                = array(
			'rop_notice_id'    => 'rop_test_notice',
			'rop_notice_nonce' => wp_create_nonce( 'rop_notice_nonce_value' ),
		);
		$_SERVER['HTTP_REFERER'] = admin_url( 'edit.php' );

		try {
			Rop_Admin_Notices_Helpers::rop_notice_dismissed();
			$this->fail( 'The dismissal must redirect.' );
		} catch ( Rop_Test_Redirect $redirect ) {
			$this->assertSame( admin_url( 'edit.php' ), $redirect->getMessage() );
		}
	}
}
