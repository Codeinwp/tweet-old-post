<?php
/**
 * ROP Test serialized account payloads for PHPUnit.
 *
 * Account payloads from the auth service are base64-encoded serialized
 * strings. A payload that carries an object must be rejected without
 * instantiating the object.
 *
 * @package    ROP
 * @subpackage Tests
 */

/**
 * Records whether PHP woke an instance up from a serialized string.
 */
class Rop_Test_Wakeup_Probe {

	/**
	 * Whether any instance was unserialized.
	 *
	 * @var bool
	 */
	public static $woken = false;

	/**
	 * Called by unserialize() when it builds an instance.
	 *
	 * @return void
	 */
	public function __wakeup() {
		self::$woken = true;
	}
}

/**
 * Test serialized payload validation.
 */
class Test_RopSerializedPayload extends WP_UnitTestCase {

	/**
	 * Reset the probe.
	 */
	public function setUp(): void {
		parent::setUp();
		Rop_Test_Wakeup_Probe::$woken = false;
	}

	/**
	 * An account payload with a serialized object is rejected and the object is never built.
	 */
	public function test_rejects_object_payload_without_instantiating_it(): void {
		$service = new Rop_Linkedin_Service();

		$added = $service->add_account_with_app(
			array(
				'id'    => base64_encode( serialize( new Rop_Test_Wakeup_Probe() ) ),
				'pages' => base64_encode( serialize( array( array( 'notify_user_at' => 4102444800 ) ) ) ),
			)
		);

		$this->assertFalse( $added );
		$this->assertFalse( Rop_Test_Wakeup_Probe::$woken );
	}

	/**
	 * Account payloads with an object nested in the `pages` field, one per service.
	 *
	 * @return array<string, array{class-string<Rop_Services_Abstract>, callable(): array<string, mixed>}>
	 */
	public function nested_object_payloads(): array {
		$nested = static function () {
			return base64_encode( serialize( array( array( 'id' => '1', 'probe' => new Rop_Test_Wakeup_Probe() ) ) ) );
		};
		$id     = base64_encode( serialize( '1' ) );

		return array(
			'linkedin pages' => array(
				'Rop_Linkedin_Service',
				static function () use ( $nested, $id ) {
					return array( 'id' => $id, 'pages' => $nested() );
				},
			),
			'facebook pages list' => array(
				'Rop_Facebook_Service',
				static function () use ( $id ) {
					return array(
						'id'    => $id,
						'pages' => array( base64_encode( serialize( array( 'id' => '1', 'probe' => new Rop_Test_Wakeup_Probe() ) ) ) ),
					);
				},
			),
			'vk pages' => array(
				'Rop_Vk_Service',
				static function () use ( $nested, $id ) {
					return array( 'id' => $id, 'pages' => $nested() );
				},
			),
			'gmb pages' => array(
				'Rop_Gmb_Service',
				static function () use ( $nested, $id ) {
					return array( 'id' => $id, 'pages' => $nested() );
				},
			),
			'tumblr pages' => array(
				'Rop_Tumblr_Service',
				static function () use ( $nested, $id ) {
					return array( 'id' => $id, 'pages' => $nested() );
				},
			),
		);
	}

	/**
	 * An object nested inside an account payload is never built.
	 *
	 * @dataProvider nested_object_payloads
	 *
	 * @param class-string<Rop_Services_Abstract> $service_class The service that decodes the payload.
	 * @param callable(): array<string, mixed>    $payload       Builds the account payload.
	 */
	public function test_never_instantiates_a_nested_object( string $service_class, callable $payload ): void {
		$data                         = $payload();
		Rop_Test_Wakeup_Probe::$woken = false;
		$service                      = new $service_class();

		try {
			$service->add_account_with_app( $data );
		} catch ( \Throwable $e ) {
			// A malformed payload may fail later on; only the object matters here.
			unset( $e );
		}

		$this->assertFalse( Rop_Test_Wakeup_Probe::$woken );
	}

	/**
	 * Payloads that hide an object in the decoded `id` or `pages`, for each REST route.
	 *
	 * In the `self` case a page refers to itself before the object, so a check
	 * that stops at the recursion never reaches the object.
	 *
	 * The object sits in a field that the services copy into the stored account,
	 * so it would be saved in `rop_data` and built on the next read.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function stored_object_payloads(): array {
		$cases = array();
		foreach ( array( 'add_account_fb', 'add_account_li', 'add_account_vk', 'add_account_gmb', 'add_account_tumblr' ) as $route ) {
			$cases[ $route . ' id' ]    = array( $route, 'id' );
			$cases[ $route . ' pages' ] = array( $route, 'pages' );
			$cases[ $route . ' self' ]  = array( $route, 'self' );
		}
		return $cases;
	}

	/**
	 * An object hidden in an account payload is neither stored nor built.
	 *
	 * @dataProvider stored_object_payloads
	 *
	 * @param string $route The REST API method that adds the account.
	 * @param string $field The payload field that holds the object: id, pages or self.
	 */
	public function test_never_stores_an_object_from_an_account_payload( string $route, string $field ): void {
		$page = array(
			'self'          => null,
			'id'            => '1',
			'name'          => 'Page',
			'email'         => 'page@example.com',
			'img'           => '',
			'account'       => 'Page',
			'user'          => 'Page',
			'is_company'    => false,
			'access_token'  => 'pages' === $field ? array( 'probe' => new Rop_Test_Wakeup_Probe() ) : 'token',
			'created'       => 1,
			'expires_in'    => 1,
			'refresh_token' => 'refresh',
			'credentials'   => array(
				'oauth_token'        => 'pages' === $field ? array( 'probe' => new Rop_Test_Wakeup_Probe() ) : 'token',
				'oauth_token_secret' => 'secret',
				'consumer_key'       => 'key',
				'consumer_secret'    => 'secret',
			),
		);
		$id   = 'id' === $field ? array( 'probe' => new Rop_Test_Wakeup_Probe() ) : '1';
		if ( 'self' === $field ) {
			$page['access_token'] = array( 'probe' => new Rop_Test_Wakeup_Probe() );
			$page['self']         = &$page;
		}

		if ( 'add_account_fb' === $route ) {
			$pages = array( base64_encode( serialize( $page ) ) );
		} elseif ( 'add_account_li' === $route ) {
			$pages = base64_encode( serialize( array( $page, array( 'notify_user_at' => 4102444800 ) ) ) );
		} else {
			$pages = base64_encode( serialize( array( $page ) ) );
		}

		$request = new WP_REST_Request( 'POST', '/example' );
		$request->set_param( 'req', $route );
		$request->set_body(
			wp_json_encode(
				array(
					'id'    => base64_encode( serialize( $id ) ),
					'pages' => $pages,
				)
			)
		);
		Rop_Test_Wakeup_Probe::$woken = false;

		// In production a warning does not stop the request, so the account is still stored.
		// PHPUnit turns warnings into exceptions, so mute them for this call.
		set_error_handler( '__return_true' );
		try {
			( new Rop_Rest_Api() )->api( $request );
		} catch ( \Throwable $e ) {
			// A rejected payload may fail later on; only what is stored matters here.
			unset( $e );
		} finally {
			restore_error_handler();
		}

		wp_cache_delete( 'rop_data', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		get_option( 'rop_data' );

		$this->assertFalse( Rop_Test_Wakeup_Probe::$woken );
	}
}
