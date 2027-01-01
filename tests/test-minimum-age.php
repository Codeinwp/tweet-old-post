<?php
/**
 * Tests of the minimum post age per post type.
 *
 * @package ROP
 */

require_once dirname( __FILE__ ) . '/helpers/class-setup-accounts.php';

/**
 * Tests of the `rop_minimum_post_age` filter.
 */
class Test_RopMinimumAge extends WP_UnitTestCase {

	/**
	 * Select posts and pages with the default minimum age of 30 days.
	 */
	public function set_up() {
		parent::set_up();
		Rop_InitAccounts::init();
		$this->save_settings( array( 'minimum_post_age' => 30 ) );
	}

	/**
	 * Save general settings, with posts and pages selected.
	 *
	 * @param array<string, mixed> $changes The settings to change.
	 */
	private function save_settings( array $changes ) {
		$settings = new Rop_Settings_Model();
		$types    = array(
			array( 'name' => 'Posts', 'value' => 'post', 'selected' => true ),
			array( 'name' => 'Pages', 'value' => 'page', 'selected' => true ),
		);
		$settings->save_settings( array_merge( $settings->get_settings(), array( 'selected_post_types' => $types ), $changes ) );
	}

	/**
	 * Create one item.
	 *
	 * @param string $type The post type.
	 * @param int    $days The age in days.
	 */
	private function item( string $type, int $days ): int {
		return self::factory()->post->create( array( 'post_type' => $type, 'post_date' => gmdate( 'Y-m-d H:i:s', strtotime( "-$days days" ) ) ) );
	}

	/**
	 * Let a plugin answer with a fixed age for pages.
	 *
	 * @param mixed $age The answer.
	 */
	private function set_page_age( $age ) {
		add_filter(
			'rop_minimum_post_age',
			static function ( $days, $post_type ) use ( $age ) {
				return 'page' === $post_type ? $age : $days;
			},
			10,
			2
		);
	}

	/**
	 * The selected posts and the posts that pass the check before sharing must be the expected ones.
	 *
	 * @param int[] $expected The IDs that can be shared.
	 * @param int[] $all      All IDs to check.
	 */
	private function assert_shareable( array $expected, array $all ) {
		$selector = new Rop_Posts_Selector_Model();
		$this->assertEqualsCanonicalizing( $expected, $selector->select( Rop_InitAccounts::get_account_id() ), 'Posts for the queue.' );
		$eligible = array_filter(
			$all,
			static function ( int $post_id ) use ( $selector ): bool {
				return $selector->is_post_eligible( $post_id, Rop_InitAccounts::get_account_id() );
			}
		);
		$this->assertSame( $expected, array_values( $eligible ), 'Posts that pass the check before sharing.' );
	}

	/**
	 * Without a filter, the setting counts for every post type and the query has no extra condition.
	 */
	public function test_setting_applies_to_every_type_without_a_filter() {
		$all = array( $this->item( 'post', 60 ), $this->item( 'page', 60 ), $this->item( 'post', 5 ), $this->item( 'page', 5 ) );
		$sql = '';
		add_filter(
			'posts_request',
			static function ( $request ) use ( &$sql ) {
				$sql = $request;
				return $request;
			}
		);
		( new Rop_Posts_Selector_Model() )->select( Rop_InitAccounts::get_account_id() );
		$this->assertStringNotContainsString( 'AND NOT', $sql );
		$this->assertStringContainsString( "post_date < '" . gmdate( 'Y-m-d', strtotime( '-30 days' ) ) . " 00:00:00'", $sql );

		$this->assert_shareable( array( $all[0], $all[1] ), $all );
	}

	/**
	 * A type with the age 0 is shared at once, and the other type still waits.
	 */
	public function test_one_type_can_be_shared_at_once() {
		$this->set_page_age( 0 );
		$all = array( $this->item( 'post', 60 ), $this->item( 'page', 60 ), $this->item( 'page', 1 ), $this->item( 'page', 0 ), $this->item( 'post', 1 ) );

		$this->assert_shareable( array_slice( $all, 0, 4 ), $all );
	}

	/**
	 * A type can also wait longer than the setting says.
	 */
	public function test_one_type_can_wait_longer() {
		$this->set_page_age( '90' );
		$all = array( $this->item( 'post', 60 ), $this->item( 'page', 120 ), $this->item( 'page', 60 ), $this->item( 'post', 1 ) );

		$this->assert_shareable( array_slice( $all, 0, 2 ), $all );
	}

	/**
	 * The maximum age still counts for both types.
	 */
	public function test_maximum_age_still_applies() {
		$this->save_settings( array( 'minimum_post_age' => 30, 'maximum_post_age' => 100 ) );
		$this->set_page_age( 0 );
		$all = array( $this->item( 'post', 60 ), $this->item( 'page', 1 ), $this->item( 'post', 120 ), $this->item( 'page', 120 ) );

		$this->assert_shareable( array_slice( $all, 0, 2 ), $all );
	}

	/**
	 * Young posts of one type do not use up the places of the other.
	 */
	public function test_young_posts_do_not_fill_the_pool() {
		$this->set_page_age( 0 );
		add_filter(
			'rop_quantity_of_posts',
			static function () {
				return 2;
			}
		);
		$all = array( $this->item( 'post', 60 ), $this->item( 'page', 10 ), $this->item( 'post', 1 ), $this->item( 'post', 2 ), $this->item( 'post', 3 ) );

		$this->assert_shareable( array_slice( $all, 0, 2 ), $all );
	}

	/**
	 * An answer that is not a number is ignored, and a negative one counts as 0.
	 *
	 * @dataProvider unusual_ages
	 *
	 * @param mixed $age      The answer.
	 * @param bool  $at_once Whether a new page can be shared.
	 */
	public function test_unusual_answers( $age, bool $at_once ) {
		$this->set_page_age( $age );
		add_filter(
			'rop_minimum_post_age',
			static function ( $days, $post_type ) {
				return 'post' === $post_type ? 10 : $days;
			},
			10,
			2
		);
		$all = array( $this->item( 'post', 20 ), $this->item( 'page', 60 ), $this->item( 'page', 0 ), $this->item( 'post', 1 ) );

		$this->assert_shareable( array_slice( $all, 0, $at_once ? 3 : 2 ), $all );
	}

	/**
	 * An age of thousands of years only keeps the posts of its own type back.
	 */
	public function test_huge_age_does_not_empty_the_pool() {
		$this->set_page_age( 1000000 );
		$all = array( $this->item( 'post', 60 ), $this->item( 'page', 60 ) );

		$this->assert_shareable( array( $all[0] ), $all );
	}

	/**
	 * The lowest age stays a condition of the query, for sites where a plugin switches the filters of queries off.
	 */
	public function test_lowest_age_counts_without_query_filters() {
		$this->set_page_age( 10 );
		add_action(
			'pre_get_posts',
			static function ( WP_Query $query ) {
				$query->set( 'suppress_filters', true );
			}
		);
		$this->item( 'page', 5 );
		$expected = $this->item( 'page', 20 );

		$this->assertSame( array( $expected ), ( new Rop_Posts_Selector_Model() )->select( Rop_InitAccounts::get_account_id() ) );
	}

	/**
	 * A negative age that was saved earlier keeps its meaning while no plugin changes it.
	 */
	public function test_saved_negative_age_is_kept() {
		$this->save_settings( array( 'minimum_post_age' => -5 ) );
		$this->assertSame( -5, ( new Rop_Settings_Model() )->get_minimum_post_age() );
		$all = array( $this->item( 'post', 1 ), $this->item( 'post', -7 ) );
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $all[1] ) );
		clean_post_cache( $all[1] );

		$this->assert_shareable( array( $all[0] ), $all );
	}

	/**
	 * Unusual answers of the filter.
	 *
	 * @return array<string, array{mixed, bool}>
	 */
	public static function unusual_ages(): array {
		return array(
			'nothing'  => array( null, false ),
			'text'     => array( 'soon', false ),
			'list'     => array( array( 0 ), false ),
			'negative' => array( -5, true ),
			'half a day' => array( 0.5, false ),
		);
	}
}
