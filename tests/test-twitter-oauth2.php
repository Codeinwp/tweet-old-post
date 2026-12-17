<?php
/** X authorization and sharing.
 *
 * @package ROP
 */
class Test_Rop_Twitter_Oauth2 extends WP_UnitTestCase {
	public function test_sign_in_requests_pkce_and_offline_access() {
		$x = new Rop_Twitter_Service();
		$url = $x->sign_in_url( array( 'credentials' => array( 'client_id' => 'client', 'client_secret' => 'secret' ) ) );
		parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame( 'S256', $query['code_challenge_method'] );
		$this->assertNotEmpty( $query['state'] );
		$this->assertSame( 43, strlen( $query['code_challenge'] ) );
		$this->assertSame( 'tweet.read tweet.write users.read media.write offline.access', $query['scope'] );
	}

	public function test_callback_exchanges_code_once_and_loads_profile() {
		$x = new Rop_Twitter_Service();
		$url = $x->sign_in_url( array( 'credentials' => array( 'client_id' => 'client', 'client_secret' => 'secret' ) ) );
		parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$_GET['code'] = 'example';
		$_GET['state'] = 'wrong';
		$mock = function ( $result, $args, $url ) use ( $query ) {
			if ( 'https://api.x.com/2/oauth2/token' === $url ) {
				$this->assertSame( 'Basic Y2xpZW50OnNlY3JldA==', $args['headers']['Authorization'] );
				$this->assertSame( 'example', $args['body']['code'] );
				$this->assertSame( $query['code_challenge'], rtrim( strtr( base64_encode( hash( 'sha256', $args['body']['code_verifier'], true ) ), '+/', '-_' ), '=' ) );
				$body = '{"access_token":"access","refresh_token":"refresh","expires_in":7200}';
			} else {
				$this->assertSame( 'https://api.x.com/2/users/me?user.fields=profile_image_url', $url );
				$this->assertSame( 'Bearer access', $args['headers']['Authorization'] );
				$body = '{"data":{"id":"42","name":"Example","username":"example"}}';
			}
			return array( 'response' => array( 'code' => 200 ), 'body' => $body );
		};
		add_filter( 'pre_http_request', $mock, 10, 3 );
		try {
			$this->assertFalse( $x->maybe_authenticate() );
			$_GET['state'] = $query['state'];
			$this->assertTrue( $x->maybe_authenticate() );
			$this->assertFalse( $x->maybe_authenticate() );
			$service = $x->get_service();
			$this->assertSame( 'refresh', $service['credentials']['refresh_token'] );
			$this->assertSame( '@example', $service['available_accounts']['twitter_42_42']['user'] );
		} finally {
			remove_filter( 'pre_http_request', $mock );
			unset( $_GET['code'], $_GET['state'] );
		}
	}

	public static function refresh_cases() {
		return array( 'expired' => array( -1 ), 'unauthorized' => array( 7200 ) );
	}

	/** @dataProvider refresh_cases */
	public function test_shares_with_rotated_credentials( $lifetime ) {
		$x = new Rop_Twitter_Service();
		$model = new Rop_Services_Model();
		$credentials = array(
			'auth_type' => 'oauth2', 'client_id' => 'client', 'client_secret' => 'secret',
			'x_user_id' => '42', 'access_token' => 'old', 'refresh_token' => 'first', 'expires_at' => time() + $lifetime,
		);
		$model->add_authenticated_service( array(
			'twitter_42' => array(
				'id' => '42', 'service' => 'twitter', 'credentials' => $credentials,
				'available_accounts' => array( array( 'id' => '42', 'service' => 'twitter', 'active' => true, 'user' => '@example', 'account' => 'Example', 'img' => '' ) ),
			),
		) );
		add_filter( 'rop_dont_work_on_staging', '__return_false' );
		$x->set_credentials( $credentials );
		$mock = function ( $result, $args, $url ) use ( $lifetime ) {
			$body = '{"status":true}';
			if ( 'https://api.x.com/2/oauth2/token' === $url ) {
				$this->assertSame( 'first', $args['body']['refresh_token'] );
				$body = '{"access_token":"new","refresh_token":"second","expires_in":7200}';
			} elseif ( 'https://api.x.com/2/tweets' === $url ) {
				if ( $lifetime > 0 && 'Bearer old' === $args['headers']['Authorization'] ) {
					return array( 'response' => array( 'code' => 401 ), 'body' => '{}' );
				}
				$this->assertSame( 'Bearer new', $args['headers']['Authorization'] );
				$this->assertSame( 'Hello', json_decode( $args['body'] )->text );
				$this->assertSame( 'second', ( new Rop_Services_Model() )->get_authenticated_services()['twitter_42']['credentials']['refresh_token'] );
				$body = '{"data":{"id":"99"}}';
			}
			return array( 'response' => array( 'code' => 200 ), 'body' => $body );
		};
		add_filter( 'pre_http_request', $mock, 10, 3 );
		try {
			$this->assertTrue( $x->share( array(
				'post_id' => self::factory()->post->create(), 'account_id' => 'twitter_42_42', 'post_url' => '',
				'post_with_image' => false, 'content' => 'Hello', 'hashtags' => '', 'title' => 'Example', 'service' => 'twitter',
			), array( 'user' => '@example' ) ) );
		} finally {
			remove_filter( 'rop_dont_work_on_staging', '__return_false' );
			remove_filter( 'pre_http_request', $mock );
		}
	}

	public function test_legacy_account_uses_twitteroauth() {
		$x = $this->getMockBuilder( Rop_Twitter_Service::class )->onlyMethods( array( 'get_api' ) )->getMock();
		$api = $this->createMock( Rop_Vendor\TwitterOAuth\TwitterOAuth::class );
		$api->expects( $this->once() )->method( 'get' )->with( 'account/verify_credentials' )->willReturn( (object) array(
			'id' => '42', 'name' => 'Example', 'screen_name' => 'example', 'default_profile_image' => true,
		) );
		$x->method( 'get_api' )->willReturn( $api );
		$this->assertTrue( $x->authenticate( array(
			'oauth_token' => 'token', 'oauth_token_secret' => 'token-secret', 'consumer_key' => 'key', 'consumer_secret' => 'secret',
		) ) );
	}
}
