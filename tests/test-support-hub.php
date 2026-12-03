<?php
/**
 * Themeisle SDK internal-page marking tests.
 *
 * The SDK shows its Help button on every screen a product marks with
 * `themeisle_internal_page`, so Revive must mark only its own pages.
 *
 * @package     ROP
 * @subpackage  Tests
 */

/**
 * Revive marks only its own admin pages as internal.
 */
class Test_RopSupportHub extends WP_UnitTestCase {

	/**
	 * Page slugs Revive marked as internal during the test.
	 *
	 * @var string[]
	 */
	private $marked = array();

	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( 1 );
		$GLOBALS['post'] = self::factory()->post->create_and_get();
		// Real admin requests register the menu before scripts are enqueued.
		( new Rop_Admin( 'rop', ROP_LITE_VERSION ) )->menu_pages();
		add_action( 'themeisle_internal_page', array( $this, 'record' ), 10, 2 );
	}

	public function tearDown(): void {
		remove_action( 'themeisle_internal_page', array( $this, 'record' ), 10 );
		unset( $GLOBALS['post'], $GLOBALS['hook_suffix'] );
		set_current_screen( 'front' );
		parent::tearDown();
	}

	/**
	 * Record an internal-page mark for Revive.
	 *
	 * @param string $product Product slug.
	 * @param string $page    Page slug.
	 */
	public function record( $product, $page ) {
		if ( ROP_PRODUCT_SLUG === $product ) {
			$this->marked[] = $page;
		}
	}

	/**
	 * Save the post types whose editors load the "Publish now" panel.
	 *
	 * @param string ...$values Post type values.
	 */
	private function select_post_types( ...$values ) {
		( new Rop_Settings_Model() )->save_settings(
			array(
				'selected_post_types' => array_map(
					function ( $value ) {
						return array(
							'name'  => $value,
							'value' => $value,
						);
					},
					$values
				),
			)
		);
	}

	/**
	 * Load Revive's admin scripts on a screen.
	 *
	 * @param string $screen_id Screen ID.
	 */
	private function enqueue_on( $screen_id ) {
		// Like a real admin request: the screen comes from the hook suffix, which keeps its case.
		$GLOBALS['hook_suffix'] = $screen_id;
		set_current_screen();
		( new Rop_Admin( 'rop', ROP_LITE_VERSION ) )->enqueue_scripts();
	}

	public function test_post_editor_is_not_marked_internal() {
		$this->enqueue_on( 'post' );

		$this->assertTrue( wp_script_is( 'rop-publish_now', 'enqueued' ), 'The Publish now panel still loads.' );
		$this->assertSame( array(), $this->marked );
	}

	public function test_core_screen_saved_as_a_post_type_is_not_marked_internal() {
		$this->select_post_types( 'dashboard' );

		$this->enqueue_on( 'dashboard' );

		$this->assertSame( array(), $this->marked );
	}

	public function test_post_type_named_like_a_revive_page_is_not_marked_internal() {
		register_post_type( 'rop_content_filters', array( 'public' => true ) );

		$this->enqueue_on( 'rop_content_filters' );

		$this->assertSame( array(), $this->marked );
	}

	public function test_revive_dashboard_is_marked_internal() {
		// A saved post type equal to the dashboard screen ID must not unmark it.
		$this->select_post_types( 'post', 'toplevel_page_TweetOldPost' );

		$this->enqueue_on( 'toplevel_page_TweetOldPost' );

		$this->assertSame( array( 'dashboard' ), $this->marked );
	}

	public function test_exclude_posts_page_is_marked_internal() {
		$this->enqueue_on( get_plugin_page_hookname( 'rop_content_filters', 'TweetOldPost' ) );

		$this->assertSame( array( 'dashboard' ), $this->marked );
	}
}
