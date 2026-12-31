<?php
/**
 * ROP Test Logger actions for PHPUnit.
 *
 * @package     ROP
 * @subpackage  Tests
 * @copyright   Copyright (c) 2017, Marius Cristea
 * @license     http://opensource.org/licenses/gpl-2.0.php GNU Public License
 * @since       3.0.0
 */

/**
 * Test logger related actions. class.
 */
class Test_RopLogger extends WP_UnitTestCase {

	/**
	 * Testing Logger
	 *
	 * @since   8.0.0
	 * @access  public
	 *
	 * @covers Rop_Logger
	 */
	public function test_logger() {
		$log = new Rop_Logger();
		$this->assertEmpty( $log->get_logs(), 'By default logs should be empty' );

		$log->alert_error( 'test alert' );
		$this->assertNotEmpty( $log->get_logs(), 'Alert error is not saved' );
		$this->assertNonEmptyMultidimensionalArray( $log->get_logs() );

		$log->clear_user_logs();
		$this->assertEmpty( $log->get_logs(), 'Clear should clear the logs' );

		$log->alert_success( 'test success' );
		$logs       = $log->get_logs();
		$log_record = reset( $logs );
		$this->assertEquals( 1, count( $logs ), 'Alert should add a single log entry.' );
		$this->assertArrayHasKey( 'type', $log_record, 'Type key is not present in the logs' );
		$this->assertEquals( 'success', $log_record['type'], 'Type key is not present in the logs' );

	}

	/**
	 * Signing in to Facebook without choosing a Page shows a readable message.
	 *
	 * @covers Rop_Logger::translate_messages
	 */
	public function test_facebook_sign_in_without_a_page_has_a_readable_message() {
		$service = new Rop_Facebook_Service();
		$service->add_account_with_app(
			array(
				'id'    => base64_encode( maybe_serialize( '101366984080720' ) ),
				'pages' => array(),
			)
		);

		$log     = new Rop_Logger();
		$message = $log->get_logs()[0]['message'];

		$this->assertStringContainsString( 'Value is empty : pages', $message );
		$this->assertSame(
			'In order to connect with Facebook it\'s required to select at least one Page in the authentification process.',
			$log->translate_messages( $message )
		);
	}

}
