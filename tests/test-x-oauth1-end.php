<?php
/**
 * Tests for the end of OAuth 1.0a at X.
 *
 * @package ROP
 */

/**
 * The warning, the sign-in fields, a reconnect and a refused share.
 */
class Test_Rop_X_OAuth1_End extends WP_UnitTestCase {

	const OAUTH1 = array( 'oauth_token' => 't', 'oauth_token_secret' => 's', 'consumer_key' => 'k', 'consumer_secret' => 'c' );

	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( 1 );
		( new Rop_Services_Model() )->reset_authenticated_services();
	}

	/**
	 * Connect @example (id 42).
	 *
	 * @param array<string, string> $credentials The credentials.
	 * @param bool                  $active      Whether the account shares.
	 */
	private function connect( $credentials, $active = true ) {
		( new Rop_Services_Model() )->add_authenticated_service(
			array(
				'twitter_42' => array(
					'id'                 => '42',
					'service'            => 'twitter',
					'credentials'        => $credentials,
					'available_accounts' => array( array( 'id' => '42', 'service' => 'twitter', 'active' => $active, 'user' => '@example', 'account' => 'Example', 'img' => '' ) ),
				),
			)
		);
	}

	/**
	 * Move the date X stops OAuth 1.0a.
	 *
	 * @param string $date Relative or absolute date.
	 */
	private function end_on( $date ) {
		add_filter(
			'rop_x_oauth1_end_date',
			function () use ( $date ) {
				return gmdate( 'Y-m-d', strtotime( $date ) );
			}
		);
	}

	/**
	 * The notice of this request.
	 *
	 * @return string
	 */
	private function notice() {
		ob_start();
		( new Rop_Admin_Notices() )->x_oauth1_notice();
		return ob_get_clean();
	}

	public function test_the_date_can_move_and_a_broken_one_is_ignored() {
		$this->assertSame( '2027-03-31 00:00', gmdate( 'Y-m-d H:i', Rop_Twitter_Service::oauth1_end() ) );
		foreach ( array( 'never', '', null, '2027-02-31', '+1 day' ) as $broken ) {
			$answer = function () use ( $broken ) {
				return $broken;
			};
			add_filter( 'rop_x_oauth1_end_date', $answer );
			$this->assertSame( '2027-03-31 00:00', gmdate( 'Y-m-d H:i', Rop_Twitter_Service::oauth1_end() ) );
			remove_filter( 'rop_x_oauth1_end_date', $answer );
		}
		$this->end_on( '2030-06-01' );
		$this->assertSame( '2030-06-01 00:00', gmdate( 'Y-m-d H:i', Rop_Twitter_Service::oauth1_end() ) );
	}

	/**
	 * Credentials and whether their account has to be connected again.
	 */
	public function credentials() {
		return array(
			'own keys, OAuth 1.0a'         => array( self::OAUTH1, true ),
			'own keys, OAuth 2.0'          => array( array( 'auth_type' => 'oauth2', 'access_token' => 'a' ), false ),
			'Revive Social sign-in'        => array( array( 'rop_auth_token' => 'r' ), false ),
			'old app route with a key too' => array( array( 'rop_auth_token' => 'r', 'consumer_key' => 'k' ), false ),
		);
	}

	/**
	 * @dataProvider credentials
	 */
	public function test_the_notice_names_only_accounts_on_oauth1( $credentials, $shown ) {
		$this->end_on( '+3 months' );
		$this->assertSame( '', $this->notice(), 'No X account.' );
		$this->connect( $credentials );
		$this->assertSame( $shown, false !== strpos( $this->notice(), 'Your X account @example uses a sign-in that X turns off on' ) );
		$this->end_on( 'today' );
		$this->assertSame( $shown, false !== strpos( $this->notice(), 'uses a sign-in that X turned off on' ) );
	}

	public function test_the_notice_is_for_administrators() {
		$this->connect( self::OAUTH1 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', $this->notice() );

		// Managed hosts take the right to install plugins away from administrators.
		wp_set_current_user( 1 );
		add_filter(
			'user_has_cap',
			function ( $caps ) {
				return array_merge( $caps, array( 'install_plugins' => false ) );
			}
		);
		$this->assertStringContainsString( '@example', $this->notice() );
	}

	public function test_a_dismissed_notice_comes_back_once_in_the_last_month() {
		$this->connect( self::OAUTH1 );
		$dismiss = function () {
			preg_match( '/href="([^"]+admin-ajax[^"]+)"/', $this->notice(), $link );
			parse_str( (string) wp_parse_url( html_entity_decode( $link[1] ), PHP_URL_QUERY ), $_REQUEST );
			$stop = function () {
				throw new Exception( 'redirect' );
			};
			add_filter( 'wp_redirect', $stop );
			try {
				Rop_Admin_Notices_Helpers::rop_notice_dismissed();
			} catch ( Exception $e ) {
				$this->assertSame( 'redirect', $e->getMessage() );
			}
			remove_filter( 'wp_redirect', $stop );
			$_REQUEST = array();
		};

		$this->end_on( '+3 months' );
		$this->assertNotSame( '', $this->notice() );
		$dismiss();
		$this->assertSame( '', $this->notice() );

		$this->end_on( 'last day of this month' );
		$this->assertStringContainsString( '@example', $this->notice() );
		$dismiss();
		$this->assertSame( '', $this->notice() );
		$this->end_on( 'today' );
		$this->assertSame( '', $this->notice() );
		$this->end_on( '-2 months' );
		$this->assertSame( '', $this->notice() );
	}

	public function test_the_old_keys_are_not_offered_after_the_end() {
		$fields = function () {
			return array_keys( ( new Rop_Global_Settings() )->get_available_services()['twitter']['credentials'] );
		};
		$this->end_on( '+1 day' );
		$this->assertSame( array( 'client_id', 'client_secret', 'consumer_key', 'consumer_secret' ), $fields() );
		$this->end_on( 'today' );
		$this->assertSame( array( 'client_id', 'client_secret' ), $fields() );
	}

	/**
	 * @testWith [true]
	 *           [false]
	 */
	public function test_a_reconnect_keeps_the_account_as_it_was( $active ) {
		$this->connect( self::OAUTH1, $active );
		$model = new Rop_Post_Format_Model();
		$model->add_update_post_format( 'twitter_42_42', array( 'custom_text' => 'Mine' ) + $model->get_post_format( 'twitter_42_42' ) );

		add_filter(
			'pre_http_request',
			function () {
				return array( 'response' => array( 'code' => 200 ), 'body' => '{"data":{"id":"42","name":"Example","username":"example"}}' );
			}
		);
		$x = new Rop_Twitter_Service();
		$this->assertTrue( $x->authenticate( array( 'auth_type' => 'oauth2', 'access_token' => 'a' ) ) );
		$services = new Rop_Services_Model();
		$services->add_authenticated_service( array( $x->get_service_id() => $x->get_service() ) );

		$this->assertSame( array( 'twitter_42' ), array_keys( $services->get_authenticated_services( 'twitter' ) ) );
		$this->assertSame( $active, isset( $services->get_active_accounts()['twitter_42_42'] ) );
		$this->assertSame( '', $this->notice() );
		if ( ! $active ) {
			return; // An account that is off has no post format to read.
		}
		$this->assertSame( 'Mine', ( new Rop_Post_Format_Model() )->get_post_format( 'twitter_42_42' )['custom_text'] );
	}

	public function test_another_account_is_added_switched_off() {
		$this->connect( self::OAUTH1 );
		add_filter(
			'pre_http_request',
			function () {
				return array( 'response' => array( 'code' => 200 ), 'body' => '{"data":{"id":"7","name":"Other","username":"other"}}' );
			}
		);
		$x = new Rop_Twitter_Service();
		$x->authenticate( array( 'auth_type' => 'oauth2', 'access_token' => 'a' ) );
		$this->assertFalse( $x->get_service()['available_accounts']['twitter_7_7']['active'] );
	}

	/**
	 * Credentials, the end date and whether a refused share asks to reconnect.
	 *
	 * @testWith ["oauth1", "today", true]
	 *           ["oauth1", "+1 day", false]
	 *           ["oauth2", "today", false]
	 */
	public function test_a_refused_share_asks_to_reconnect_after_the_end( $type, $end, $asks ) {
		$this->end_on( $end );
		$log = new Rop_Logger();
		$log->clear_user_logs();
		add_filter( 'rop_dont_work_on_staging', '__return_false' );
		add_filter(
			'pre_http_request',
			function () {
				return array( 'response' => array( 'code' => 401 ), 'body' => '{}', 'headers' => array() );
			}
		);

		$api = $this->createMock( Rop_Vendor\TwitterOAuth\TwitterOAuth::class );
		$api->method( 'post' )->willReturn( (object) array( 'detail' => 'Unauthorized' ) );
		$api->method( 'getLastXHeaders' )->willReturn( array() );
		$x = $this->getMockBuilder( Rop_Twitter_Service::class )->onlyMethods( array( 'get_api' ) )->getMock();
		$x->method( 'get_api' )->willReturn( $api );
		$x->set_credentials( 'oauth1' === $type ? self::OAUTH1 : array( 'auth_type' => 'oauth2', 'x_user_id' => '42', 'access_token' => 'a', 'refresh_token' => '', 'expires_at' => time() + 60 ) );

		$this->assertFalse(
			$x->share(
				array( 'post_id' => self::factory()->post->create(), 'account_id' => 'twitter_42_42', 'post_url' => '', 'post_with_image' => false, 'content' => 'Hello', 'hashtags' => '', 'title' => 'Example', 'service' => 'twitter' ),
				array( 'user' => '@example' )
			)
		);
		$logs = wp_json_encode( $log->get_logs() );
		$this->assertStringContainsString( 'Error posting on X', $logs );
		$this->assertSame( $asks, false !== strpos( $logs, 'Reconnect it to keep sharing.' ) );
	}

	/**
	 * X refuses a video before the plugin gets an answer: the library throws.
	 *
	 * @testWith ["today", 1]
	 *           ["+1 day", 0]
	 */
	public function test_a_refused_video_asks_to_reconnect_after_the_end( $end, $asks ) {
		$this->end_on( $end );
		$log = new Rop_Logger();
		$log->clear_user_logs();
		$api = $this->createMock( Rop_Vendor\TwitterOAuth\TwitterOAuth::class );
		$api->method( 'upload' )->willThrowException( new Exception( 'refused' ) );
		$x = new Rop_Twitter_Service();
		$x->set_credentials( self::OAUTH1 );
		$upload = new ReflectionMethod( $x, 'twitter_media_post' );
		$upload->setAccessible( true );

		try {
			$upload->invoke( $x, array( 'post_image' => home_url( '/clip.mp4' ), 'mimetype' => array( 'type' => 'video/mp4' ) ), $api );
			$this->fail( 'The error must still stop the share.' );
		} catch ( Exception $e ) {
			$this->assertSame( 'refused', $e->getMessage() );
		}
		$this->assertSame( $asks, substr_count( wp_json_encode( $log->get_logs() ), 'Reconnect it to keep sharing.' ) );
	}
}
