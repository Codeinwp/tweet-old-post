<?php
/**
 * Themeisle SDK Support Hub placement tests.
 *
 * @package     ROP
 * @subpackage  Tests
 */

/**
 * The Help button stays on Revive's own screens.
 */
class Test_RopSupportHub extends WP_UnitTestCase {

	/**
	 * Admin page before the test.
	 *
	 * @var string|null
	 */
	private $pagenow;

	public function setUp(): void {
		parent::setUp();
		$this->pagenow = isset( $GLOBALS['pagenow'] ) ? $GLOBALS['pagenow'] : null;
	}

	public function tearDown(): void {
		$GLOBALS['pagenow'] = $this->pagenow;
		parent::tearDown();
	}

	/**
	 * The post editor loads the "Publish now" panel, which fires `themeisle_internal_page`;
	 * the Help button must not follow it there.
	 *
	 * @dataProvider post_editor_pages
	 *
	 * @param string $page Admin page file.
	 */
	public function test_help_button_is_hidden_in_the_post_editor( $page ) {
		$GLOBALS['pagenow'] = $page;

		$this->assertTrue( apply_filters( 'tweet_old_post_hide_support_hub', false ) );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function post_editor_pages() {
		return array(
			'edit post' => array( 'post.php' ),
			'new post'  => array( 'post-new.php' ),
		);
	}

	public function test_help_button_stays_on_the_revive_dashboard() {
		$GLOBALS['pagenow'] = 'admin.php';

		$this->assertFalse( apply_filters( 'tweet_old_post_hide_support_hub', false ) );
	}
}
