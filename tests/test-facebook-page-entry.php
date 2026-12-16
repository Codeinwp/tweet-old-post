<?php
/**
 * ROP Test Facebook page entries for PHPUnit.
 *
 * @package    ROP
 * @subpackage Tests
 */

/**
 * Test that the add_account_fb request handles a page entry that is not a string.
 */
class Test_RopFacebookPageEntry extends WP_UnitTestCase {

	/**
	 * A page entry that is an array is rejected and nothing is stored.
	 */
	public function test_rejects_a_page_entry_that_is_not_a_string(): void {
		$request = new WP_REST_Request( 'POST', '/example' );
		$request->set_param( 'req', 'add_account_fb' );
		$request->set_body(
			wp_json_encode(
				array(
					'id'    => base64_encode( serialize( '1' ) ),
					'pages' => array( array() ),
				)
			)
		);

		$response = ( new Rop_Rest_Api() )->api( $request );

		$this->assertSame( '400', $response['code'] );
		// Read the raw option: get_authenticated_services() hides an entry without a service name.
		$data = get_option( 'rop_data', array() );
		$this->assertEmpty( isset( $data['services'] ) ? $data['services'] : array() );
	}
}
