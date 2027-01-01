<?php
/**
 * ROP Test Post format actions for PHPUnit.
 *
 * @package     ROP
 * @subpackage  Tests
 * @copyright   Copyright (c) 2017, Marius Cristea
 * @license     http://opensource.org/licenses/gpl-2.0.php GNU Public License
 * @since       3.0.0
 */

require_once dirname( __FILE__ ) . '/helpers/class-setup-accounts.php';

/**
 * Test post format related actions. class.
 */
class Test_RopPostFormat extends WP_UnitTestCase {
	static public $post_ids;

	/**
	 * Init test accounts.
	 */
	public static function setUpBeforeClass(): void {
		Rop_InitAccounts::init();
		self::$post_ids = Rop_InitAccounts::generatePosts( 10, 'post', '-2 month' );
	}

	/**
	 * Testing URL shortners
	 *
	 * @since   8.0.0
	 * @access  public
	 *
	 * @covers Rop_Url_Shortner_Abstract
	 * @covers Rop_Rvivly_Shortner
	 * @covers Rop_Bitly_Shortner
	 * @covers Rop_Googl_Shortner
	 * @covers Rop_Isgd_Shortner
	 */
	public function test_url_shortners() {
		$url = 'http://google.com/';

		// rviv.ly Test
		$rvivly = new Rop_Rvivly_Shortner();
		$rvivly->set_website( $url );
		$short_url = $rvivly->shorten_url( $url );
		$this->assertNotEquals( $url, $short_url );

		$this->assertNotFalse( filter_var( $short_url, FILTER_VALIDATE_URL ) );
		$this->assertNotEquals( $short_url, '' );

		// bit.ly Test
		$bitly = new Rop_Bitly_Shortner();
		$key   = '604a207ee7119fb60f66b1296ff0d9fa74cf8e01';
		$bitly->set_credentials( array( 'generic_access_token' => $key ) );
		$short_url = $bitly->shorten_url( $url );
		$this->assertNotEquals( $url, $short_url );

		$this->assertNotFalse( filter_var( $short_url, FILTER_VALIDATE_URL ) );
		$this->assertNotEquals( $short_url, '' );

		$this->assertNotEquals( $url, $short_url );
		$this->assertNotFalse( filter_var( $short_url, FILTER_VALIDATE_URL ) );
		$this->assertNotEquals( $short_url, '' );

		// firebase Test
		$googl = new Rop_Firebase_Shortner();
		$key   = 'AIzaSyAXI8IA7oRqnKkebPBPhxEcdwC7zXqoAvQ';
		$googl->set_credentials( array( 'key' => $key, 'domain' => 'https://somethingps.page.link' ) );
		$short_url = $googl->shorten_url( $url );

		$this->assertNotEquals( $url, $short_url );
		$this->assertNotFalse( filter_var( $short_url, FILTER_VALIDATE_URL ) );
		$this->assertNotEquals( $short_url, '' );

		// is.gd Test
		$isgd      = new Rop_Isgd_Shortner();
		$short_url = $isgd->shorten_url( $url );

		$this->assertNotFalse( filter_var( $short_url, FILTER_VALIDATE_URL ) );
		$this->assertNotEquals( $short_url, '' );

		// rebrand.ly Test. Disabled until we find a way of testing it  without tmp keys.
//		$rebrandly = new Rop_Rebrandly_Shortner();
//		$key   = '6f74a48c3e114ed9973feaa45ccdd632';
//		$rebrandly->set_credentials( array( 'key' => $key, 'domain' => '' ) );
//		$short_url = $rebrandly->shorten_url( $url );
//
//		$this->assertNotEquals( $url, $short_url );
//		$this->assertNotEquals( $short_url, '' );
	}

	/**
	 * Test url include option.
	 */
	public function test_url_include() {
		$service                  = Rop_InitAccounts::ROP_TEST_SERVICE_NAME;
		$account_id               = Rop_InitAccounts::get_account_id();
		$post_format              = new Rop_Post_Format_Model( $service );
		$post_id = self::$post_ids[ rand( 0, count( self::$post_ids ) - 1 ) ];
		$format  = new Rop_Post_Format_Helper();
		$formated_post = $format->get_formated_object( $post_id, $account_id );
		$this->assertFalse( empty( $formated_post['post_url'] ), 'By default link should be included.' );

		$new_data                 = $post_format->get_post_format( $account_id );
		$new_data['include_link'] = false;
		$post_format->add_update_post_format( $account_id, $new_data );
		$formated_post = $format->get_formated_object( $post_id, $account_id );
		$this->assertTrue( empty( $formated_post['post_url'] ), 'Link include is not working.' );

	}

	/**
	 * Test categories hashtags option.
	 */
	public function test_hashtags_from_categories() {
		$service              = Rop_InitAccounts::ROP_TEST_SERVICE_NAME;
		$account_id           = Rop_InitAccounts::get_account_id();
		$post_format          = new Rop_Post_Format_Model( $service );
		$new_data             = $post_format->get_post_format( $account_id );
		$new_data['hashtags'] = 'categories-hashtags';
		$new_data['hashtags_length'] = '30';

		$post_format->add_update_post_format( $account_id, $new_data );

		$format  = new Rop_Post_Format_Helper();
		$post_id = self::$post_ids[ rand( 0, count( self::$post_ids ) - 1 ) ];

		$formated_post = $format->get_formated_object( $post_id, $account_id );

		$this->assertFalse( empty( $formated_post['hashtags'] ), 'Tags hashtags not working' );
	}

	/**
	 * Test tags hashtags option.
	 */
	public function test_hashtags_from_tags() {
		$service              = Rop_InitAccounts::ROP_TEST_SERVICE_NAME;
		$account_id           = Rop_InitAccounts::get_account_id();
		$post_format          = new Rop_Post_Format_Model( $service );
		$new_data             = $post_format->get_post_format( $account_id );
		$new_data['hashtags'] = 'tags-hashtags';
		$new_data['hashtags_length'] = '30';
		$post_format->add_update_post_format( $account_id, $new_data );

		$format  = new Rop_Post_Format_Helper();
		$post_id = self::$post_ids[ rand( 0, count( self::$post_ids ) - 1 ) ];

		$formated_post = $format->get_formated_object( $post_id, $account_id );

		$this->assertFalse( empty( $formated_post['hashtags'] ), 'Cats hashtags not working' );
	}

	/**
	 * Test common hashtags option.
	 *
	 * Obsolete test, we're no longer including the common hashtags
	 * inside the content body, we're instead adding them in share method.
	 */

	/*
	public function test_hashtags_from_common_text() {
		$service                     = Rop_InitAccounts::ROP_TEST_SERVICE_NAME;
		$account_id                  = Rop_InitAccounts::get_account_id();
		$post_format                 = new Rop_Post_Format_Model( $service );
		$new_data                    = $post_format->get_post_format( $account_id );
		$new_data['hashtags']        = 'common-hashtags';
		$new_data['hashtags_common'] = 'testtag, anotherone';

		$post_format->add_update_post_format( $account_id, $new_data );
		$post_id = self::$post_ids[ rand( 0, count( self::$post_ids ) - 1 ) ];

		$format        = new Rop_Post_Format_Helper();
		$formated_post = $format->get_formated_object( $post_id, $account_id );

		$this->assertNotFalse( strpos( $formated_post['content'], 'testtag' ), 'Common hashtags not working' );

	}*/

	/**
	 * Testing post format
	 *
	 * @since   8.0.0
	 * @access  public
	 *
	 * @covers Rop_Model_Abstract
	 * @covers Rop_Post_Format_Model::<public>
	 */
	public function test_post_format() {
		$service         = Rop_InitAccounts::ROP_TEST_SERVICE_NAME;
		$account_id      = Rop_InitAccounts::get_account_id();
		$global_settings = new Rop_Global_Settings();
		$defaults        = $global_settings->get_default_post_format( $service );

		$post_format = new Rop_Post_Format_Model( $service );

		$this->assertEquals( $post_format->get_post_format( $account_id ), $defaults );
		$this->assertArrayHasKey( 'post_content', $defaults );
		$this->assertArrayHasKey( 'maximum_length', $defaults );
		$this->assertArrayHasKey( 'short_url_service', $defaults );
		$this->assertArrayHasKey( 'short_url', $defaults );
		$this->assertArrayHasKey( 'include_link', $defaults );

		$this->assertEquals( 'post_title', $defaults['post_content'] );
		$this->assertEquals( '240', $defaults['maximum_length'] );
		$this->assertEquals( false, $defaults['short_url'] );
		$this->assertEquals( 'rviv.ly', $defaults['short_url_service'] );
		$this->assertEquals( true, $defaults['include_link'] );
		$new_data                      = $defaults;
		$new_data['include_link']      = false;
		$new_data['maximum_length']    = 1900;
		$new_data['short_url_service'] = 'wp_short_url';

		$post_format->add_update_post_format( $account_id, $new_data );

		$this->assertEquals( $post_format->get_post_format( $account_id ), $new_data );

		$post_format->remove_post_format( $account_id );

		$this->assertEquals( $post_format->get_post_format( $account_id ), $defaults );

	}

	/**
	 * An attachment whose URL core can not build shares no image.
	 *
	 * @covers Rop_Post_Format_Helper::build_image
	 */
	public function test_build_image_returns_empty_string_without_image_url() {
		$attachment_id = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		add_filter( 'wp_get_attachment_url', '__return_false' );

		$image = ( new Rop_Post_Format_Helper() )->build_image( $attachment_id );

		remove_filter( 'wp_get_attachment_url', '__return_false' );
		$this->assertSame( '', $image );
	}

	/**
	 * Tags in any script become hashtags.
	 *
	 * @covers Rop_Post_Format_Helper::valid_hashtag_regex
	 * @covers Rop_Post_Format_Helper::clean_hashtags
	 *
	 * @dataProvider hashtag_provider
	 *
	 * @param string $tag     The tag name.
	 * @param string $hashtag The expected hashtags.
	 */
	public function test_hashtags_keep_the_letters_of_the_tag( $tag, $hashtag ) {
		$post = $this->format_post_with( array( 'hashtags' => 'tags-hashtags', 'hashtags_length' => '60' ), 'A title', array( $tag ) );

		$this->assertSame( $hashtag, $post['hashtags'] );
	}

	/**
	 * Tag names and the hashtags they should give.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function hashtag_provider() {
		return array(
			'Greek'                  => array( 'Ελλάδα', ' #Ελλάδα' ),
			'Greek with a space'     => array( 'Αρχαία Ιστορία', ' #ΑρχαίαΙστορία' ),
			'Hindi'                  => array( 'हिन्दी', ' #हिन्दी' ),
			'Tamil'                  => array( 'தமிழ்', ' #தமிழ்' ),
			'Georgian'               => array( 'საქართველო', ' #საქართველო' ),
			'Armenian'               => array( 'Հայաստան', ' #Հայաստան' ),
			'Latin with accents'     => array( 'Été', ' #Été' ),
			'Russian'                => array( 'Россия', ' #Россия' ),
			'Japanese'               => array( 'カタカナ', ' #カタカナ' ),
			'Tibetan with separator' => array( 'བོད་སྐད', ' #བོད་སྐད' ),
			'Sinhala with a joiner'  => array( "\u{0DC1}\u{0DCA}\u{200D}\u{0DBB}\u{0DD3}", " #\u{0DC1}\u{0DCA}\u{200D}\u{0DBB}\u{0DD3}" ),
			'Sinhala joined marks'   => array( "\u{0DAF}\u{200D}\u{0DCA}\u{0DB0}", " #\u{0DAF}\u{200D}\u{0DCA}\u{0DB0}" ),
			'Malayalam joiner last'  => array( "\u{0D05}\u{0D35}\u{0D28}\u{0D4D}\u{200D}", " #\u{0D05}\u{0D35}\u{0D28}\u{0D4D}\u{200D}" ),
			'joined heart emoji'     => array( "News\u{2764}\u{FE0F}\u{200D}\u{1F525}", ' #News' ),
			'emoji at the end'       => array( "News\u{2764}\u{FE0F}", ' #News' ),
			'family emoji'           => array( "News \u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}", ' #News' ),
			'digits and punctuation' => array( 'Rock & Roll 2026!', ' #RockRoll' ),
		);
	}

	/**
	 * Format a new post with the given format options.
	 *
	 * @param array<string, mixed> $options Options that replace the default ones.
	 * @param string               $title   Post title.
	 * @param list<string>         $tags    Post tags.
	 *
	 * @return array<string, mixed> The formatted post.
	 */
	private function format_post_with( $options, $title, $tags = array() ) {
		$account_id  = Rop_InitAccounts::get_account_id();
		$post_format = new Rop_Post_Format_Model( Rop_InitAccounts::ROP_TEST_SERVICE_NAME );
		$defaults    = ( new Rop_Global_Settings() )->get_default_post_format( Rop_InitAccounts::ROP_TEST_SERVICE_NAME );
		$post_format->add_update_post_format( $account_id, array_merge( $defaults, $options ) );
		$post_id = self::factory()->post->create( array( 'post_title' => $title ) );
		wp_set_post_terms( $post_id, $tags, 'post_tag' );

		return ( new Rop_Post_Format_Helper() )->get_formated_object( $post_id, $account_id );
	}

}
