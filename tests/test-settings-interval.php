<?php
/**
 * ROP Test general settings interval validation for PHPUnit.
 *
 * @package     ROP
 * @subpackage  Tests
 */

/**
 * Test interval validation when saving general settings.
 */
class Test_RopSettingsInterval extends WP_UnitTestCase {

	/**
	 * Minimum interval between shares, in hours.
	 *
	 * @return float
	 */
	public function min_interval() {
		return 2.0;
	}

	/**
	 * Pin the minimum interval.
	 */
	public function set_up(): void {
		parent::set_up();
		add_filter( 'rop_min_interval_bw_shares_min', array( $this, 'min_interval' ) );
	}

	/**
	 * Remove the filter added in set_up().
	 */
	public function tear_down(): void {
		remove_filter( 'rop_min_interval_bw_shares_min', array( $this, 'min_interval' ) );
		parent::tear_down();
	}

	/**
	 * A recurring interval saved on its own is raised to the minimum.
	 *
	 * @covers Rop_Settings_Model::save_settings
	 */
	public function test_saves_recurring_interval_without_default_interval(): void {
		$settings = new Rop_Settings_Model();
		$settings->save_settings( array( 'interval_r' => 1 ) );

		$saved = $settings->get_settings();
		$this->assertSame( 2.0, $saved['interval_r'] );
	}
}
