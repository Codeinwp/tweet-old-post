<?php
/**
 * Tests for the tour of a new site.
 *
 * @package ROP
 */

/**
 * Who sees the tour, where it continues and which field it points at.
 */
class Test_Rop_Dashboard_Tour extends WP_UnitTestCase {

	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		delete_option( 'rop_data' );
		delete_option( 'rop_dashboard_pointers_queued' );
	}

	/**
	 * The tour of this request.
	 *
	 * @return array|null
	 */
	private function tour() {
		return ( new Rop_Pointers() )->get_dashboard_tour();
	}

	/**
	 * Close a pointer the way the browser asks WordPress to.
	 *
	 * @param string $pointer Pointer name.
	 */
	private function dismiss( $pointer ) {
		$dismissed = (string) get_user_meta( get_current_user_id(), 'dismissed_wp_pointers', true );
		update_user_meta( get_current_user_id(), 'dismissed_wp_pointers', $dismissed . ',' . $pointer );
	}

	public function test_a_new_site_gets_three_steps_and_connecting_comes_first() {
		$this->assertSame( array( 'connect', 'interval', 'start' ), array_keys( $this->tour()['steps'] ) );
		$this->assertFalse( $this->tour()['interval_seen'] );
	}

	public function test_the_tour_goes_on_after_an_account_is_connected() {
		$this->tour();
		update_option( 'rop_data', array( 'services' => array( 'facebook_1' => array() ) ) );
		$this->assertNotNull( $this->tour() );
		$this->dismiss( 'rop-tour-interval' );
		$this->assertTrue( $this->tour()['interval_seen'] );
	}

	public function test_a_closed_tour_stays_closed() {
		$this->tour();
		$this->dismiss( 'rop-tour' );
		$this->assertNull( $this->tour() );
	}

	public function test_sites_that_saw_the_long_tour_do_not_get_this_one() {
		update_option( 'rop_dashboard_pointers_queued', 1 );
		$this->assertNull( $this->tour() );
	}

	public function test_a_site_that_is_already_set_up_gets_no_tour() {
		update_option( 'rop_data', array( 'services' => array() ) );
		$this->assertNull( $this->tour() );
	}

	/**
	 * In a process of its own, because the plan is read only with Pro's constant.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * Plan number (0 for free), new user, the tab of the second step and its text.
	 *
	 * @testWith [0, 1, "settings", "is 12 hours."]
	 *           [0, 0, "settings", "is 5 hours."]
	 *           [7, 1, "settings", "is 30 min"]
	 *           [1, 1, "settings", "is 30 min"]
	 *           [2, 1, "schedule", "Set how often each account shares."]
	 *           [3, 1, "schedule", "Set how often each account shares."]
	 */
	public function test_the_second_step_fits_the_plan( $plan, $new_user, $tab, $text ) {
		update_option( 'rop_is_new_user', $new_user );
		if ( $plan ) {
			defined( 'ROP_PRO_VERSION' ) || define( 'ROP_PRO_VERSION', '3.1.0' );
			update_option( 'tweet_old_post_pro_license_data', (object) array( 'license' => 'valid', 'price_id' => $plan ) );
		}
		$this->assertSame( $tab, $this->tour()['interval_tab'] );
		$this->assertStringContainsString( $text, $this->tour()['steps']['interval']['text'] );
	}
}
