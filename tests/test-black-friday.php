<?php
/**
 * Black Friday notice configuration tests.
 *
 * @package     ROP
 * @subpackage  Tests
 */

/**
 * Revive's Black Friday configuration callback.
 */
class Test_RopBlackFriday extends WP_UnitTestCase {

	/**
	 * Another callback on the filter can return the configurations without the SDK's
	 * default notice; Revive must not read the missing key (issue #1180).
	 */
	public function test_configurations_without_the_default_notice_are_left_unchanged() {
		$configs = array( 'other-product' => array( 'title' => 'Other sale' ) );

		$this->assertSame( $configs, Rop_Admin::add_black_friday_data( $configs ) );
		$this->assertSame( array(), Rop_Admin::add_black_friday_data( array() ) );
	}

	public function test_revive_configuration_extends_the_default_notice() {
		$configs = Rop_Admin::add_black_friday_data(
			array(
				'default' => array(
					'title' => 'Default sale',
					'image' => 'sale.png',
				),
			)
		);

		$this->assertArrayHasKey( ROP_PRODUCT_SLUG, $configs );
		$this->assertSame( 'sale.png', $configs[ ROP_PRODUCT_SLUG ]['image'] );
		$this->assertNotEmpty( $configs[ ROP_PRODUCT_SLUG ]['sale_url'] );
	}
}
