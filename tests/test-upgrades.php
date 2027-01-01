<?php
/**
 * Tests for the plan that each locked feature names.
 *
 * @package ROP
 */

/**
 * The named plan is the lowest one that unlocks the feature.
 */
class Test_Rop_Upgrades extends WP_UnitTestCase {

	/**
	 * The plan that each locked place names.
	 *
	 * @return array<string, string>
	 */
	private function plans() {
		return wp_list_pluck( ( new Rop_Global_Settings() )->get_upgrades()['places'], 'plan' );
	}

	public function test_free_names_starter_or_business() {
		$plans = $this->plans();
		ksort( $plans );
		$business = array( 'custom-schedule', 'network-gmb', 'network-instagram', 'network-telegram', 'queue' );
		$this->assertSame( $business, array_keys( $plans, 'Business', true ) );
		foreach ( array( 'network-facebook', 'network-twitter', 'network-linkedin', 'network-webhook', 'maximum-post-age', 'sidebar' ) as $place ) {
			$this->assertSame( 'Starter', $plans[ $place ], $place );
		}
		$this->assertSame( 'Free', ( new Rop_Global_Settings() )->get_upgrades()['plan'] );
	}

	public function test_links_name_the_place_and_the_plan() {
		$places = ( new Rop_Global_Settings() )->get_upgrades()['places'];
		wp_parse_str( wp_parse_url( $places['network-telegram']['link'], PHP_URL_QUERY ), $query );
		$this->assertSame( array( 'wpadmin', 'network-telegram', 'business' ), array( $query['utm_source'], $query['utm_medium'], $query['utm_campaign'] ) );
		$this->assertStringStartsWith( strtok( Rop_I18n::UPSELL_LINK, '?' ), $places['queue']['link'] );
	}

	public function test_every_place_on_a_screen_is_in_the_list() {
		$used = array();
		$root = dirname( __DIR__ );
		foreach ( array_merge( glob( $root . '/vue/src/vue-elements/{,*/}*.vue', GLOB_BRACE ), glob( $root . '/src/{,*/}*.js', GLOB_BRACE ) ) as $file ) {
			preg_match_all( '/\splace="([^"]+)"/', file_get_contents( $file ), $matches );
			$used = array_merge( $used, $matches[1] );
		}
		// The other places are the sign-in window, the banner, the account row, a tooltip and the classic editor.
		$elsewhere = preg_grep( '/^(network-.*|accounts|sidebar|exclude-posts|facebook-groups)$/', array_keys( $this->plans() ), PREG_GREP_INVERT );
		$this->assertEqualsCanonicalizing( $elsewhere, array_intersect( array_unique( $used ), $elsewhere ), 'Every locked place has its line.' );
		$this->assertSame( array(), array_diff( $used, array_keys( $this->plans() ) ) );
	}

	/**
	 * In a process of its own, because the plan is read only with Pro's constant.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider licenses
	 *
	 * @param int                   $price_id The plan number.
	 * @param string                $created  When the licence was bought.
	 * @param list<string>          $expected The places that need Business.
	 */
	public function test_a_licence_names_only_what_it_lacks( $price_id, $created, $expected ) {
		define( 'ROP_PRO_VERSION', '3.3.9' );
		update_option(
			'tweet_old_post_pro_license_data',
			(object) array(
				'license'    => 'valid',
				'price_id'   => $price_id,
				'created_at' => $created,
			)
		);
		$this->assertEquals( array_fill_keys( $expected, 'Business' ), $this->plans() );
		$this->assertSame( $expected ? 'Starter' : '', ( new Rop_Global_Settings() )->get_upgrades()['plan'] );
	}

	/**
	 * Licences and what they lack.
	 *
	 * @return array<string, array{int, string, list<string>}>
	 */
	public function licenses() {
		return array(
			'Starter'                     => array( 1, '2025-01-01 10:00:00', array( 'custom-schedule', 'queue', 'sidebar', 'network-telegram', 'network-gmb', 'network-instagram' ) ),
			'Starter before the new plan' => array( 1, '2024-07-21 10:00:00', array( 'custom-schedule', 'queue', 'sidebar', 'network-telegram' ) ),
			'older Starter'               => array( 7, '2025-01-01 10:00:00', array( 'custom-schedule', 'queue', 'sidebar', 'account-filters' ) ),
			'Business'                    => array( 2, '2025-01-01 10:00:00', array() ),
			'Marketer'                    => array( 3, '2025-01-01 10:00:00', array() ),
		);
	}
}
