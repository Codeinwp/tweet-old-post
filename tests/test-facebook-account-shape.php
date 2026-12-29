<?php
/**
 * ROP Test the Facebook account payload shape for PHPUnit.
 *
 * @package    ROP
 * @subpackage Tests
 */

/**
 * Test that a Facebook account is added only with a usable id and complete pages.
 */
class Test_RopFacebookAccountShape extends WP_UnitTestCase {

	/**
	 * A page with every key the Facebook service reads.
	 *
	 * @return array<string, mixed>
	 */
	private static function page(): array {
		return array(
			'id'           => '1',
			'name'         => 'Page',
			'email'        => 'page@example.com',
			'img'          => '',
			'access_token' => 'token',
		);
	}

	/**
	 * Send an add_account_fb request.
	 *
	 * @param mixed                     $id    The decoded account id.
	 * @param list<array<string, mixed>> $pages The decoded pages.
	 * @return mixed The API response.
	 */
	private function add_account( $id, array $pages ) {
		$request = new WP_REST_Request( 'POST', '/example' );
		$request->set_param( 'req', 'add_account_fb' );
		$request->set_body(
			wp_json_encode(
				array(
					'id'    => base64_encode( serialize( $id ) ),
					'pages' => array_map(
						static function ( $page ) {
							return base64_encode( serialize( $page ) );
						},
						$pages
					),
				)
			)
		);
		return ( new Rop_Rest_Api() )->api( $request );
	}

	/**
	 * Payloads that can not give a usable account.
	 *
	 * @return array<string, array{mixed, list<array<string, mixed>>}>
	 */
	public function unusable_payloads(): array {
		$cases = array(
			'null id'         => array( null, array( self::page() ) ),
			'empty string id' => array( '', array( self::page() ) ),
			'array id'        => array( array( 'x' ), array( self::page() ) ),
			'true id'         => array( true, array( self::page() ) ),
		);
		foreach ( array( 'id', 'email', 'img', 'access_token' ) as $key ) {
			$page = self::page();
			unset( $page[ $key ] );
			$cases[ 'page without ' . $key ] = array( '1', array( $page ) );
		}
		foreach ( array( 'null' => null, 'empty string' => '', 'an array' => array( 'x' ) ) as $label => $page_id ) {
			$page                              = self::page();
			$page['id']                        = $page_id;
			$cases[ 'page id is ' . $label ] = array( '1', array( $page ) );
		}

		return $cases;
	}

	/**
	 * A payload with an unusable id or an incomplete page is rejected and nothing is stored.
	 *
	 * @dataProvider unusable_payloads
	 *
	 * @param mixed                      $id    The decoded account id.
	 * @param list<array<string, mixed>> $pages The decoded pages.
	 */
	public function test_rejects_an_unusable_payload( $id, array $pages ): void {
		$response = $this->add_account( $id, $pages );

		$this->assertSame( '400', $response['code'] );
		// The sign-in flow shows an error only when success is false.
		$this->assertSame( array( 'success' => false ), $response['data'] );
		// Read the raw option: get_authenticated_services() hides an entry without a service name.
		$data = get_option( 'rop_data', array() );
		$this->assertEmpty( isset( $data['services'] ) ? $data['services'] : array() );
	}

	/**
	 * Ids the auth app can send.
	 *
	 * @return array<string, array{int|string, string}>
	 */
	public function usable_ids(): array {
		return array(
			'string id'  => array( '123', 'facebook_123' ),
			'integer id' => array( 123, 'facebook_123' ),
		);
	}

	/**
	 * A payload with a usable id and complete pages is stored.
	 *
	 * @dataProvider usable_ids
	 *
	 * @param int|string $id          The decoded account id.
	 * @param string     $service_key The key of the stored service.
	 */
	public function test_stores_a_complete_payload( $id, string $service_key ): void {
		$this->add_account( $id, array( self::page() ) );

		$services = ( new Rop_Services_Model() )->get_authenticated_services();
		$this->assertArrayHasKey( $service_key, $services );
		$this->assertCount( 1, $services[ $service_key ]['available_accounts'] );
	}
}
