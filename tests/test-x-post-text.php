<?php
/**
 * ROP Test the X post text and the request sent to the Revive Social server.
 *
 * @package     ROP
 * @subpackage  Tests
 * @license     http://opensource.org/licenses/gpl-2.0.php GNU Public License
 */

/**
 * Test X post text class.
 */
class Test_RopXPostText extends WP_UnitTestCase {

	/**
	 * Invalid UTF-8 becomes "?", valid text is left as it is.
	 *
	 * @covers Rop_Twitter_Service::scrub_utf8
	 */
	public function test_invalid_utf8_is_replaced() {
		// "日本" cut in the middle of its last character.
		$this->assertSame( '日?', Rop_Twitter_Service::scrub_utf8( "日\xE6\x9C" ) );
		$this->assertSame( '日本 🎉 https://example.org', Rop_Twitter_Service::scrub_utf8( '日本 🎉 https://example.org' ) );
		$this->assertNotFalse( wp_json_encode( array( 'text' => Rop_Twitter_Service::scrub_utf8( "日\xE6\x9C" ) ) ) );
	}

	/**
	 * The server is told which plugin version sent the post.
	 *
	 * @covers Rop_Twitter_Service::rop_share_post_via_server
	 */
	public function test_the_plugin_version_is_sent_to_the_server() {
		$sent = null;
		$capture = function ( $preempt, $args, $url ) use ( &$sent ) {
			$sent = $args['body'];

			return array(
				'headers'  => array(),
				'body'     => '{}',
				'response' => array( 'code' => 200, 'message' => 'OK' ),
				'cookies'  => array(),
			);
		};
		add_filter( 'pre_http_request', $capture, 10, 3 );

		Rop_Twitter_Service::rop_share_post_via_server( 'tw', array( 'text' => 'Hello' ), 'token' );

		remove_filter( 'pre_http_request', $capture, 10 );
		$this->assertSame( ROP_LITE_VERSION, $sent['plugin_version'] );
		$this->assertSame( array( 'text' => 'Hello' ), $sent['post_data'] );
	}
}
