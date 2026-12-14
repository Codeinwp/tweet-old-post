<?php
/**
 * ROP Test the X post text and the request sent to the Revive Social server.
 *
 * @package     ROP
 * @subpackage  Tests
 * @license     http://opensource.org/licenses/gpl-2.0.php GNU Public License
 */

require_once dirname( __FILE__ ) . '/helpers/class-setup-accounts.php';

/**
 * Test X post text class.
 */
class Test_RopXPostText extends WP_UnitTestCase {

	/**
	 * Connect the test X account.
	 */
	public static function setUpBeforeClass(): void {
		Rop_InitAccounts::init();
	}

	/**
	 * Bodies sent to the Revive Social server.
	 *
	 * @var array
	 */
	private $sent = array();

	/**
	 * Whether the Revive Social server answers with an error.
	 *
	 * @var bool
	 */
	private $x_fails = false;

	/**
	 * Capture outgoing requests instead of sending them.
	 */
	public function set_up() {
		parent::set_up();
		$this->sent    = array();
		$this->x_fails = false;
		add_filter( 'rop_dont_work_on_staging', '__return_false' );
		add_filter( 'pre_http_request', array( $this, 'capture' ), 10, 3 );
	}

	/**
	 * Remove the filters.
	 */
	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'capture' ), 10 );
		remove_filter( 'rop_dont_work_on_staging', '__return_false' );
		parent::tear_down();
	}

	/**
	 * Record a post to X and answer like the Revive Social server.
	 *
	 * @param false|array $preempt Preempt value.
	 * @param array       $args    Request arguments.
	 * @param string      $url     Request URL.
	 * @return array
	 */
	public function capture( $preempt, $args, $url ) {
		$body = array( 'status' => true ); // The share log.
		if ( ROP_POST_ON_X_API === $url ) {
			$this->sent[] = $args['body'];
			$body         = $this->x_fails
				? array( 'server' => array( 'code' => 'internal_error', 'message' => 'There are some problems with connection to X API.' ) )
				: array( 'api_headers' => array(), 'api_body' => array( 'data' => array( 'id' => '1' ) ) );
		}

		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( $body ),
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'cookies'  => array(),
		);
	}

	/**
	 * Share a text post through the Revive Social server.
	 *
	 * @param string $text        The post text.
	 * @param array  $credentials The account credentials: Revive Social server by default.
	 * @param string $url         The post URL.
	 * @return bool
	 */
	private function share( $text, $credentials = array( 'rop_auth_token' => 'token' ), $url = '' ) {
		$service = new Rop_Twitter_Service();
		$service->set_credentials( $credentials );

		return $service->share(
			array(
				'post_id'         => self::factory()->post->create(),
				'account_id'      => Rop_InitAccounts::get_account_id(),
				'post_url'        => $url,
				'post_with_image' => '',
				'content'         => $text,
				'hashtags'        => '',
				'title'           => 'Title',
				'service'         => 'twitter',
			),
			array( 'user' => 'user' )
		);
	}

	/**
	 * Change the remove setting.
	 *
	 * @param bool $remove Whether to remove invalid characters.
	 */
	private function remove_invalid_characters( $remove ) {
		$settings = new Rop_Settings_Model();
		$data     = $settings->get_settings();
		$data['remove_invalid_characters'] = $remove;
		$settings->save_settings( $data );
	}

	/**
	 * Only the invalid bytes are removed, without mbstring.
	 *
	 * @covers Rop_Services_Abstract::remove_invalid_utf8
	 */
	public function test_invalid_bytes_are_removed() {
		// "日本" cut in the middle of its last character, a stray byte, an overlong "/".
		$this->assertSame( '日', Rop_Services_Abstract::remove_invalid_utf8( "日\xE6\x9C" ) );
		$this->assertSame( 'ab/', Rop_Services_Abstract::remove_invalid_utf8( "a\xFFb/\xC0\xAF" ) );
		$this->assertSame( "日本 🎉\nok", Rop_Services_Abstract::remove_invalid_utf8( "日本 🎉\nok" ) );
		$this->assertFalse( Rop_Services_Abstract::is_valid_utf8( "日\xE6\x9C" ) );
		$this->assertTrue( Rop_Services_Abstract::is_valid_utf8( '日本 🎉' ) );
	}

	/**
	 * By default a post with invalid characters is not shared, and the log says why.
	 *
	 * @covers Rop_Twitter_Service::share
	 */
	public function test_by_default_a_post_with_invalid_characters_is_not_shared() {
		$this->remove_invalid_characters( false );

		$this->assertFalse( $this->share( "日本語のテキスト\xE6\x9C" ) );
		$this->assertSame( array(), $this->sent );

		$logs = wp_json_encode( ( new Rop_Logger() )->get_logs() );
		$this->assertStringContainsString( '[X (Twitter)] This post could not be shared', $logs );
	}

	/**
	 * With the setting on, the invalid characters are removed and the post is shared.
	 *
	 * @covers Rop_Twitter_Service::share
	 */
	public function test_with_the_setting_the_invalid_characters_are_removed() {
		$this->remove_invalid_characters( true );

		$this->assertTrue( $this->share( "日本語のテキスト\xE6\x9C" ) );
		$this->assertSame( '日本語のテキスト', $this->sent[0]['post_data']['text'] );

		$logs = wp_json_encode( ( new Rop_Logger() )->get_logs() );
		$this->assertStringContainsString( '[X (Twitter)] Invalid characters were removed', $logs );
	}

	/**
	 * Repaired posts whose send keeps failing still raise the "Status: Error" alert:
	 * the removal notice is only logged for a post that was shared.
	 *
	 * @covers Rop_Twitter_Service::share
	 */
	public function test_repaired_posts_that_fail_still_raise_the_error_alert() {
		$this->remove_invalid_characters( true );
		$this->x_fails = true;
		( new Rop_Logger() )->clear_user_logs();

		for ( $i = 0; $i < ROP_STATUS_ALERT; $i++ ) {
			$this->assertFalse( $this->share( "日本語\xE6\x9C" ) );
		}

		$this->assertTrue( ( new Rop_Logger() )->is_status_error_necessary() );
	}

	/**
	 * With the setting on, a post made only of invalid characters is not shared.
	 *
	 * @covers Rop_Twitter_Service::share
	 */
	public function test_a_post_that_is_empty_after_removal_is_not_shared() {
		$this->remove_invalid_characters( true );

		$this->assertFalse( $this->share( "\xE6\x9C" ) );
		$this->assertSame( array(), $this->sent );

		$logs = wp_json_encode( ( new Rop_Logger() )->get_logs() );
		$this->assertStringContainsString( 'Post data for share empty', $logs );
	}

	/**
	 * With own API keys, a first comment with invalid characters stops the share
	 * before anything is posted, so the post never goes out without its comment.
	 *
	 * @covers Rop_Twitter_Service::share
	 */
	public function test_a_first_comment_with_invalid_characters_is_checked_too() {
		$this->remove_invalid_characters( false );
		$model  = new Rop_Post_Format_Model( 'twitter' );
		$format = $model->get_post_format( Rop_InitAccounts::get_account_id() );
		$model->add_update_post_format(
			Rop_InitAccounts::get_account_id(),
			array_merge( $format, array( 'share_link_in_comment' => true, 'share_link_text' => 'Read more: {link}' ) )
		);

		// A link with a broken byte, as a URL shortener could return it.
		$this->assertFalse( $this->share( 'Valid text', array( 'oauth_token' => 'a', 'oauth_token_secret' => 'b' ), "https://example.org/\xE6\x9C" ) );

		$logs = wp_json_encode( ( new Rop_Logger() )->get_logs() );
		$this->assertStringContainsString( '[X (Twitter)] This post could not be shared', $logs );
	}

	/**
	 * A valid post is shared unchanged, with the plugin version.
	 *
	 * @covers Rop_Twitter_Service::share
	 */
	public function test_a_valid_post_is_shared_unchanged_with_the_plugin_version() {
		$this->assertTrue( $this->share( '日本 🎉' ) );
		$this->assertSame( '日本 🎉', $this->sent[0]['post_data']['text'] );
		$this->assertSame( ROP_LITE_VERSION, $this->sent[0]['plugin_version'] );
	}
}
