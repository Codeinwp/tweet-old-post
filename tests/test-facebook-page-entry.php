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
	 * Payloads that each add-account service rejects.
	 *
	 * An array id is now rejected by the page-entry check instead of throwing,
	 * so every handler must stop on the rejection.
	 *
	 * @return array<string, array{0: string, 1: array<string, mixed>, 2?: string}>
	 */
	public function rejected_payloads(): array {
		return array(
			'twitter'  => array( 'add_account_tw', array( 'id' => array( array() ) ) ),
			'tumblr'   => array( 'add_account_tumblr', array( 'id' => array( array() ), 'pages' => 'x' ) ),
			'gmb'      => array( 'add_account_gmb', array( 'id' => array( array() ), 'pages' => 'x' ) ),
			'vk'       => array( 'add_account_vk', array( 'id' => array( array() ), 'pages' => 'x' ) ),
			'mastodon' => array( 'add_account_mastodon', array( 'id' => array( array() ) ) ),
			'bluesky'  => array( 'add_account_bluesky', array( 'identifier' => '' ) ),
			// The response class answers 403 for a code it does not know, such as the 422 of these two.
			'webhook'  => array( 'add_account_webhook', array( 'url' => '' ), '403' ),
			'telegram' => array( 'add_account_telegram', array( 'access_token' => '' ), '403' ),
		);
	}

	/**
	 * A rejected account is answered with an error and nothing is stored.
	 *
	 * @dataProvider rejected_payloads
	 *
	 * @param string               $route The REST API method that adds the account.
	 * @param array<string, mixed> $body  The request body.
	 * @param string               $code  The code of the answer.
	 */
	public function test_stores_nothing_when_a_service_rejects_the_account( string $route, array $body, string $code = '400' ): void {
		$request = new WP_REST_Request( 'POST', '/example' );
		$request->set_param( 'req', $route );
		$request->set_body( wp_json_encode( $body ) );

		$response = ( new Rop_Rest_Api() )->api( $request );

		$this->assertSame( $code, $response['code'] );
		// The sign-in flow shows an error only when success is false.
		$this->assertFalse( $response['data']['success'] );
		$data = get_option( 'rop_data', array() );
		$this->assertEmpty( isset( $data['services'] ) ? $data['services'] : array() );
	}
}
