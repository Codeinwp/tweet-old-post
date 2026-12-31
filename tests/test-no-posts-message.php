<?php
/**
 * Test the log entry written when an account has no posts to share.
 *
 * @package     ROP
 * @subpackage  Tests
 */

require_once __DIR__ . '/helpers/class-setup-accounts.php';

/**
 * Class Test_RopNoPostsMessage
 */
class Test_RopNoPostsMessage extends WP_UnitTestCase {

	/**
	 * Test that the entry only advises changes the user can make.
	 *
	 * Runs in a separate process because the Pro case defines a constant.
	 *
	 * @dataProvider provide_plans
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @param int    $price_id         The Pro plan, 0 for the free version.
	 * @param int    $maximum_post_age The maximum post age setting.
	 * @param string $expected         Text the entry must contain.
	 * @param string $unexpected       Text the entry must not contain.
	 *
	 * @covers Rop_Queue_Model::get_queue
	 */
	public function test_message_matches_the_plan( $price_id, $maximum_post_age, $expected, $unexpected ) {
		if ( $price_id > 0 ) {
			define( 'ROP_PRO_VERSION', '3.1.0' );
			update_option(
				'tweet_old_post_pro_license_data',
				(object) array(
					'license'  => 'valid',
					'price_id' => $price_id,
				)
			);
		}
		Rop_InitAccounts::init();
		$settings                          = new Rop_Settings_Model();
		$settings_data                     = $settings->get_settings();
		$settings_data['maximum_post_age'] = $maximum_post_age;
		$settings->save_settings( $settings_data );

		( new Rop_Queue_Model() )->get_queue();

		$messages = implode( "\n", wp_list_pluck( ( new Rop_Logger() )->get_logs(), 'message' ) );
		$this->assertStringContainsString( 'No posts are available to share', $messages );
		$this->assertStringContainsString( $expected, $messages );
		$this->assertStringNotContainsString( $unexpected, $messages );
	}

	/**
	 * @return array<string, array{int, int, string, string}>
	 */
	public function provide_plans() {
		return array(
			'free'                 => array( 0, 365, 'only shares posts from the last 365 days', 'minimum and maximum post age' ),
			'pro'                  => array( 1, 365, 'minimum and maximum post age', 'free version' ),
			'free without a limit' => array( 0, 0, 'minimum and maximum post age', 'free version' ),
		);
	}
}
