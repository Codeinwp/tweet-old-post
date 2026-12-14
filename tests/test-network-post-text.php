<?php
/**
 * ROP Test invalid characters in LinkedIn and Bluesky posts.
 *
 * @package     ROP
 * @subpackage  Tests
 * @license     http://opensource.org/licenses/gpl-2.0.php GNU Public License
 */

require_once dirname( __FILE__ ) . '/helpers/class-setup-accounts.php';

/**
 * Test LinkedIn and Bluesky post text class.
 */
class Test_RopNetworkPostText extends WP_UnitTestCase {

	/**
	 * Connect the test account.
	 */
	public static function setUpBeforeClass(): void {
		Rop_InitAccounts::init();
	}

	/**
	 * Bodies of the posts sent to the networks.
	 *
	 * @var array
	 */
	private $sent = array();

	/**
	 * Capture outgoing requests instead of sending them.
	 */
	public function set_up() {
		parent::set_up();
		$this->sent = array();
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
	 * Record a post and answer like LinkedIn or Bluesky.
	 *
	 * @param false|array $preempt Preempt value.
	 * @param array       $args    Request arguments.
	 * @param string      $url     Request URL.
	 * @return array
	 */
	public function capture( $preempt, $args, $url ) {
		$body = wp_json_encode( array( 'status' => true ) ); // The share log.
		if ( 'https://api.linkedin.com/rest/posts' === $url ) {
			$this->sent[] = $args['body'];
			$body         = ''; // LinkedIn answers 201 with no body.
		} elseif ( false !== strpos( $url, 'com.atproto.server.createSession' ) ) {
			$body = wp_json_encode( array( 'did' => 'did:plc:test', 'accessJwt' => 'a', 'refreshJwt' => 'r', 'handle' => 'test.bsky.social' ) );
		} elseif ( false !== strpos( $url, 'com.atproto.repo.createRecord' ) ) {
			$this->sent[] = $args['body'];
			$body         = wp_json_encode( array( 'uri' => 'at://x', 'validationStatus' => 'valid' ) );
		}

		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'cookies'  => array(),
		);
	}

	/**
	 * The post details of a text post.
	 *
	 * @param string $text    The post text.
	 * @param string $service The service.
	 * @return array
	 */
	private function post( $text, $service ) {
		return array(
			'post_id'         => self::factory()->post->create(),
			'account_id'      => Rop_InitAccounts::get_account_id(),
			'post_url'        => '',
			'post_with_image' => '',
			'content'         => $text,
			'hashtags'        => '',
			'title'           => 'Title',
			'service'         => $service,
		);
	}

	/**
	 * Share a text post on LinkedIn.
	 *
	 * @param string $text The post text.
	 * @return bool
	 */
	private function share_on_linkedin( $text ) {
		return ( new Rop_Linkedin_Service() )->share(
			$this->post( $text, 'linkedin' ),
			array( 'credentials' => 'token', 'id' => '1', 'is_company' => false, 'user' => 'user' )
		);
	}

	/**
	 * Share a text post on Bluesky.
	 *
	 * @param string $text The post text.
	 * @return bool
	 */
	private function share_on_bluesky( $text ) {
		return ( new Rop_Bluesky_Service() )->share(
			$this->post( $text, 'bluesky' ),
			array( 'credentials' => array( 'identifier' => 'test.bsky.social', 'password' => 'p' ), 'user' => 'user' )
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
	 * By default LinkedIn gets nothing: json_encode would send an empty body.
	 *
	 * @covers Rop_Linkedin_Service::share
	 */
	public function test_linkedin_does_not_share_a_post_with_invalid_characters_by_default() {
		$this->remove_invalid_characters( false );

		$this->assertFalse( $this->share_on_linkedin( "日本語\xE6\x9C" ) );
		$this->assertSame( array(), $this->sent );
		$this->assertStringContainsString( '[LinkedIn] This post could not be shared', wp_json_encode( ( new Rop_Logger() )->get_logs() ) );
	}

	/**
	 * With the setting on, LinkedIn gets the text without the invalid characters.
	 *
	 * @covers Rop_Linkedin_Service::share
	 */
	public function test_linkedin_shares_the_post_without_the_invalid_characters() {
		$this->remove_invalid_characters( true );

		$this->assertTrue( $this->share_on_linkedin( "日本語\xE6\x9C" ) );
		$this->assertSame( '日本語', json_decode( $this->sent[0], true )['commentary'] );
		$this->assertStringContainsString( '[LinkedIn] Invalid characters were removed', wp_json_encode( ( new Rop_Logger() )->get_logs() ) );
	}

	/**
	 * Cleaning a hashtag string keeps the space before the first hashtag.
	 *
	 * @covers Rop_Bluesky_Service::share
	 */
	public function test_bluesky_keeps_the_space_before_cleaned_hashtags() {
		$this->remove_invalid_characters( true );
		$post             = $this->post( '日本語', 'bluesky' );
		$post['hashtags'] = " #news\xE6\x9C";

		$this->assertTrue( ( new Rop_Bluesky_Service() )->share( $post, array( 'credentials' => array( 'identifier' => 'test.bsky.social', 'password' => 'p' ), 'user' => 'user' ) ) );
		$this->assertSame( '日本語 #news', json_decode( $this->sent[0], true )['record']['text'] );
	}

	/**
	 * By default Bluesky gets nothing: the text would be sent as false or with "?".
	 *
	 * @covers Rop_Bluesky_Service::share
	 */
	public function test_bluesky_does_not_share_a_post_with_invalid_characters_by_default() {
		$this->remove_invalid_characters( false );

		$this->assertFalse( $this->share_on_bluesky( "日本語\xE6\x9C" ) );
		$this->assertSame( array(), $this->sent );
		$this->assertStringContainsString( '[Bluesky] This post could not be shared', wp_json_encode( ( new Rop_Logger() )->get_logs() ) );
	}

	/**
	 * With the setting on, Bluesky gets the text without the invalid characters.
	 *
	 * @covers Rop_Bluesky_Service::share
	 */
	public function test_bluesky_shares_the_post_without_the_invalid_characters() {
		$this->remove_invalid_characters( true );

		$this->assertTrue( $this->share_on_bluesky( "日本語\xE6\x9C" ) );
		$this->assertSame( '日本語', json_decode( $this->sent[0], true )['record']['text'] );
		$this->assertStringContainsString( '[Bluesky] Invalid characters were removed', wp_json_encode( ( new Rop_Logger() )->get_logs() ) );
	}
}
