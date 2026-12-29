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
		$cases['add_account_tw oauth2 without token'] = array( 'add_account_tw', array( 'id' => '1', 'pages' => array( 'credentials' => array( 'auth_type' => 'oauth2' ) ) ) );
		$cases['add_account_tw oauth2 array token']   = array( 'add_account_tw', array( 'id' => '1', 'pages' => array( 'credentials' => array( 'auth_type' => 'oauth2', 'access_token' => array( 'x' ) ) ) ) );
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
	 *           [null]
	 *           [""]
	 *           [[]]
	 *           [false]
	 *
	 * @param mixed $id The webhook id.
	 */
	public function test_rejects_a_webhook_with_an_unusable_id( $id ): void {
		$response = $this->send( 'add_account_webhook', array( 'id' => $id, 'url' => 'https://example.com/hook' ) );

		$this->assertSame( '422', $response['code'] );
		$this->assert_no_stored_service();
	}

	/**
	 * A webhook with a url that is not a string is rejected and nothing is stored.
	 */
	public function test_rejects_a_webhook_with_an_array_url(): void {
		$response = $this->send( 'add_account_webhook', array( 'id' => 'hook', 'url' => array( 'x' ) ) );

		$this->assertSame( '422', $response['code'] );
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
			'webhook with id 0'  => array( 'add_account_webhook', array( 'id' => 0, 'url' => 'https://example.com/hook' ), 'webhook_0_bd3e42731ab5f9a285c8aa64442b8f9a' ),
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

	/**
	 * An X account that signs in with OAuth 2.0 has no OAuth 1.0a tokens, and is stored.
	 */
	public function test_stores_an_x_account_with_oauth2_credentials(): void {
		add_filter(
			'pre_http_request',
			static function () {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => '{"data":{"id":"34","name":"Test","username":"test"}}',
				);
			}
		);

		$response = $this->send(
			'add_account_tw',
			array(
				'id'    => '34',
				'pages' => array( 'credentials' => array( 'auth_type' => 'oauth2', 'access_token' => 'token' ) ),
			)
		);

		$this->assertSame( '200', $response['code'] );
		$this->assertSame( array( 'twitter_34_34' ), array_keys( ( new Rop_Services_Model() )->get_active_accounts() ) );
	}

	/**
	 * Add a Mastodon account whose server answers with the given account id.
	 *
	 * @param mixed $id The account id in the server response.
	 * @return mixed The API response.
	 */
	private function add_mastodon_account( $id ) {
		add_filter(
			'pre_http_request',
			static function () use ( $id ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode( array( 'id' => $id, 'display_name' => 'Test', 'username' => 'test', 'url' => 'https://mastodon.example/@test' ) ),
				);
			}
		);

		$credentials = array( 'oauth_token' => 'token', 'domain' => 'https://mastodon.example', 'consumer_key' => 'key', 'consumer_secret' => 'secret' );
		return $this->send( 'add_account_mastodon', array( 'id' => '1', 'pages' => array( 'credentials' => $credentials ) ) );
	}

	/**
	 * A Mastodon account is rejected when the server answers with an id that is not usable.
	 *
	 * @testWith [""]
	 *           [["x"]]
	 *           [true]
	 *
	 * @param mixed $id The account id in the server response.
	 */
	public function test_rejects_a_mastodon_account_with_an_unusable_server_id( $id ): void {
		$response = $this->add_mastodon_account( $id );

		$this->assertSame( '400', $response['code'] );
		$this->assert_no_stored_service();
	}

	/**
	 * A Mastodon account is stored when the server answers with a usable id.
	 */
	public function test_stores_a_mastodon_account(): void {
		$response = $this->add_mastodon_account( '34' );

		$this->assertSame( '200', $response['code'] );
		$this->assertSame( array( 'mastodon_34_34' ), array_keys( ( new Rop_Services_Model() )->get_active_accounts() ) );
	}

	/**
	 * A service that an older version stored with an empty id can still be removed.
	 */
	public function test_removes_a_stored_service_with_an_empty_id(): void {
		$this->send( 'add_account_tw', self::x_body( '1', '1' ) );
		$account = array( 'id' => '5', 'user' => 'Page', 'account' => 'Page', 'service' => 'facebook', 'img' => '', 'created' => '', 'active' => true, 'access_token' => 'token' );
		( new Rop_Services_Model() )->add_authenticated_service(
			array( 'facebook_' => array( 'id' => '', 'service' => 'facebook', 'credentials' => array(), 'available_accounts' => array( 'facebook__5' => $account ) ) )
		);
		$this->assertArrayHasKey( 'facebook_', ( new Rop_Services_Model() )->get_authenticated_services() );

		$this->send( 'remove_service', array( 'service' => 'facebook', 'id' => '' ) );

		$this->assertSame( array( 'twitter_1' ), array_keys( ( new Rop_Services_Model() )->get_authenticated_services() ) );
		$this->assertSame( array( 'twitter_1_1' ), array_keys( ( new Rop_Services_Model() )->get_active_accounts() ) );
	}

	/**
	 * Account requests with an id that can not name a saved account.
	 *
	 * @return array<string, array{string, array<string, mixed>}>
	 */
	public function unusable_request_ids(): array {
		$bulk    = array( 'service' => 'twitter', 'service_id' => '1', 'to_be_activated' => array( array( 'id' => '1' ), array( 'id' => '2' ) ) );
		$format  = array( 'post_content' => 'post_title', 'maximum_length' => 100, 'hashtags' => 'no-hashtags', 'short_url_service' => 'wp_short_url' );
		$webhook = array( 'id' => 'hook', 'url' => 'https://example.com/hook', 'service_id' => 'webhook_hook', 'full_id' => 'webhook_hook_bd3e42731ab5f9a285c8aa64442b8f9a', 'active' => true, 'display_name' => 'Edited' );
		$cases   = array(
			'remove_account array'                 => array( 'remove_account', array( 'account_id' => array( 'x' ) ) ),
			'remove_account true'                  => array( 'remove_account', array( 'account_id' => true ) ),
			'toggle_account integer'               => array( 'toggle_account', array( 'account_id' => 5, 'state' => 'active' ) ),
			'toggle_account on array'              => array( 'toggle_account', array( 'account_id' => array( 'x' ), 'state' => 'active' ) ),
			'toggle_account off array'             => array( 'toggle_account', array( 'account_id' => array( 'x' ), 'state' => 'inactive' ) ),
			'update_active_accounts service array' => array( 'update_active_accounts', array_merge( $bulk, array( 'service' => array( 'x' ) ) ) ),
			'update_active_accounts service_id array' => array( 'update_active_accounts', array_merge( $bulk, array( 'service_id' => array( 'x' ) ) ) ),
			'update_active_accounts second id array' => array( 'update_active_accounts', array_merge( $bulk, array( 'to_be_activated' => array( array( 'id' => '2' ), array( 'id' => array( 'y' ) ) ) ) ) ),
			'update_active_accounts account not an array' => array( 'update_active_accounts', array_merge( $bulk, array( 'to_be_activated' => array( 'y' ) ) ) ),
			'edit_account_webhook full_id array'   => array( 'edit_account_webhook', array_merge( $webhook, array( 'full_id' => array( 'x' ) ) ) ),
			'save_schedule array'                  => array( 'save_schedule', array( 'account_id' => array( 'x' ), 'data' => array() ) ),
			'reset_schedule array'                 => array( 'reset_schedule', array( 'account_id' => array( 'x' ) ) ),
			'save_post_format array'               => array( 'save_post_format', array( 'service' => 'twitter', 'account_id' => array( 'x' ), 'data' => $format ) ),
			'save_post_format empty string'        => array( 'save_post_format', array( 'service' => 'twitter', 'account_id' => '', 'data' => $format ) ),
			'reset_post_format array'              => array( 'reset_post_format', array( 'account_id' => array( 'x' ) ) ),
			'remove_service id array'              => array( 'remove_service', array( 'service' => 'twitter', 'id' => array( 'x' ) ) ),
			'remove_service service array'         => array( 'remove_service', array( 'service' => array( 'x' ), 'id' => '1' ) ),
			'edit_account_webhook service_id array' => array( 'edit_account_webhook', array_merge( $webhook, array( 'service_id' => array( 'x' ) ) ) ),
		);
		foreach ( array( 'empty array' => array(), 'false' => false, 'null' => null, 'empty string' => '', 'zero' => 0 ) as $label => $id ) {
			$cases[ "edit_account_webhook full_id $label" ]    = array( 'edit_account_webhook', array_merge( $webhook, array( 'full_id' => $id ) ) );
			$cases[ "edit_account_webhook id $label" ]         = array( 'edit_account_webhook', array_merge( $webhook, array( 'id' => $id ) ) );
			$cases[ "edit_account_webhook service_id $label" ] = array( 'edit_account_webhook', array_merge( $webhook, array( 'service_id' => $id ) ) );
		}

		$cases['edit_account_webhook another id']      = array( 'edit_account_webhook', array_merge( $webhook, array( 'id' => 'other' ) ) );
		$cases['edit_account_webhook another full_id'] = array( 'edit_account_webhook', array_merge( $webhook, array( 'full_id' => 'webhook_other_1' ) ) );
		unset( $webhook['id'] );
		$cases['edit_account_webhook without id'] = array( 'edit_account_webhook', $webhook );

		return $cases;
	}

	/**
	 * A request with an unusable id gets a 400 response, and the saved accounts do not change.
	 *
	 * @dataProvider unusable_request_ids
	 *
	 * @param string               $route The REST API method.
	 * @param array<string, mixed> $body  The request body.
	 */
	public function test_rejects_an_unusable_request_id( string $route, array $body ): void {
		$this->send( 'add_account_tw', self::x_body( '1', '1' ) );
		$this->send( 'add_account_webhook', array( 'id' => 'hook', 'url' => 'https://example.com/hook' ) );
		$before = get_option( 'rop_data' );
		$this->assertSame( array( 'twitter_1_1', 'webhook_hook_bd3e42731ab5f9a285c8aa64442b8f9a' ), array_keys( $before['active_accounts'] ) );

		$response = $this->send( $route, $body );

		$this->assertSame( '400', $response['code'] );
		$this->assertSame( $before, get_option( 'rop_data' ) );
	}

	/**
	 * Each account request still works with a usable id.
	 */
	public function test_accepts_usable_request_ids(): void {
		$this->send( 'add_account_tw', self::x_body( '1', '1' ) );
		$active = static function () {
			return array_keys( ( new Rop_Services_Model() )->get_active_accounts() );
		};

		$this->send( 'toggle_account', array( 'account_id' => 'twitter_1_1', 'state' => 'inactive' ) );
		$this->assertSame( array(), $active() );

		$this->send( 'toggle_account', array( 'account_id' => 'twitter_1_1', 'state' => 'active' ) );
		$this->assertSame( array( 'twitter_1_1' ), $active() );

		$this->send( 'toggle_account', array( 'account_id' => 'twitter_1_1', 'state' => 'inactive' ) );
		$this->send( 'update_active_accounts', array( 'service' => 'twitter', 'service_id' => 1, 'to_be_activated' => array( array( 'id' => 1 ) ) ) );
		$this->assertSame( array( 'twitter_1_1' ), $active() );

		$format = array( 'post_content' => 'post_title', 'maximum_length' => 100, 'hashtags' => 'no-hashtags', 'short_url_service' => 'wp_short_url' );
		$saved  = $this->send( 'save_post_format', array( 'service' => 'twitter', 'account_id' => 'twitter_1_1', 'data' => $format ) );
		$this->assertSame( 100, $saved['data']['twitter_1_1']['maximum_length'] );
		$reset = $this->send( 'reset_post_format', array( 'account_id' => 'twitter_1_1' ) );
		$this->assertSame( '201', $reset['code'] );
		$this->assertNotSame( 100, $reset['data']['twitter_1_1']['maximum_length'] );
		$this->assertSame( '201', $this->send( 'reset_schedule', array( 'account_id' => 'twitter_1_1' ) )['code'] );

		$response = $this->send( 'remove_account', array( 'account_id' => 'twitter_1_1' ) );
		$this->assertSame( '200', $response['code'] );
		$services = ( new Rop_Services_Model() )->get_authenticated_services();
		$this->assertArrayNotHasKey( 'twitter_1_1', $services['twitter_1']['available_accounts'] ?? array() );

		$this->send( 'add_account_tw', self::x_body( '1', '1' ) );
		$this->assertSame( array(), $this->send( 'remove_service', array( 'service' => 'twitter', 'id' => 1 ) ) );
	}
}
