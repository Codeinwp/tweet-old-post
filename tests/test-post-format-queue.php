<?php
/**
 * ROP Test sharing queue after post format changes for PHPUnit.
 *
 * @package     ROP
 * @subpackage  Tests
 * @license     http://opensource.org/licenses/gpl-2.0.php GNU Public License
 */

/**
 * Tests that queued posts follow the account's saved post format filters.
 *
 * Per-account filters need a Pro plan, so each test defines ROP_PRO_VERSION in its own process.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Test_RopPostFormatQueue extends WP_UnitTestCase {

	/**
	 * The account whose post format changes.
	 */
	const ACCOUNT = 'twitter_1_2';

	/**
	 * An account whose post format is left alone.
	 */
	const OTHER_ACCOUNT = 'twitter_1_3';

	/**
	 * Category the account gets restricted to.
	 *
	 * @var int
	 */
	private $category;

	/**
	 * Posts inside that category, fewer than the queue has slots.
	 *
	 * @var list<int>
	 */
	private $category_posts;

	/**
	 * Set up two accounts on a Pro plan, and posts inside and outside the category.
	 */
	public function setUp(): void {
		parent::setUp();

		define( 'ROP_PRO_VERSION', '3.1.0' );
		update_option(
			'tweet_old_post_pro_license_data',
			(object) array(
				'license'  => 'valid',
				'price_id' => 2,
			)
		);
		$account = array(
			'service' => 'twitter',
			'user'    => '@roptest',
			'active'  => true,
		);
		update_option(
			'rop_data',
			array(
				'services'        => array(
					'twitter_1' => array(
						'id'                 => '1',
						'service'            => 'twitter',
						'credentials'        => array(),
						'available_accounts' => array(
							array( 'id' => '2' ) + $account,
							array( 'id' => '3' ) + $account,
						),
					),
				),
				'active_accounts' => array(
					self::ACCOUNT       => $account,
					self::OTHER_ACCOUNT => $account,
				),
			)
		);

		$date                 = gmdate( 'Y-m-d H:i:s', strtotime( '-2 months' ) );
		$this->category       = self::factory()->category->create();
		$this->category_posts = self::factory()->post->create_many(
			3,
			array(
				'post_date'     => $date,
				'post_category' => array( $this->category ),
			)
		);
		self::factory()->post->create_many( 12, array( 'post_date' => $date ) );
	}

	/**
	 * Posts queued before the category filter was narrowed are not shared.
	 */
	public function test_narrowed_category_filter_replaces_queued_posts(): void {
		$this->assertNotEmpty( $this->queued_outside_category(), 'The unfiltered queue should hold posts outside the category.' );

		$this->restrict_account_to_category();

		$this->assertNotEmpty( $this->queued_posts( self::ACCOUNT ) );
		$this->assertSame( array(), $this->queued_outside_category() );

		$shared = $this->run_due_share();
		$this->assertCount( 1, $shared );
		$this->assertContains( $shared[0], $this->category_posts );
	}

	/**
	 * Resetting the post format lifts the filter from the queued posts too.
	 */
	public function test_reset_post_format_replaces_queued_posts(): void {
		$this->restrict_account_to_category();
		$this->assertSame( array(), $this->queued_outside_category() );
		$filtered = $this->queued_posts( self::ACCOUNT );
		$this->assertNotEmpty( $filtered );

		( new Rop_Post_Format_Model() )->remove_post_format( self::ACCOUNT );

		$stored = get_option( 'rop_queue' );
		$this->assertSame( array(), $stored['queue'][ self::ACCOUNT ], 'The filtered selection should be dropped.' );
		$this->assertNotEmpty( $this->queued_outside_category() );
	}

	/**
	 * Saving one account's post format keeps the other accounts' queued posts.
	 */
	public function test_saving_post_format_keeps_other_account_queue(): void {
		$before = $this->queued_posts( self::OTHER_ACCOUNT );
		$this->assertNotEmpty( $before );

		$this->restrict_account_to_category();

		$this->assertSame( $before, $this->queued_posts( self::OTHER_ACCOUNT ) );
	}

	/**
	 * Save a post format that only allows the test category.
	 */
	private function restrict_account_to_category(): void {
		( new Rop_Post_Format_Model( 'twitter' ) )->add_update_post_format(
			self::ACCOUNT,
			array(
				'taxonomy_filter'    => array(
					array(
						'value' => $this->category,
						'tax'   => 'category',
					),
				),
				'exclude_taxonomies' => false,
			)
		);
	}

	/**
	 * Posts the refreshed queue holds for an account, in share order.
	 *
	 * @param string $account_id The account ID.
	 *
	 * @return list<int>
	 */
	private function queued_posts( string $account_id ): array {
		$queue = ( new Rop_Queue_Model() )->build_queue();

		return array_merge( ...array_column( $queue[ $account_id ], 'posts' ) );
	}

	/**
	 * Posts queued for the account that are not in the test category.
	 *
	 * @return list<int>
	 */
	private function queued_outside_category(): array {
		return array_values( array_diff( $this->queued_posts( self::ACCOUNT ), $this->category_posts ) );
	}

	/**
	 * Make the account's first event due, run the sharing job, and stop it before the network request.
	 *
	 * @return list<int> Posts that reached sharing.
	 */
	private function run_due_share(): array {
		$scheduler = new Rop_Scheduler_Model();
		$events    = $scheduler->get_upcoming_events( self::ACCOUNT );
		$events[0] = Rop_Scheduler_Model::get_current_time() - MINUTE_IN_SECONDS;
		$scheduler->update_timeline( $events, self::ACCOUNT );

		$shared = array();
		add_action(
			'rop_before_prepare_post',
			static function ( int $post_id ) use ( &$shared ): void {
				$shared[] = $post_id;
				throw new Exception( 'Stop before the network request.' );
			}
		);
		( new Rop_Admin() )->rop_cron_job();

		return $shared;
	}
}
