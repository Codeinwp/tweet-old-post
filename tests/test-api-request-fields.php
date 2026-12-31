<?php
/**
 * Test plugin API requests with missing or invalid fields.
 *
 * @package     ROP
 * @subpackage  Tests
 */

/**
 * Class Test_RopApiRequestFields
 */
class Test_RopApiRequestFields extends WP_UnitTestCase {

	/**
	 * Block outbound requests.
	 */
	public function set_up(): void {
		parent::set_up();
		add_filter( 'pre_http_request', '__return_empty_array' );
	}

	/**
	 * Remove the filter added in set_up().
	 */
	public function tear_down(): void {
		remove_filter( 'pre_http_request', '__return_empty_array' );
		parent::tear_down();
	}

	/**
	 * Send a request to the plugin API.
	 *
	 * @param mixed                $method The API method.
	 * @param array<string, mixed> $body   The request body.
	 * @return mixed
	 */
	private function send( $method, array $body ) {
		$request = new WP_REST_Request( 'POST', '/tweet-old-post/v8/api' );
		$request->set_param( 'req', $method );
		$request->set_body( wp_json_encode( $body ) );

		return ( new Rop_Rest_Api() )->api( $request );
	}

	/**
	 * An invalid request gets an error that names the field, and changes no data.
	 *
	 * @dataProvider provide_invalid_requests
	 *
	 * @param string               $method The API method.
	 * @param array<string, mixed> $body   The request body.
	 * @param string               $field  The field the error names.
	 */
	public function test_invalid_request_names_the_field( string $method, array $body, string $field ): void {
		$before = get_option( 'rop_data' );

		$response = $this->send( $method, $body );

		$this->assertSame( '400', $response['code'] );
		$this->assertStringContainsString( '"' . $field . '"', $response['message'] );
		$this->assertSame( $before, get_option( 'rop_data' ) );
	}

	/**
	 * @return array<string, array{string, array<string, mixed>, string}>
	 */
	public function provide_invalid_requests(): array {
		$id    = 'twitter_1_2';
		$list  = array( 'x' );
		$cases = array();
		// A valid request per method; each case leaves out one field, or sends a list in its place.
		$valid = array(
			'authenticate_service'    => array( 'service' => 'facebook' ),
			'exclude_post'            => array( 'post_id' => 1, 'exclude' => false ),
			'get_service_sign_in_url' => array( 'service' => 'facebook' ),
			'remove_account'          => array( 'account_id' => $id ),
			'remove_service'          => array( 'id' => '1', 'service' => 'twitter' ),
			'reset_schedule'          => array( 'account_id' => $id ),
			'set_license'             => array( 'action' => 'activate' ),
			'toggle_account'          => array( 'account_id' => $id, 'state' => 'active' ),
			'update_settings_toggle'  => array( 'beta_user' => false, 'remote_check' => false, 'custom_messages' => false ),
		);
		foreach ( $valid as $method => $body ) {
			foreach ( array_keys( $body ) as $field ) {
				$cases[ "$method without $field" ] = array( $method, array_diff_key( $body, array( $field => 1 ) ), $field );
				// More than one post can be excluded at once.
				if ( 'post_id' !== $field ) {
					$cases[ "$method with a list $field" ] = array( $method, array_merge( $body, array( $field => $list ) ), $field );
				}
			}
		}

		return $cases + array(
			'remove_account with a malformed ID'       => array( 'remove_account', array( 'account_id' => 'invalid' ), 'account_id' ),
			'exclude_post_batch without post types'    => array( 'exclude_post_batch', array( 'search' => '' ), 'post_types' ),
			'exclude_post_batch with a list search'    => array( 'exclude_post_batch', array( 'post_types' => array(), 'search' => $list ), 'search' ),
			'save_post_format without data'            => array( 'save_post_format', array( 'account_id' => $id, 'service' => 'twitter' ), 'data' ),
			'save_post_format without service'         => array( 'save_post_format', array( 'account_id' => $id, 'data' => array() ), 'service' ),
			'update_active_accounts without accounts'  => array( 'update_active_accounts', array( 'service' => 'twitter', 'service_id' => '1' ), 'to_be_activated' ),
			'get_shortner_credentials with a list'     => array( 'get_shortner_credentials', array( 'short_url_service' => $list ), 'short_url_service' ),
			'add_account_tw with a list credential'    => array( 'add_account_tw', array( 'id' => '1', 'pages' => array( 'credentials' => array( 'consumer_key' => $list ) ) ), 'credentials' ),
			'add_account_mastodon with a list domain'  => array( 'add_account_mastodon', array( 'id' => '1', 'pages' => array( 'credentials' => array( 'domain' => $list ) ) ), 'credentials' ),
			'add_account_telegram with a list token'   => array( 'add_account_telegram', array( 'chat_id' => '1', 'access_token' => $list ), 'access_token' ),
			'add_account_bluesky with a list password' => array( 'add_account_bluesky', array( 'identifier' => 'x', 'password' => $list ), 'password' ),
			'sign-in with a list credential'           => array( 'get_service_sign_in_url', array( 'service' => 'twitter', 'credentials' => array( 'consumer_key' => $list, 'consumer_secret' => 'x' ) ), 'credentials' ),
		);
	}

	/**
	 * A sign-in without a needed credential names it, gives no URL, and stores nothing for the sign-in.
	 *
	 * @dataProvider provide_incomplete_credentials
	 *
	 * @param string                $service     The network.
	 * @param array<string, string> $credentials The credentials.
	 * @param string                $missing     The credential the error names.
	 */
	public function test_sign_in_names_the_missing_credential( string $service, array $credentials, string $missing ): void {
		$session  = $_SESSION ?? array();
		$response = $this->send( 'get_service_sign_in_url', array( 'service' => $service, 'credentials' => $credentials ) );

		$this->assertSame( '400', $response['code'] );
		$this->assertStringContainsString( '"' . $missing . '"', $response['message'] );
		$this->assertSame( array( 'url' => '' ), $response['data'] );
		$this->assertSame( $session, $_SESSION ?? array() );
	}

	/**
	 * @return array<string, array{string, array<string, string>, string}>
	 */
	public function provide_incomplete_credentials(): array {
		return array(
			'facebook'   => array( 'facebook', array( 'app_id' => '1' ), 'secret' ),
			'linkedin'   => array( 'linkedin', array( 'secret' => 'x' ), 'client_id' ),
			'mastodon'   => array( 'mastodon', array( 'foo' => 'bar' ), 'md_domain' ),
			'pinterest'  => array( 'pinterest', array( 'foo' => 'bar' ), 'app_id' ),
			'tumblr'     => array( 'tumblr', array( 'consumer_key' => '' ), 'consumer_key' ),
			'x oauth1'   => array( 'twitter', array( 'consumer_key' => 'x' ), 'consumer_secret' ),
			'x oauth2'   => array( 'twitter', array( 'client_id' => 'x' ), 'client_secret' ),
		);
	}

	/**
	 * A method name that is a list is answered like an unknown method.
	 */
	public function test_method_that_is_a_list_is_not_run(): void {
		$this->assertInstanceOf( Rop_Api_Response::class, $this->send( array( 'add_account_fb' ), array() ) );
	}

	/**
	 * A complete X sign-in request still gets its URL.
	 */
	public function test_complete_sign_in_request_gets_a_url(): void {
		$response = $this->send( 'get_service_sign_in_url', array( 'service' => 'twitter', 'credentials' => array( 'client_id' => 'x', 'client_secret' => 'y' ) ) );

		$this->assertStringStartsWith( 'https://x.com/i/oauth2/authorize?', $response['url'] );
	}

	/**
	 * Posts load when the optional filters are not sent.
	 */
	public function test_posts_load_without_optional_fields(): void {
		$post_id = self::factory()->post->create();

		$response = $this->send( 'get_posts', array( 'post_types' => array( array( 'value' => 'post' ) ) ) );

		$this->assertContains( $post_id, wp_list_pluck( $response['data']['posts'], 'value' ) );
		$this->assertSame( 1, $response['data']['page'] );
	}

	/**
	 * Settings saved without the tracking field keep the tracking choice.
	 */
	public function test_settings_saved_without_tracking_keep_the_choice(): void {
		update_option( 'tweet_old_post_logger_flag', 'yes' );

		$this->assertSame( '200', $this->send( 'save_general_settings', array( 'exclude_taxonomies' => true ) )['code'] );
		$this->assertSame( 'yes', get_option( 'tweet_old_post_logger_flag' ) );

		$this->send( 'save_general_settings', array( 'tracking' => false ) );
		$this->assertSame( 'no', get_option( 'tweet_old_post_logger_flag' ) );
	}

	/**
	 * Removing a service that is not stored changes nothing.
	 */
	public function test_removing_an_unknown_service_changes_nothing(): void {
		$services = ( new Rop_Services_Model() )->get_authenticated_services();

		$this->assertSame( $services, $this->send( 'remove_service', array( 'id' => 'unknown', 'service' => 'twitter' ) ) );
	}
}
