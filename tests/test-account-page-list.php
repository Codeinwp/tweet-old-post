<?php
/**
 * ROP Test the page list of VK, Google My Business and Tumblr accounts for PHPUnit.
 *
 * @package    ROP
 * @subpackage Tests
 */

/**
 * Test that an account is added only when its page list holds complete pages.
 */
class Test_RopAccountPageList extends WP_UnitTestCase {

	/**
	 * A page with every key the services read.
	 *
	 * @return array<string, mixed>
	 */
	private static function page(): array {
		return array(
			'id'            => '1',
			'img'           => '',
			'account'       => 'Page',
			'user'          => 'Page',
			'is_company'    => false,
			'access_token'  => 'token',
			'created'       => 1,
			'expires_in'    => 1,
			'refresh_token' => 'refresh',
			'credentials'   => array(
				'oauth_token'        => 'token',
				'oauth_token_secret' => 'secret',
				'consumer_key'       => 'key',
				'consumer_secret'    => 'secret',
			),
		);
	}

	/**
	 * Send an add account request.
	 *
	 * @param string               $route The REST API method that adds the account.
	 * @param array<string, mixed> $body  The request body.
	 */
	private function add_account( string $route, array $body ): void {
		$request = new WP_REST_Request( 'POST', '/example' );
		$request->set_param( 'req', $route );
		$request->set_body( wp_json_encode( $body ) );
		( new Rop_Rest_Api() )->api( $request );
	}

	/**
	 * Page lists that are not usable, for each service.
	 *
	 * @return array<string, array{string, array<string, mixed>}>
	 */
	public function unusable_page_lists(): array {
		$id         = base64_encode( serialize( '1' ) );
		$no_img     = self::page();
		$no_secret  = self::page();
		unset( $no_img['img'], $no_secret['credentials']['consumer_secret'] );

		$cases = array();
		foreach ( array( 'add_account_vk', 'add_account_gmb', 'add_account_tumblr' ) as $route ) {
			$cases[ $route . ' empty list' ]       = array( $route, array( 'id' => $id, 'pages' => base64_encode( serialize( array() ) ) ) );
			$cases[ $route . ' no pages' ]         = array( $route, array( 'id' => $id ) );
			$cases[ $route . ' page not array' ]   = array( $route, array( 'id' => $id, 'pages' => base64_encode( serialize( array( 'page' ) ) ) ) );
			$cases[ $route . ' page without img' ] = array( $route, array( 'id' => $id, 'pages' => base64_encode( serialize( array( $no_img ) ) ) ) );
		}
		$array_user         = self::page();
		$array_user['user'] = array( 'Page' );
		$cases['add_account_tumblr user not a string']           = array( 'add_account_tumblr', array( 'id' => $id, 'pages' => base64_encode( serialize( array( $array_user ) ) ) ) );
		$cases['add_account_tumblr credentials without secret'] = array( 'add_account_tumblr', array( 'id' => $id, 'pages' => base64_encode( serialize( array( $no_secret ) ) ) ) );

		return $cases;
	}

	/**
	 * An empty, missing or incomplete page list is rejected and nothing is stored.
	 *
	 * @dataProvider unusable_page_lists
	 *
	 * @param string               $route The REST API method that adds the account.
	 * @param array<string, mixed> $body  The request body.
	 */
	public function test_rejects_an_unusable_page_list( string $route, array $body ): void {
		$this->add_account( $route, $body );

		// Read the raw option: get_authenticated_services() hides an entry without a service name.
		$data = get_option( 'rop_data', array() );
		$this->assertEmpty( isset( $data['services'] ) ? $data['services'] : array() );
	}

	/**
	 * The services that read a page list.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function services(): array {
		return array(
			'vk'     => array( 'add_account_vk', 'vk_1' ),
			'gmb'    => array( 'add_account_gmb', 'gmb_1' ),
			'tumblr' => array( 'add_account_tumblr', 'tumblr_1' ),
		);
	}

	/**
	 * A complete page list is stored.
	 *
	 * @dataProvider services
	 *
	 * @param string $route       The REST API method that adds the account.
	 * @param string $service_key The key of the stored service.
	 */
	public function test_stores_a_complete_page_list( string $route, string $service_key ): void {
		$this->add_account(
			$route,
			array(
				'id'    => base64_encode( serialize( '1' ) ),
				'pages' => base64_encode( serialize( array( self::page() ) ) ),
			)
		);

		$services = ( new Rop_Services_Model() )->get_authenticated_services();
		$this->assertArrayHasKey( $service_key, $services );
		$this->assertCount( 1, $services[ $service_key ]['available_accounts'] );
	}
}
