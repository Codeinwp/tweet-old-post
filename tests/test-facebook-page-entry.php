<?php
/**
 * ROP Test Facebook page entries for PHPUnit.
 *
 * @package    ROP
 * @subpackage Tests
 */

/**
 * Test that the add_account_fb request handles a page entry that is not a string.
 */
class Test_RopFacebookPageEntry extends WP_UnitTestCase {

	/**
	 * A page entry that is an array is rejected and nothing is stored.
	 */
	public function test_rejects_a_page_entry_that_is_not_a_string(): void {
		$request = new WP_REST_Request( 'POST', '/example' );
		$request->set_param( 'req', 'add_account_fb' );
		$request->set_body(
			wp_json_encode(
				array(
					'id'    => base64_encode( serialize( '1' ) ),
					'pages' => array( array() ),
				)
			)
		);

		$response = ( new Rop_Rest_Api() )->api( $request );

		$this->assertSame( '400', $response['code'] );
		// The sign-in flow shows an error only when success is false.
		$this->assertFalse( $response['data']['success'] );
		// Read the raw option: get_authenticated_services() hides an entry without a service name.
		$data = get_option( 'rop_data', array() );
		$this->assertEmpty( isset( $data['services'] ) ? $data['services'] : array() );
	}

	/**
	 * A sign-in without a chosen Page says what is missing, in the response and in the log.
	 */
	public function test_asks_for_a_page_when_none_was_chosen(): void {
		$request = new WP_REST_Request( 'POST', '/example' );
		$request->set_param( 'req', 'add_account_fb' );
		$request->set_body( wp_json_encode( array( 'id' => base64_encode( serialize( '1' ) ), 'pages' => array() ) ) );

		$response = ( new Rop_Rest_Api() )->api( $request );

		$expected = 'In order to connect with Facebook it\'s required to select at least one Page in the authentification process.';
		$this->assertSame( array( 'success' => false, 'error' => $expected ), $response['data'] );
		$this->assertSame( $expected, ( new Rop_Logger() )->get_logs()[0]['message'] );
	}

	/**
	 * Payloads that each add-account service rejects.
	 *
	 * An array id is now rejected by the page-entry check instead of throwing,
	 * so every handler must stop on the rejection.
	 *
	 * @return array<string, array{string, array<string, mixed>}>
	 */
	public function rejected_payloads(): array {
		return array(
			'twitter'  => array( 'add_account_tw', array( 'id' => array( array() ) ) ),
			'tumblr'   => array( 'add_account_tumblr', array( 'id' => array( array() ), 'pages' => 'x' ) ),
			'gmb'      => array( 'add_account_gmb', array( 'id' => array( array() ), 'pages' => 'x' ) ),
			'vk'       => array( 'add_account_vk', array( 'id' => array( array() ), 'pages' => 'x' ) ),
			'mastodon' => array( 'add_account_mastodon', array( 'id' => array( array() ) ) ),
			'bluesky'  => array( 'add_account_bluesky', array( 'identifier' => '' ) ),
		);
	}

	/**
	 * A rejected account is answered with a 400 and nothing is stored.
	 *
	 * @dataProvider rejected_payloads
	 *
	 * @param string               $route The REST API method that adds the account.
	 * @param array<string, mixed> $body  The request body.
	 */
	public function test_stores_nothing_when_a_service_rejects_the_account( string $route, array $body ): void {
		$request = new WP_REST_Request( 'POST', '/example' );
		$request->set_param( 'req', $route );
		$request->set_body( wp_json_encode( $body ) );

		$response = ( new Rop_Rest_Api() )->api( $request );

		$this->assertSame( '400', $response['code'] );
		// The sign-in flow shows an error only when success is false.
		$this->assertFalse( $response['data']['success'] );
		$data = get_option( 'rop_data', array() );
		$this->assertEmpty( isset( $data['services'] ) ? $data['services'] : array() );
	}
}
