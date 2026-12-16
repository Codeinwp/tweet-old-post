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
	 * Account payloads with an object nested in a checked field, one per service.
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
}
