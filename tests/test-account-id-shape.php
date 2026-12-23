<?php
/**
 * ROP Test the ids in the account requests for PHPUnit.
 *
 * @package    ROP
 * @subpackage Tests
 */

/**
 * Test that an account request with an unusable id gets an error response and changes nothing.
 */
class Test_RopAccountIdShape extends WP_UnitTestCase {

	/**
	 * Send a request to the plugin API.
	 *
	 * @param string               $route The REST API method.
	 * @param array<string, mixed> $body  The request body.
	 * @return mixed The API response.
	 */
	private function send( string $route, array $body ) {
		$request = new WP_REST_Request( 'POST', '/example' );
		$request->set_param( 'req', $route );
		$request->set_body( wp_json_encode( $body ) );
		return ( new Rop_Rest_Api() )->api( $request );
	}

	/**
	 * The body of a VK, Google My Business or Tumblr request.
	 *
	 * @param mixed $id      The account id.
	 * @param mixed $page_id The page id.
	 * @return array<string, string>
	 */
	private static function encoded_body( $id, $page_id ): array {
		$page = array(
			'id'            => $page_id,
			'img'           => '',
			'account'       => 'Page',
			'user'          => 'Page',
			'is_company'    => false,
			'access_token'  => 'token',
			'created'       => 1,
			'expires_in'    => 1,
			'refresh_token' => 'refresh',
			'credentials'   => array(
				'oauth_token'        => 'token',
				'oauth_token_secret' => 'secret',
				'consumer_key'       => 'key',
				'consumer_secret'    => 'secret',
			),
		);
		return array(
			'id'    => base64_encode( serialize( $id ) ),
			'pages' => base64_encode( serialize( array( $page ) ) ),
		);
	}

	/**
	 * The body of an X request that comes from the auth app.
	 *
	 * @param mixed $id      The account id.
	 * @param mixed $page_id The id of the X user.
	 * @return array<string, mixed>
	 */
	private static function x_body( $id, $page_id ): array {
		return array(
			'id'    => $id,
			'pages' => array(
				'id'                    => $page_id,
				'name'                  => 'Test',
				'screen_name'           => 'test',
				'default_profile_image' => true,
				'credentials'           => array( 'rop_auth_token' => 'token' ),
			),
		);
	}

	/**
	 * Requests that add an account and can not give a usable one.
	 *
	 * @return array<string, array{string, array<string, mixed>}>
	 */
	public function unusable_accounts(): array {
		$cases = array();
		foreach ( array( 'null' => null, 'empty string' => '', 'array' => array( 'x' ), 'true' => true ) as $label => $id ) {
			foreach ( array( 'add_account_vk', 'add_account_gmb', 'add_account_tumblr' ) as $route ) {
				$cases[ "$route account id $label" ] = array( $route, self::encoded_body( $id, '1' ) );
				$cases[ "$route page id $label" ]    = array( $route, self::encoded_body( '1', $id ) );
			}
			$cases[ "add_account_tw account id $label" ] = array( 'add_account_tw', self::x_body( $id, '1' ) );
			$cases[ "add_account_tw page id $label" ]    = array( 'add_account_tw', self::x_body( '1', $id ) );
		}
		$cases['add_account_tw without pages']       = array( 'add_account_tw', array( 'id' => '1' ) );
		$cases['add_account_mastodon without pages'] = array( 'add_account_mastodon', array( 'id' => '1' ) );
		$cases['add_account_bluesky without login']  = array( 'add_account_bluesky', array( 'id' => '1' ) );

		return $cases;
	}

	/**
	 * An account with an unusable id is rejected and nothing is stored.
	 *
	 * @dataProvider unusable_accounts
	 *
	 * @param string               $route The REST API method that adds the account.
	 * @param array<string, mixed> $body  The request body.
	 */
	public function test_rejects_an_unusable_account( string $route, array $body ): void {
		$response = $this->send( $route, $body );

		$this->assertSame( '400', $response['code'] );
		$this->assert_no_stored_service();
	}

	/**
	 * A webhook with an id that is not usable is rejected and nothing is stored.
	 *
	 * @testWith [["x"]]
	 *           [true]
	 *
	 * @param mixed $id The webhook id.
	 */
	public function test_rejects_a_webhook_with_an_unusable_id( $id ): void {
		$response = $this->send( 'add_account_webhook', array( 'id' => $id, 'url' => 'https://example.com/hook' ) );

		$this->assertNotSame( '200', $response['code'] );
		$this->assert_no_stored_service();
	}

	/**
	 * Assert on the raw option: get_authenticated_services() hides an entry without a service name.
	 */
	private function assert_no_stored_service(): void {
		$data = get_option( 'rop_data', array() );
		$this->assertEmpty( isset( $data['services'] ) ? $data['services'] : array() );
	}

	/**
	 * Requests that add a usable account.
	 *
	 * @return array<string, array{string, array<string, mixed>, string}>
	 */
	public function usable_accounts(): array {
		return array(
			'vk integer ids'     => array( 'add_account_vk', self::encoded_body( 12, 34 ), 'vk_12_34' ),
			'gmb string ids'     => array( 'add_account_gmb', self::encoded_body( '12', '34' ), 'gmb_12_34' ),
			'tumblr integer ids' => array( 'add_account_tumblr', self::encoded_body( 12, 34 ), 'tumblr_12_34' ),
			'x integer ids'      => array( 'add_account_tw', self::x_body( 12, 34 ), 'twitter_12_34' ),
			'x string ids'       => array( 'add_account_tw', self::x_body( '12', '34' ), 'twitter_12_34' ),
			'webhook with an id' => array( 'add_account_webhook', array( 'id' => 'hook', 'url' => 'https://example.com/hook' ), 'webhook_hook_bd3e42731ab5f9a285c8aa64442b8f9a' ),
		);
	}

	/**
	 * An account with usable ids is stored as active.
	 *
	 * @dataProvider usable_accounts
	 *
	 * @param string               $route      The REST API method that adds the account.
	 * @param array<string, mixed> $body       The request body.
	 * @param string               $account_id The full id of the active account.
	 */
	public function test_stores_a_usable_account( string $route, array $body, string $account_id ): void {
		$response = $this->send( $route, $body );

		$this->assertSame( '200', $response['code'] );
		$this->assertSame( array( $account_id ), array_keys( ( new Rop_Services_Model() )->get_active_accounts() ) );
	}
}
