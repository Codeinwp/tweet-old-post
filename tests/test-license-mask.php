<?php
/**
 * ROP Test license key display masking for PHPUnit.
 *
 * get_license_data_view() builds the license field placeholder by repeating '*'
 * for every character of the stored key except the last four. A key shorter than
 * that made the repeat count negative, which is an uncaught ValueError on PHP 8
 * and took down every admin request that enqueues the settings.
 *
 * @package     ROP
 * @subpackage  Tests
 * @license     http://opensource.org/licenses/gpl-2.0.php GNU Public License
 */

/**
 * Test license key display masking. class.
 */
class Test_RopLicenseMask extends WP_UnitTestCase {

	/**
	 * The default, unmasked placeholder.
	 *
	 * @var string
	 */
	const DEFAULT_MASK = 'Add your license key here...';

	/**
	 * Removes the license option so no state leaks into other suites.
	 */
	public function tearDown(): void {
		delete_option( 'tweet_old_post_pro_license_data' );
		parent::tearDown();
	}

	/**
	 * Store a pro license data object and return its display view.
	 *
	 * @param array $license_data The license data to persist.
	 *
	 * @return array
	 */
	private function get_view( $license_data ) {
		if ( ! defined( 'ROP_PRO_VERSION' ) ) {
			define( 'ROP_PRO_VERSION', '3.1.0' );
		}

		update_option( 'tweet_old_post_pro_license_data', (object) $license_data );

		$global = new Rop_Global_Settings();

		return $global->get_license_data_view();
	}

	/**
	 * An activation failure does not make a future date expired.
	 *
	 * @dataProvider provide_license_statuses
	 * @param string $status Stored activation status.
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_future_expiration_does_not_depend_on_activation( $status ) {
		$view = $this->get_view(
			array(
				'license' => $status,
				'expires' => '2099-11-10 23:59:59',
			)
		);

		$this->assertSame( 'Expires on November 10, 2099.', $view['expires'] );
		$this->assertSame( $status, $view['license'] );
	}

	/**
	 * Activation status does not make a past date current.
	 *
	 * @dataProvider provide_license_statuses
	 * @param string $status Stored activation status.
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_past_expiration_does_not_depend_on_activation( $status ) {
		$view = $this->get_view(
			array(
				'license' => $status,
				'expires' => '2000-11-10 23:59:59',
			)
		);

		$this->assertSame( 'Expired on November 10, 2000.', $view['expires'] );
		$this->assertSame( $status, $view['license'] );
	}

	/**
	 * Activation states received by the license display.
	 *
	 * @return array<string, array{string}>
	 */
	public function provide_license_statuses() {
		return array(
			'invalid'    => array( 'invalid' ),
			'expired'    => array( 'expired' ),
			'not active' => array( 'not_active' ),
			'valid'      => array( 'valid' ),
		);
	}

	/**
	 * A missing date cannot establish that the license expired.
	 *
	 * @dataProvider provide_unusable_expirations
	 * @param mixed $expires Stored expiration value.
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_unusable_expiration_has_no_date_message( $expires ) {
		$view = $this->get_view(
			array(
				'license' => 'invalid',
				'expires' => $expires,
			)
		);

		$this->assertSame( '', $view['expires'] );
		$this->assertSame( 'invalid', $view['license'] );
	}

	/**
	 * Values that do not describe an expiration date.
	 *
	 * @return array<string, array{mixed}>
	 */
	public function provide_unusable_expirations() {
		return array(
			'null'       => array( null ),
			'empty'      => array( '' ),
			'unparsable' => array( 'not-a-date' ),
			'lifetime'   => array( 'lifetime' ),
			'array'      => array( array() ),
		);
	}

	/**
	 * A key shorter than the displayed suffix must not crash.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_short_key_does_not_crash() {
		$view = $this->get_view(
			array(
				'license' => 'invalid',
				'key'     => 'abc',
			)
		);

		$this->assertEquals( self::DEFAULT_MASK, $view['passwordMask'], 'A key shorter than 4 chars should fall back to the default placeholder' );
	}

	/**
	 * An empty or unusable key must not crash either.
	 *
	 * @param mixed $key The stored key.
	 *
	 * @dataProvider provide_empty_keys
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_empty_key_falls_back_to_default( $key ) {
		$view = $this->get_view(
			array(
				'license' => 'invalid',
				'key'     => $key,
			)
		);

		$this->assertEquals( self::DEFAULT_MASK, $view['passwordMask'], 'An empty key should fall back to the default placeholder' );
	}

	/**
	 * Empty key values reaching the display path.
	 *
	 * @return array
	 */
	public function provide_empty_keys() {
		return array(
			'empty string' => array( '' ),
			'null'         => array( null ),
			'array'        => array( array() ),
		);
	}

	/**
	 * A key exactly as long as the suffix must not be displayed in full.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_four_char_key_is_not_leaked() {
		$view = $this->get_view(
			array(
				'license' => 'invalid',
				'key'     => 'abcd',
			)
		);

		$this->assertEquals( self::DEFAULT_MASK, $view['passwordMask'], 'A 4 char key should not be displayed unmasked' );
	}

	/**
	 * A real key keeps showing only its last four characters.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_real_key_shows_only_last_four_chars() {
		$key  = str_repeat( 'a', 28 ) . 'wxyz';
		$view = $this->get_view(
			array(
				'license' => 'valid',
				'key'     => $key,
			)
		);

		$this->assertEquals( str_repeat( '*', 28 ) . 'wxyz', $view['passwordMask'], 'Only the last 4 chars of the key should be visible' );
	}
}
