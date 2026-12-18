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
				$this->assertSame( 'second', get_option( 'rop_x_token_42' )['refresh_token'] );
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

	/**
	 * @dataProvider callback_ports
	 */
	public function test_callback_url_keeps_the_site_port( $home, $callback ) {
		$filter = function ( $url, $path ) use ( $home ) {
			return $home . '/wp-admin/' . $path;
		};
		add_filter( 'admin_url', $filter, 10, 2 );
		$url = ( new Rop_Twitter_Service() )->callback_url();
		remove_filter( 'admin_url', $filter );

		$this->assertSame( $callback, $url );
	}

	public function callback_ports() {
		return array(
			'port 8080' => array( 'http://localhost:8080', 'http://localhost:8080/wp-admin/admin.php?page=TweetOldPost&network=twitter' ),
			'port 80'   => array( 'http://localhost:80', 'http://localhost/wp-admin/admin.php?page=TweetOldPost&network=twitter' ),
		);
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

	/** @var array<int,array{url:string,args:array}> */
	private $requests = array();

	/**
	 * Connect @example (id 42) with an OAuth 2.0 pair.
	 *
	 * @param array $credentials Credential overrides.
	 * @return Rop_Twitter_Service
	 */
	private function connect( $credentials = array() ) {
		$credentials = array_merge(
			array(
				'auth_type' => 'oauth2', 'client_id' => 'client', 'client_secret' => 'secret',
				'x_user_id' => '42', 'access_token' => 'old', 'refresh_token' => 'first', 'expires_at' => time() - 1,
			),
			$credentials
		);
		( new Rop_Services_Model() )->add_authenticated_service( array(
			'twitter_42' => array(
				'id' => '42', 'service' => 'twitter', 'credentials' => $credentials,
				'available_accounts' => array( array( 'id' => '42', 'service' => 'twitter', 'active' => true, 'user' => '@example', 'account' => 'Example', 'img' => '' ) ),
			),
		) );
		add_filter( 'rop_dont_work_on_staging', '__return_false' );
		$x = new Rop_Twitter_Service();
		$x->set_credentials( $credentials );
		return $x;
	}

	/**
	 * Answer X requests with $answer( $url, $args ) and record them.
	 *
	 * @param callable $answer Returns array( code, body ) or null for 200 '{}'.
	 */
	private function mock_x( $answer ) {
		$this->requests = array();
		add_filter(
			'pre_http_request',
			function ( $result, $args, $url ) use ( $answer ) {
				$this->requests[] = array( 'url' => $url, 'args' => $args );
				list( $code, $body ) = $answer( $url, $args ) ?? array( 200, '{}' );
				return array( 'response' => array( 'code' => $code ), 'body' => $body, 'headers' => array() );
			},
			10,
			3
		);
	}

	private function count_requests( $url ) {
		return count( array_filter( $this->requests, function ( $r ) use ( $url ) {
			return 0 === strpos( $r['url'], $url );
		} ) );
	}

	private function share( $x, $details = array() ) {
		return $x->share( array_merge( array(
			'post_id' => self::factory()->post->create(), 'account_id' => 'twitter_42_42', 'post_url' => '',
			'post_with_image' => false, 'content' => 'Hello', 'hashtags' => '', 'title' => 'Example', 'service' => 'twitter',
		), $details ), array( 'user' => '@example' ) );
	}

	/** Rotates first → second, accepts Bearer new, refuses anything else. */
	private function rotating_x() {
		$this->mock_x( function ( $url, $args ) {
			if ( 'https://api.x.com/2/oauth2/token' === $url ) {
				return 'first' === $args['body']['refresh_token'] ? array( 200, '{"access_token":"new","refresh_token":"second","expires_in":7200}' ) : array( 400, '{"error":"invalid_request"}' );
			}
			return 'Bearer new' === ( $args['headers']['Authorization'] ?? '' ) ? array( 201, '{"data":{"id":"99"}}' ) : array( 401, '{}' );
		} );
	}

	public function test_a_stale_rop_data_write_keeps_the_rotated_pair() {
		$x = $this->connect();
		$selector = new Rop_Posts_Selector_Model();
		$post_id = self::factory()->post->create();
		$this->rotating_x();
		$this->assertTrue( $this->share( $x, array( 'post_id' => $post_id ) ) );
		// The queue cron writes its older copy of rop_data after share().
		$selector->update_buffer( 'twitter_42_42', $post_id );
		$stored = ( new Rop_Services_Model() )->get_authenticated_services( 'twitter' )['twitter_42']['credentials'];
		$x = new Rop_Twitter_Service();
		$x->set_credentials( $stored );
		$this->assertTrue( $this->share( $x ) );
		$this->assertSame( 1, $this->count_requests( 'https://api.x.com/2/oauth2/token' ) );
		$this->assertSame( 'second', get_option( 'rop_x_token_42' )['refresh_token'] );
	}

	public function test_an_account_removed_during_refresh_stays_removed() {
		$x = $this->connect();
		// update_authenticated_services() ignores an empty list, so keep a second account.
		( new Rop_Services_Model() )->add_authenticated_service( array( 'twitter_7' => array( 'id' => '7', 'service' => 'twitter', 'credentials' => array( 'oauth_token' => 't' ), 'available_accounts' => array( array( 'id' => '7', 'service' => 'twitter', 'active' => true, 'user' => '@other', 'account' => 'Other', 'img' => '' ) ) ) ) );
		$this->mock_x( function ( $url ) {
			if ( 'https://api.x.com/2/oauth2/token' === $url ) {
				( new Rop_Services_Model() )->delete_authenticated_service( '42', 'twitter' );
				return array( 200, '{"access_token":"new","refresh_token":"second","expires_in":7200}' );
			}
			return array( 201, '{"data":{"id":"99"}}' );
		} );
		$this->share( $x );
		$this->assertArrayNotHasKey( 'twitter_42', ( new Rop_Services_Model() )->get_authenticated_services( 'twitter' ) );
	}

	public function test_a_run_waits_for_the_pair_another_run_is_rotating() {
		global $wpdb;
		$x = $this->connect();
		// Another run holds the refresh lock.
		$wpdb->insert( $wpdb->options, array( 'option_name' => 'rop_x_refresh_42', 'option_value' => 'other|' . ( time() + 30 ), 'autoload' => 'no' ) );
		$claims = 0;
		add_filter( 'query', function ( $sql ) use ( &$claims, $wpdb ) {
			if ( false !== strpos( $sql, 'INSERT IGNORE' ) && false !== strpos( $sql, 'rop_x_refresh_42' ) && 2 === ++$claims ) {
				// The other run finishes: it stores its pair and releases the lock.
				Rop_X_Client::save( array( 'x_user_id' => '42', 'access_token' => 'new', 'refresh_token' => 'second', 'expires_at' => time() + 7200 ) );
				$wpdb->delete( $wpdb->options, array( 'option_name' => 'rop_x_refresh_42' ) );
			}
			return $sql;
		} );
		$this->rotating_x();
		$this->assertTrue( $this->share( $x ) );
		$this->assertGreaterThanOrEqual( 2, $claims, 'The first claim must be refused while the other run holds the lock.' );
		$this->assertSame( 0, $this->count_requests( 'https://api.x.com/2/oauth2/token' ) );
	}

	public static function failed_refresh_cases() {
		return array(
			// credentials, X answers, token requests, tweet requests.
			'token endpoint fails' => array( array(), 'refuse-token', 1, 0 ),
			'no stored refresh token' => array( array( 'refresh_token' => '' ), 'refuse-token', 0, 0 ),
			'second 401 after a refresh' => array( array( 'expires_at' => time() + 7200 ), 'always-401', 1, 2 ),
		);
	}

	/** @dataProvider failed_refresh_cases */
	public function test_a_failed_refresh_stops_the_share( $credentials, $answers, $token_requests, $tweet_requests ) {
		$x = $this->connect( $credentials );
		$this->mock_x( function ( $url ) use ( $answers ) {
			if ( 'https://api.x.com/2/oauth2/token' === $url ) {
				return 'refuse-token' === $answers ? array( 400, '{"error":"invalid_request","error_description":"Value passed for the token was invalid."}' ) : array( 200, '{"access_token":"new","refresh_token":"second","expires_in":7200}' );
			}
			return array( 401, '{}' );
		} );
		$this->assertFalse( $this->share( $x ) );
		$this->assertSame( $token_requests, $this->count_requests( 'https://api.x.com/2/oauth2/token' ) );
		$this->assertSame( $tweet_requests, $this->count_requests( 'https://api.x.com/2/tweets' ) );
		$this->assertFalse( get_option( 'rop_x_refresh_42' ), 'The lock must be released.' );
	}

	public function test_uses_a_newer_pair_another_run_stored() {
		$x = $this->connect();
		Rop_X_Client::save( array( 'x_user_id' => '42', 'access_token' => 'new', 'refresh_token' => 'second', 'expires_at' => time() + 7200 ) );
		$this->rotating_x();
		$this->assertTrue( $this->share( $x ) );
		$this->assertSame( 0, $this->count_requests( 'https://api.x.com/2/oauth2/token' ) );
	}

	public function test_oauth1_keys_skip_the_oauth2_sign_in() {
		$x = $this->getMockBuilder( Rop_Twitter_Service::class )->onlyMethods( array( 'request_api_token' ) )->getMock();
		$x->method( 'request_api_token' )->willReturn( array( 'oauth_token' => 'request', 'oauth_token_secret' => 'request-secret' ) );
		$url = @$x->sign_in_url( array( 'credentials' => array( 'consumer_key' => 'key', 'consumer_secret' => 'secret' ) ) ); // @ hides the CLI session_start() notice.
		$this->assertSame( 'https://api.twitter.com/oauth/authorize?oauth_token=request&force_login=0', $url );
		$this->assertFalse( get_transient( 'rop_x_pending_' . get_current_user_id() . '_' . wp_hash( wp_get_session_token() ) ) );
	}

	public function test_a_failed_sign_in_is_logged() {
		$log = new Rop_Logger();
		$log->clear_user_logs();
		$x = new Rop_Twitter_Service();
		$_GET['code'] = 'example';
		$_GET['state'] = 'expired';
		try {
			$this->assertFalse( $x->maybe_authenticate() );
			$this->assertStringContainsString( 'the sign-in request expired', wp_json_encode( $log->get_logs() ) );

			$url = $x->sign_in_url( array( 'credentials' => array( 'client_id' => 'client', 'client_secret' => 'typo' ) ) );
			parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $query );
			$_GET['state'] = $query['state'];
			$this->mock_x( function () {
				return array( 401, '{"error":"unauthorized_client","error_description":"Missing valid authorization header"}' );
			} );
			$this->assertFalse( $x->maybe_authenticate() );
			$this->assertStringContainsString( 'Missing valid authorization header', wp_json_encode( $log->get_logs() ) );
		} finally {
			unset( $_GET['code'], $_GET['state'] );
		}
	}

	public function test_settings_built_before_init_translate_nothing() {
		$instance = new ReflectionProperty( Rop_Global_Settings::class, 'instance' );
		$instance->setValue( null, null );
		$translated = 0;
		$count = function ( $text ) use ( &$translated ) {
			$translated++;
			return $text;
		};
		add_filter( 'gettext_tweet-old-post', $count );
		Rop_Global_Settings::instance();
		remove_filter( 'gettext_tweet-old-post', $count );
		$this->assertSame( 0, $translated );
		$this->assertSame( 'Client ID', Rop_Global_Settings::instance()->get_available_services()['twitter']['credentials']['client_id']['name'] );
	}

	/** Serves the media file and answers the upload steps; $init is the initialize answer. */
	private function media_x( $init = array( 200, '{"data":{"id":"m1"}}' ) ) {
		$this->mock_x( function ( $url, $args ) use ( $init ) {
			if ( 0 === strpos( $url, 'http://example.org/media/' ) ) {
				file_put_contents( $args['filename'], str_repeat( 'G', 1536 * 1024 ) );
				return array( 200, '' );
			}
			if ( false !== strpos( $url, 'command=STATUS' ) ) {
				return array( 200, '{"data":{"processing_info":{"state":"succeeded"}}}' );
			}
			if ( 'https://api.x.com/2/media/upload/initialize' === $url ) {
				return $init;
			}
			if ( false !== strpos( $url, '/media/upload' ) || 'https://api.x.com/2/media/upload' === $url ) {
				return array( 200, '{"data":{"id":"m1"}}' );
			}
			return array( 201, '{"data":{"id":"99"}}' );
		} );
	}

	private function share_media( $type ) {
		return $this->share( $this->connect( array( 'access_token' => 'new', 'expires_at' => time() + 7200 ) ), array(
			'post_with_image' => true, 'post_image' => 'http://example.org/media/file', 'mimetype' => array( 'type' => $type ),
		) );
	}

	private function tweet() {
		foreach ( $this->requests as $r ) {
			if ( 'https://api.x.com/2/tweets' === $r['url'] ) {
				return json_decode( $r['args']['body'], true );
			}
		}
		return null;
	}

	public function test_shares_an_image_with_its_media_id() {
		$this->media_x();
		$this->assertTrue( $this->share_media( 'image/png' ) );
		$upload = $this->requests[1];
		$this->assertSame( 'https://api.x.com/2/media/upload', $upload['url'] );
		$this->assertSame( 'Bearer new', $upload['args']['headers']['Authorization'] );
		$this->assertSame( base64_encode( str_repeat( 'G', 1536 * 1024 ) ), json_decode( $upload['args']['body'] )->media );
		$this->assertSame( array( 'm1' ), $this->tweet()['media']['media_ids'] );
	}

	public function test_shares_a_gif_in_chunks() {
		$this->media_x();
		$this->assertTrue( $this->share_media( 'image/gif' ) );
		$steps = array();
		foreach ( $this->requests as $r ) {
			if ( 0 === strpos( $r['url'], 'https://api.x.com/2/media/upload/' ) ) {
				$body = json_decode( $r['args']['body'], true );
				$steps[] = substr( $r['url'], strlen( 'https://api.x.com/2/media/upload/' ) ) . ( isset( $body['segment_index'] ) ? ':' . $body['segment_index'] : '' );
				$this->assertSame( 'Bearer new', $r['args']['headers']['Authorization'] );
			}
		}
		$this->assertSame( array( 'initialize', 'm1/append:0', 'm1/append:1', 'm1/finalize' ), $steps );
		$this->assertSame( array( 'm1' ), $this->tweet()['media']['media_ids'] );
	}

	public function test_a_failed_gif_upload_stops_the_share() {
		$this->media_x( array( 400, '{"errors":[{"message":"Invalid media"}]}' ) );
		$this->assertFalse( $this->share_media( 'image/gif' ) );
		$this->assertNull( $this->tweet() );
	}

	public function test_a_run_that_takes_an_expired_lock_gets_a_full_lifetime() {
		global $wpdb;
		$x = $this->connect();
		// A dead run left its lock behind; it expires while this run waits.
		$wpdb->insert( $wpdb->options, array( 'option_name' => 'rop_x_refresh_42', 'option_value' => 'dead|' . ( time() + 2 ), 'autoload' => 'no' ) );
		$second_claim = null;
		$lifetime = 0;
		$this->mock_x( function ( $url ) use ( $wpdb, &$second_claim, &$lifetime ) {
			if ( 'https://api.x.com/2/oauth2/token' === $url ) {
				$held = (string) $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'rop_x_refresh_42'" );
				$lifetime = (int) substr( strrchr( $held, '|' ), 1 ) - time();
				$second_claim = $wpdb->query( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('rop_x_refresh_42', 'other|9999999999', 'no')" );
				return array( 200, '{"access_token":"new","refresh_token":"second","expires_in":7200}' );
			}
			return array( 201, '{"data":{"id":"99"}}' );
		} );
		$this->assertTrue( $this->share( $x ) );
		$this->assertGreaterThanOrEqual( 29, $lifetime );
		$this->assertSame( 0, $second_claim, 'A second claim must be refused while this run holds the lock.' );
	}

	public function test_a_lost_token_write_is_retried_and_logged() {
		$log = new Rop_Logger();
		$log->clear_user_logs();
		$writes = 0;
		// The database keeps the old value, as when the write fails.
		add_filter( 'pre_update_option_rop_x_token_42', function ( $value, $old ) use ( &$writes ) {
			$writes++;
			return $old;
		}, 10, 2 );
		$this->assertFalse( Rop_X_Client::save( array( 'x_user_id' => '42', 'access_token' => 'new', 'refresh_token' => 'second', 'expires_at' => time() + 7200 ) ) );
		$this->assertSame( 2, $writes );
		$this->assertStringContainsString( 'Could not save the new X token', wp_json_encode( $log->get_logs() ) );
	}

	public function test_a_failed_external_gif_upload_deletes_the_download() {
		wp_mkdir_p( ROP_TEMP_IMAGES );
		$download = ROP_TEMP_IMAGES . 'rop-test.gif';
		file_put_contents( $download, 'GIF89a' );
		$x = $this->getMockBuilder( Rop_Twitter_Service::class )->onlyMethods( array( 'rop_download_external_image' ) )->getMock();
		$x->method( 'rop_download_external_image' )->willReturn( $download );
		$this->connect();
		$x->set_credentials( array(
			'auth_type' => 'oauth2', 'client_id' => 'client', 'client_secret' => 'secret',
			'x_user_id' => '42', 'access_token' => 'new', 'refresh_token' => 'first', 'expires_at' => time() + 7200,
		) );
		$this->media_x( array( 400, '{"errors":[{"message":"Invalid media"}]}' ) );
		$this->assertFalse( $this->share( $x, array( 'post_with_image' => true, 'post_image' => 'http://cdn.example.com/a.gif', 'mimetype' => array( 'type' => 'image/gif' ) ) ) );
		$this->assertFileDoesNotExist( $download );
		$this->assertNull( $this->tweet() );
	}
}
