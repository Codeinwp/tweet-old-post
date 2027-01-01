<?php
/**
 * Tests for the hooks that let another plugin add a setting and choose the order of the queue.
 *
 * @package     ROP
 * @subpackage  Tests
 */

/**
 * Test that the hooks get the right data, and that nothing changes without them.
 */
class Test_RopExtraSettings extends WP_UnitTestCase {

	const ACCOUNT = 'telegram_s1_a1';

	/**
	 * Connect an account with five posts.
	 */
	public function set_up(): void {
		parent::set_up();
		foreach ( range( 1, 5 ) as $i ) {
			self::factory()->post->create( array( 'post_date' => gmdate( 'Y-m-d H:i:s', strtotime( '-2 months' ) ) ) );
		}
		$services = new Rop_Services_Model();
		$services->add_authenticated_service(
			array(
				'telegram_s1' => array(
					'id'                 => 's1',
					'service'            => 'telegram',
					'credentials'        => array( 'chat_id' => '@demo', 'access_token' => '1:token' ),
					'available_accounts' => array( array( 'id' => 'a1', 'service' => 'telegram', 'active' => true, 'user' => 'Demo', 'account' => '', 'img' => '' ) ),
				),
			)
		);
		$services->add_active_accounts( self::ACCOUNT );
	}

	/**
	 * Save the general settings through the dashboard API.
	 *
	 * @param array<string, mixed> $extra Data to add to the request.
	 */
	private function save( array $extra ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new WP_REST_Request( 'POST', '/tweet-old-post/v8/api' );
		$request->set_query_params( array( 'req' => 'save_general_settings' ) );
		$request->set_body( wp_json_encode( $extra + array( 'tracking' => false, 'default_interval' => 12 ) ) );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
	}

	/**
	 * The sent values go to the plugin that added the setting, and not into the general settings.
	 */
	public function test_extra_values_go_to_their_plugin(): void {
		$saved = array();
		add_action(
			'rop_save_extra_general_settings',
			static function ( $values ) use ( &$saved ) {
				$saved[] = $values;
			}
		);

		$this->save( array( 'extra_settings' => array( 'color' => 'red' ) ) );
		$this->save( array() );
		$this->save( array( 'extra_settings' => 'red' ) );

		$this->assertSame( array( array( 'color' => 'red' ) ), $saved );
		$this->assertArrayNotHasKey( 'extra_settings', ( new Rop_Settings_Model() )->get_settings() );
	}

	/**
	 * The dashboard gets the added fields, and an empty list without them.
	 */
	public function test_dashboard_gets_the_fields(): void {
		$field = array( 'id' => 'color', 'label' => 'Color', 'description' => '', 'options' => array( 'red' => 'Red' ), 'value' => 'red', 'queue_label' => 'Color: %s' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( array( array(), array( $field ) ) as $fields ) {
			// Like a real admin request: the screen comes from the hook suffix, which keeps its case.
			$GLOBALS['hook_suffix'] = 'toplevel_page_TweetOldPost';
			set_current_screen();
			$GLOBALS['wp_scripts'] = null;
			add_filter(
				'rop_extra_general_settings',
				static function () use ( $fields ) {
					return $fields;
				}
			);
			( new Rop_Admin( 'rop', '1' ) )->enqueue_scripts();
			$this->assertStringContainsString( '"extra_settings":' . wp_json_encode( $fields ), (string) wp_scripts()->get_data( 'rop-dashboard', 'data' ) );
		}
	}

	/**
	 * The queue takes the post the filter chooses, and leaves a place empty when it chooses none.
	 */
	public function test_filter_chooses_the_posts_of_the_queue(): void {
		add_filter(
			'rop_posts_query_args',
			static function ( $args ) {
				return array( 'orderby' => 'ID', 'order' => 'ASC' ) + $args;
			}
		);
		add_filter(
			'rop_queue_next_post',
			static function ( $post_id, $pool, $queued ) {
				return count( $queued ) < 3 ? min( array_diff( $pool, $queued ) ) : 0;
			},
			10,
			3
		);

		$posts = get_posts( array( 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC' ) );
		$queue = ( new Rop_Queue_Model() )->get_queue()[ self::ACCOUNT ];

		$this->assertSame( $posts, ( new Rop_Posts_Selector_Model() )->select( self::ACCOUNT ) );
		$this->assertSame( array_slice( $posts, 0, 3 ), array_merge( ...$queue ) );
		$this->assertSame( $queue, ( new Rop_Queue_Model() )->get_queue()[ self::ACCOUNT ], 'A full queue must stay as it is.' );
	}

	/**
	 * With one post left, the shared posts come back, unless a filter holds them until the last one is shared.
	 */
	public function test_restart_before_the_last_post(): void {
		$posts = ( new Rop_Posts_Selector_Model() )->select( self::ACCOUNT );
		$last  = array_pop( $posts );
		$share = static function () use ( $posts ) {
			foreach ( $posts as $post_id ) {
				( new Rop_Posts_Selector_Model() )->update_buffer( self::ACCOUNT, $post_id );
			}
		};

		$share();
		add_filter( 'rop_restart_before_last_post', '__return_false' );
		$this->assertSame( array( $last ), ( new Rop_Posts_Selector_Model() )->select( self::ACCOUNT ) );
		remove_filter( 'rop_restart_before_last_post', '__return_false' );
		$this->assertCount( 5, ( new Rop_Posts_Selector_Model() )->select( self::ACCOUNT ) );
	}

	/**
	 * Starting to share forgets the shared posts, unless a filter keeps them.
	 */
	public function test_start_forgets_the_shared_posts(): void {
		$start = function (): bool {
			$post_id = ( new Rop_Posts_Selector_Model() )->select( self::ACCOUNT )[0];
			( new Rop_Posts_Selector_Model() )->update_buffer( self::ACCOUNT, $post_id );
			$helper = new Rop_Cron_Helper();
			$helper->manage_cron( array( 'action' => 'stop' ) );
			$helper->manage_cron( array( 'action' => 'start' ) );

			return ( new Rop_Posts_Selector_Model() )->buffer_has_post_id( self::ACCOUNT, $post_id );
		};

		$this->assertFalse( $start() );
		add_filter( 'rop_keep_shared_posts', '__return_true' );
		$this->assertTrue( $start() );
	}
}
