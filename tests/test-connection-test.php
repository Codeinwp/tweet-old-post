<?php
/**
 * Tests for checking an account without posting.
 *
 * @package     ROP
 * @subpackage  Tests
 */

/**
 * Test the connection test of each network and its dashboard API method.
 */
class Test_RopConnectionTest extends WP_UnitTestCase {

	/**
	 * Requests sent during a test.
	 *
	 * @var list<array{url: string, args: array<string, mixed>}>
	 */
	private $requests = array();

	/**
	 * Credentials and account data of each network, and the request its test must send.
	 *
	 * @var array<string, array{credentials: mixed, url: string, method: string, account?: array<string, mixed>}>
	 */
	private static $networks = array(
		'facebook' => array(
			'credentials' => array( 'secret' => 'app-secret' ),
			'account'     => array( 'access_token' => 'page-token' ),
			'url'         => 'https://graph.facebook.com/v26.0/a1?fields=id&access_token=page-token&appsecret_proof=',
			'method'      => 'GET',
		),
		'twitter'  => array(
			'credentials' => array( 'auth_type' => 'oauth2', 'client_id' => 'c', 'client_secret' => 's', 'x_user_id' => '42', 'access_token' => 'token', 'refresh_token' => 'refresh', 'expires_at' => 4102444800 ),
			'url'         => 'https://api.x.com/2/users/me',
			'method'      => 'GET',
		),
		'linkedin' => array(
			'credentials' => 'token',
			'url'         => 'https://api.linkedin.com/v2/me',
			'method'      => 'GET',
		),
		'mastodon' => array(
			'credentials' => array( 'domain' => 'https://mastodon.test', 'oauth_token' => 'token' ),
			'url'         => 'https://mastodon.test/api/v1/accounts/verify_credentials',
			'method'      => 'GET',
		),
		'bluesky'  => array(
			'credentials' => array( 'identifier' => 'me', 'password' => 'app-password' ),
			'url'         => 'https://bsky.social/xrpc/com.atproto.server.createSession',
			'method'      => 'POST',
		),
		'telegram' => array(
			'credentials' => array( 'chat_id' => '@my channel', 'access_token' => '1:token' ),
			'url'         => 'https://api.telegram.org/bot1:token/getChat?chat_id=%40my%20channel',
			'method'      => 'GET',
		),
		'vk'       => array(
			'credentials' => array( 'access_token' => 'token' ),
			'url'         => 'https://api.vk.com/method/users.get',
			'method'      => 'POST',
		),
		'gmb'      => array(
			'credentials' => array( 'access_token' => 'token', 'created' => 4102444800, 'expires_in' => 3600 ),
			'url'         => 'https://mybusiness.googleapis.com/v4/a1/localPosts?pageSize=1',
			'method'      => 'GET',
		),
	);

	/**
	 * Answer every request with the same status and body.
	 *
	 * @param int                  $status The HTTP status; 0 for no answer.
	 * @param array<string, mixed> $body   The body.
	 */
	private function answer( int $status, array $body = array() ): void {
		remove_all_filters( 'pre_http_request' );
		$this->requests = array();
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $status, $body ) {
				$this->requests[] = array( 'url' => $url, 'args' => $args );

				return 0 === $status ? new WP_Error( 'http_request_failed', 'timeout' ) : array( 'response' => array( 'code' => $status ), 'body' => wp_json_encode( $body ), 'headers' => array() );
			},
			10,
			3
		);
	}

	/**
	 * Connect an account of a network.
	 *
	 * @param string $network     The network.
	 * @param mixed  $credentials The credentials; the ones of $networks by default.
	 *
	 * @return string The account ID.
	 */
	private function connect( string $network, $credentials = null ): string {
		$account = array_merge( array( 'id' => 'a1', 'service' => $network, 'active' => false, 'user' => 'Demo', 'account' => '', 'img' => '', 'is_company' => false ), self::$networks[ $network ]['account'] ?? array() );
		( new Rop_Services_Model() )->add_authenticated_service(
			array(
				$network . '_s1' => array(
					'id'                 => 's1',
					'service'            => $network,
					'credentials'        => $credentials ?? self::$networks[ $network ]['credentials'],
					'available_accounts' => array( $account ),
				),
			)
		);

		return $network . '_s1_a1';
	}

	/**
	 * Get a short name of the result: works, or the error code.
	 *
	 * @param string $account_id The account ID.
	 */
	private function result( string $account_id ): string {
		$result = ( new Rop_Services_Model() )->test_account( $account_id );

		return is_wp_error( $result ) ? str_replace( 'rop_connection_', '', $result->get_error_code() ) : 'works';
	}

	/**
	 * Call the dashboard API.
	 *
	 * @param string               $method The API method.
	 * @param array<string, mixed> $data   The request data.
	 */
	private function api( string $method, array $data = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/tweet-old-post/v8/api' );
		$request->set_query_params( array( 'req' => $method ) );
		$request->set_body( wp_json_encode( $data ) );

		return rest_do_request( $request );
	}

	/**
	 * Each network with each kind of answer.
	 *
	 * @return iterable<string, array{string, int, array<string, mixed>, string}>
	 */
	public static function answers(): iterable {
		foreach ( array_keys( self::$networks ) as $network ) {
			yield "$network works" => array( $network, 200, array( 'id' => '1', 'response' => array() ), 'works' );
			yield "$network refuses" => array( $network, 'vk' === $network ? 200 : 401, array( 'error' => array( 'code' => 190, 'error_code' => 5 ) ), 'refused' );
			yield "$network is down" => array( $network, 500, array(), 'unknown' );
			yield "$network limits the rate" => array( $network, 'vk' === $network ? 200 : 429, array( 'error' => array( 'code' => 4, 'error_code' => 6 ) ), 'unknown' );
			yield "$network does not answer" => array( $network, 0, array(), 'unknown' );
		}
		yield 'facebook limits the rate with a 400' => array( 'facebook', 400, array( 'error' => array( 'code' => 32 ) ), 'unknown' );
		yield 'linkedin token without the profile permission' => array( 'linkedin', 403, array(), 'works' );
		yield 'mastodon domain that became another site' => array( 'mastodon', 200, array(), 'refused' );
		yield 'telegram bot removed from the chat' => array( 'telegram', 400, array(), 'refused' );
	}

	/**
	 * The answer of the network decides the result, with the one request that reads the profile.
	 *
	 * @dataProvider answers
	 *
	 * @param string               $network  The network.
	 * @param int                  $status   The HTTP status.
	 * @param array<string, mixed> $body     The body.
	 * @param string               $expected The result.
	 */
	public function test_result_follows_the_answer( $network, $status, $body, $expected ): void {
		$this->answer( $status, $body );

		$this->assertSame( $expected, $this->result( $this->connect( $network ) ) );
		// X gets one token refresh after a 401.
		$this->assertCount( 'twitter' === $network && 401 === $status ? 2 : 1, $this->requests );
		$this->assertStringStartsWith( self::$networks[ $network ]['url'], $this->requests[0]['url'] );
		$this->assertSame( self::$networks[ $network ]['method'], $this->requests[0]['args']['method'] ?? 'GET' );
	}

	/**
	 * An expired X token is renewed first: a refused renewal needs a new sign-in, an outage does not.
	 */
	public function test_x_renewal_decides_when_the_token_expired(): void {
		$expired = array_merge( self::$networks['twitter']['credentials'], array( 'expires_at' => time() - 1 ) );
		$account = $this->connect( 'twitter', $expired );

		$this->answer( 400, array( 'error' => 'invalid_grant' ) );
		$this->assertSame( 'refused', $this->result( $account ) );
		$this->answer( 503 );
		$this->assertSame( 'unknown', $this->result( $account ) );
		$this->assertStringEndsWith( 'oauth2/token', $this->requests[0]['url'] );
	}

	/**
	 * X can refuse a token and then be too busy to renew it. Only a refused renewal needs a new sign-in.
	 *
	 * @testWith [429, "unknown"]
	 *           [400, "refused"]
	 *
	 * @param int    $status   What X answers to the renewal.
	 * @param string $expected The result.
	 */
	public function test_x_renewal_decides_after_a_refused_token( $status, $expected ): void {
		$account = $this->connect( 'twitter' );
		$this->answer( 401 );
		add_filter(
			'pre_http_request',
			static function ( $answer, $args, $url ) use ( $status ) {
				return false === strpos( $url, 'oauth2/token' ) ? $answer : array( 'response' => array( 'code' => $status ), 'body' => '{}', 'headers' => array() );
			},
			20,
			3
		);

		$this->assertSame( $expected, $this->result( $account ) );
	}

	/**
	 * X accounts with OAuth 1.0a keys ask the same question through the old client.
	 */
	public function test_x_oauth1_uses_the_old_client(): void {
		foreach ( array( 200 => true, 401 => 'rop_connection_refused', 429 => 'rop_connection_unknown' ) as $status => $expected ) {
			$api = $this->createMock( Rop_Vendor\TwitterOAuth\TwitterOAuth::class );
			$api->expects( $this->once() )->method( 'setApiVersion' )->with( '2' );
			$api->expects( $this->once() )->method( 'get' )->with( 'users/me' );
			$api->method( 'getLastHttpCode' )->willReturn( $status );
			$x = $this->getMockBuilder( Rop_Twitter_Service::class )->onlyMethods( array( 'get_api' ) )->getMock();
			$x->method( 'get_api' )->willReturn( $api );

			$result = $x->test_connection( array( 'credentials' => array( 'oauth_token' => 't', 'oauth_token_secret' => 's' ) ) );
			$this->assertSame( $expected, is_wp_error( $result ) ? $result->get_error_code() : $result );
		}
	}

	/**
	 * Tumblr answers through its own client, which throws the HTTP status.
	 */
	public function test_tumblr_uses_its_client(): void {
		$credentials = array( 'consumer_key' => 'k', 'consumer_secret' => 's', 'oauth_token' => 't', 'oauth_token_secret' => 'ts' );
		foreach ( array( 200 => true, 401 => 'rop_connection_refused', 0 => 'rop_connection_unknown' ) as $status => $expected ) {
			$api = $this->getMockBuilder( stdClass::class )->addMethods( array( 'getUserInfo' ) )->getMock();
			if ( 200 !== $status ) {
				$api->method( 'getUserInfo' )->willThrowException( new Exception( 'secret answer', $status ) );
			}
			$api->expects( $this->once() )->method( 'getUserInfo' );
			$tumblr = $this->getMockBuilder( Rop_Tumblr_Service::class )->onlyMethods( array( 'get_api' ) )->getMock();
			$tumblr->method( 'get_api' )->willReturn( $api );

			$result = $tumblr->test_connection( array( 'credentials' => $credentials ) );
			$this->assertSame( $expected, is_wp_error( $result ) ? $result->get_error_code() : $result );
		}
	}

	/**
	 * Google's expired token is renewed first; a refused renewal needs a new sign-in.
	 */
	public function test_google_renewal_decides_when_the_token_expired(): void {
		$account = $this->connect( 'gmb', array( 'access_token' => 'old', 'refresh_token' => 'r', 'created' => 1, 'expires_in' => 3600 ) );

		$this->answer( 200, array( 'code' => 400 ) );
		$this->assertSame( 'refused', $this->result( $account ) );
		$this->answer( 200, array( 'code' => 503 ) );
		$this->assertSame( 'unknown', $this->result( $account ) );
		$this->answer( 502, array() );
		$this->assertSame( 'unknown', $this->result( $account ) );
		$this->answer( 0 );
		$this->assertSame( 'unknown', $this->result( $account ) );
	}

	/**
	 * A Google account that is removed while its token is renewed stays removed; otherwise the new token is saved.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $removed Whether the account is removed meanwhile.
	 */
	public function test_google_renewal_keeps_newer_data( $removed ): void {
		$account = $this->connect( 'gmb', array( 'access_token' => 'old', 'refresh_token' => 'r', 'created' => 1, 'expires_in' => 3600 ) );
		$this->answer( 200, array( 'code' => 200, 'token_data' => array( 'access_token' => 'new', 'created' => time(), 'expires_in' => 3600 ) ) );
		add_filter(
			'pre_http_request',
			static function ( $answer, $args, $url ) use ( $removed ) {
				if ( $removed && false !== strpos( $url, 'gmb/v1/access-token' ) ) {
					update_option( 'rop_data', array( 'services' => array() ) );
				}

				return $answer;
			},
			20,
			3
		);

		$this->assertSame( 'works', $this->result( $account ) );
		$this->assertSame( $removed ? null : 'new', get_option( 'rop_data' )['services']['gmb_s1']['credentials']['access_token'] ?? null );
	}

	/**
	 * A LinkedIn account of the user's own app cannot share any more.
	 */
	public function test_linkedin_own_app_is_refused(): void {
		$this->answer( 200 );

		$this->assertSame( 'refused', $this->result( $this->connect( 'linkedin', array( 'client_id' => 'c', 'token' => 't' ) ) ) );
		$this->assertSame( array(), $this->requests );
	}

	/**
	 * The dashboard is told which accounts can be tested; the others are never asked.
	 */
	public function test_accounts_that_cannot_be_tested(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->answer( 200 );
		$expected = array(
			'telegram'  => true,
			'twitter'   => false,
			'webhook'   => false,
			'pinterest' => false,
		);
		$this->connect( 'telegram' );
		foreach ( array( 'twitter', 'webhook', 'pinterest' ) as $network ) {
			$this->assertSame( 'unknown', $this->result( $this->connect( $network, array( 'rop_auth_token' => 'twitter' === $network ? 'token' : '' ) ) ) );
		}
		$this->assertSame( array(), $this->requests );

		$services = $this->api( 'get_authenticated_services' )->get_data()['data'];
		foreach ( $expected as $network => $testable ) {
			$this->assertSame( $testable, $services[ $network . '_s1' ]['available_accounts'][ $network . '_s1_a1' ]['can_test_connection'], $network );
		}
		$this->assertStringNotContainsString( 'can_test_connection', serialize( get_option( 'rop_data' ) ) );
	}

	/**
	 * The API gives a message without the raw answer, and asks the network once in ten seconds.
	 */
	public function test_api_answers_and_limits_the_requests(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$telegram = array( 'account_id' => $this->connect( 'telegram' ) );
		$bluesky  = array( 'account_id' => $this->connect( 'bluesky' ) );

		$this->answer( 401, array( 'description' => 'raw answer 1:token' ) );
		$this->assertSame(
			array(
				'result'  => 'refused',
				'message' => 'The connection does not work: the account needs to be reconnected.',
			),
			$this->api( 'test_connection', $telegram )->get_data()['data']
		);
		$this->assertSame( 'unknown', $this->api( 'test_connection', $telegram )->get_data()['data']['result'] );
		$this->assertCount( 1, $this->requests, 'The second test within ten seconds must not reach the network.' );

		$this->answer( 200 );
		$this->assertSame(
			array(
				'result'  => 'works',
				'message' => 'Connection works',
			),
			$this->api( 'test_connection', $bluesky )->get_data()['data'],
			'The limit is per account.'
		);
	}

	/**
	 * Only administrators can test a connection.
	 */
	public function test_api_needs_an_administrator(): void {
		$data = array( 'account_id' => $this->connect( 'telegram' ) );
		$this->answer( 200 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->api( 'test_connection', $data )->get_status() );
		$this->assertSame( array(), $this->requests );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 200, $this->api( 'test_connection', $data )->get_status() );
		$this->assertCount( 1, $this->requests );
	}

	/**
	 * An account that is gone, or data that breaks the client, gives no answer instead of an error.
	 */
	public function test_broken_accounts_are_unknown(): void {
		$this->answer( 200 );

		$this->assertSame( 'unknown', $this->result( 'telegram_s1_gone' ) );
		add_filter(
			'pre_http_request',
			static function () {
				throw new Exception( 'broken' );
			},
			1
		);
		$this->assertSame( 'unknown', $this->result( $this->connect( 'telegram' ) ) );
	}
}
