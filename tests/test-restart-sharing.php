<?php
/**
 * Tests of the automatic restart of sharing.
 *
 * @package ROP
 */

require_once dirname( __FILE__ ) . '/helpers/class-setup-accounts.php';

/**
 * The cron helper on a site with Action Scheduler. The test site has none, so WP-Cron holds the tasks.
 */
class Rop_Cron_Helper_With_Action_Scheduler extends Rop_Cron_Helper {

	/**
	 * The tasks that Action Scheduler has, or null to look them up in WP-Cron.
	 *
	 * @var string[]|null
	 */
	public $tasks = null;

	/**
	 * Look a task up in the made-up list.
	 *
	 * @param string $hook The hook to check.
	 * @param array  $args Optional. Arguments to pass to the hook.
	 *
	 * @return bool|int
	 */
	public function is_scheduled( string $hook, array $args = array() ) {
		return null === $this->tasks ? parent::is_scheduled( $hook, $args ) : in_array( $hook, $this->tasks, true );
	}

	/**
	 * Pretend that Action Scheduler runs the sharing job.
	 */
	protected function uses_action_scheduler(): bool {
		return true;
	}
}

/**
 * Tests of Rop_Cron_Helper::restart_lost_task().
 */
class Test_RopRestartSharing extends WP_UnitTestCase {

	/**
	 * The helper under test.
	 *
	 * @var Rop_Cron_Helper
	 */
	private $cron;

	/**
	 * Switch sharing on with posts to share, but without its task.
	 */
	public function set_up() {
		parent::set_up();
		Rop_InitAccounts::init();
		self::factory()->post->create_many( 12, array( 'post_date' => gmdate( 'Y-m-d H:i:s', strtotime( '-2 months' ) ) ) );
		( new Rop_Logger() )->clear_user_logs();
		$this->cron = new Rop_Cron_Helper_With_Action_Scheduler();
		update_option( 'rop_is_sharing_cron_active', 'yes', false );
		wp_clear_scheduled_hook( Rop_Cron_Helper::CRON_NAMESPACE );
	}

	/**
	 * Check whether the sharing task is planned.
	 */
	private function is_planned(): bool {
		return false !== wp_next_scheduled( Rop_Cron_Helper::CRON_NAMESPACE );
	}

	/**
	 * Report a fatal error while an action runs.
	 *
	 * @param string $hook The hook of the action.
	 */
	private function crash( string $hook = Rop_Cron_Helper::CRON_NAMESPACE ): void {
		remove_all_actions( $hook );
		add_action( $hook, array( $this->cron, 'restart_after_shutdown' ) );
		do_action( $hook );
	}

	/**
	 * Check whether a later check is planned.
	 */
	private function is_check_planned(): bool {
		return false !== wp_next_scheduled( Rop_Cron_Helper::CRON_NAMESPACE_CHECK );
	}

	/**
	 * A lost task is planned again, with the same queue and shared posts, and one line in the log.
	 */
	public function test_lost_task_is_planned_again() {
		$account = Rop_InitAccounts::get_account_id();
		$queue   = new Rop_Queue_Model();
		$events  = $queue->build_queue();
		( new Rop_Posts_Selector_Model() )->update_buffer( $account, $events[ $account ][0]['posts'][0] );
		$timeline = static function (): array {
			return ( new Rop_Scheduler_Model() )->get_upcoming_events( Rop_InitAccounts::get_account_id() );
		};
		$before   = array( get_option( 'rop_queue' ), $timeline(), ( new Rop_Posts_Selector_Model() )->get_buffer() );
		$this->assertNotEmpty( $before[0] );
		$this->assertNotEmpty( get_option( 'rop_schedules_data' )['rop_events_timeline'][ $account ] );
		$this->assertNotEmpty( $before[2] );

		$this->cron->restart_lost_task();

		$this->assertTrue( $this->is_planned() );
		$this->assertSame( $before, array( get_option( 'rop_queue' ), $timeline(), ( new Rop_Posts_Selector_Model() )->get_buffer() ) );
		$this->assertSame( array( Rop_I18n::get_labels( 'sharing.task_restarted' ) ), wp_list_pluck( ( new Rop_Logger() )->get_logs(), 'message' ) );
	}

	/**
	 * Nothing restarts when sharing was stopped or never started.
	 *
	 * @dataProvider switched_off
	 *
	 * @param string|null $value The stored switch.
	 */
	public function test_nothing_restarts_when_sharing_is_off( ?string $value ) {
		delete_option( 'rop_is_sharing_cron_active' );
		if ( null !== $value ) {
			update_option( 'rop_is_sharing_cron_active', $value, false );
		}

		$this->cron->restart_lost_task();
		$this->crash();

		$this->assertFalse( $this->is_planned() );
		$this->assertFalse( $this->is_check_planned() );
		$this->assertSame( $value ?? false, get_option( 'rop_is_sharing_cron_active' ) );
	}

	/**
	 * Values of the switch that do not mean "on".
	 *
	 * @return array<string, array{string|null}>
	 */
	public static function switched_off(): array {
		return array(
			'stopped'       => array( 'no' ),
			'never started' => array( null ),
			'another value' => array( '1' ),
		);
	}

	/**
	 * A stop that another request saved counts, although this request still has the old value cached.
	 */
	public function test_stop_from_another_request_counts() {
		global $wpdb;
		$this->assertSame( 'yes', get_option( 'rop_is_sharing_cron_active' ) );
		$wpdb->update( $wpdb->options, array( 'option_value' => 'no' ), array( 'option_name' => 'rop_is_sharing_cron_active' ) );

		$this->cron->restart_lost_task();
		$this->assertFalse( $this->is_planned() );
	}

	/**
	 * A stop that arrives while the task is being planned wins.
	 */
	public function test_stop_during_the_restart_wins() {
		add_filter(
			'schedule_event',
			static function ( $event ) {
				update_option( 'rop_is_sharing_cron_active', 'no', false );
				return $event;
			}
		);

		$this->cron->restart_lost_task();

		$this->assertFalse( $this->is_planned() );
		$this->assertSame( 'no', get_option( 'rop_is_sharing_cron_active' ) );
		$this->assertSame( array(), ( new Rop_Logger() )->get_logs() );
	}

	/**
	 * A job that ends after the user stopped sharing does not turn it on again.
	 */
	public function test_job_does_not_undo_a_stop() {
		$this->cron->remove_cron();
		$this->cron->create_cron( false );

		$this->assertFalse( $this->is_planned() );
		$this->assertSame( 'no', get_option( 'rop_is_sharing_cron_active' ) );

		$this->cron->create_cron( true );
		$this->assertTrue( $this->is_planned(), 'The user can start sharing again.' );
	}

	/**
	 * While the last job may still be sharing, only a later check is planned. A job known to be over is replaced at once.
	 */
	public function test_running_job_is_not_doubled() {
		$this->cron->record_activity();

		$this->cron->restart_lost_task();
		$this->cron->restart_lost_task();
		$this->assertFalse( $this->is_planned() );
		$this->assertSame( time() + 300, wp_next_scheduled( Rop_Cron_Helper::CRON_NAMESPACE_CHECK ) );
		$this->assertCount( 1, array_filter( array_column( _get_cron_array(), Rop_Cron_Helper::CRON_NAMESPACE_CHECK ) ) );

		update_option( Rop_Cron_Helper::LAST_ACTIVITY_OPTION, time() - 301, false );
		$this->cron->restart_lost_task();
		$this->assertTrue( $this->is_planned() );
	}

	/**
	 * After a fatal error the task is planned at once, although the job was active a moment ago.
	 */
	public function test_restart_after_a_fatal_error() {
		$this->cron->record_activity();
		$this->crash();
		$this->assertTrue( $this->is_planned() );
	}

	/**
	 * A task that always fails is planned once in five minutes, and the later check is planned meanwhile.
	 */
	public function test_restarts_are_limited() {
		$this->crash();
		wp_clear_scheduled_hook( Rop_Cron_Helper::CRON_NAMESPACE );

		$this->crash();
		$this->assertFalse( $this->is_planned() );
		$this->assertTrue( $this->is_check_planned() );

		update_option( 'rop_sharing_restart.lock', time() - 301, false );
		$this->crash();
		$this->assertTrue( $this->is_planned() );
	}

	/**
	 * A fatal error in an action of another plugin says nothing about the sharing job.
	 */
	public function test_other_actions_are_ignored() {
		$this->cron->record_activity();
		$this->crash( 'other_plugin_action' );
		$this->assertFalse( $this->is_planned() );
		$this->assertFalse( $this->is_check_planned() );
	}

	/**
	 * When the task cannot be planned, the log does not say that sharing started, and a later check tries again.
	 */
	public function test_failed_restart_is_tried_again() {
		add_filter(
			'pre_schedule_event',
			static function ( $answer, $event ) {
				return Rop_Cron_Helper::CRON_NAMESPACE === $event->hook ? false : $answer;
			},
			10,
			2
		);
		$this->cron->restart_lost_task();

		$this->assertSame( array(), ( new Rop_Logger() )->get_logs() );
		$this->assertTrue( $this->is_check_planned() );
	}

	/**
	 * A task that is still planned is left alone.
	 */
	public function test_planned_task_is_left_alone() {
		wp_schedule_event( time() + 200, '5min', Rop_Cron_Helper::CRON_NAMESPACE );
		$this->crash();
		$this->assertSame( time() + 200, wp_next_scheduled( Rop_Cron_Helper::CRON_NAMESPACE ) );
		$this->assertSame( array(), ( new Rop_Logger() )->get_logs() );
	}

	/**
	 * A task that WP-Cron still has from before Action Scheduler came to the site is not doubled.
	 */
	public function test_task_in_wp_cron_is_not_doubled() {
		wp_schedule_event( time() + 200, '5min', Rop_Cron_Helper::CRON_NAMESPACE );
		$this->cron->tasks = array();
		$this->crash();
		$this->assertSame( array(), ( new Rop_Logger() )->get_logs() );
	}

	/**
	 * The later check is planned only once.
	 */
	public function test_later_check_is_not_doubled() {
		$this->cron->tasks = array( Rop_Cron_Helper::CRON_NAMESPACE_CHECK );
		$this->cron->record_activity();
		$this->cron->restart_lost_task();
		$this->assertFalse( $this->is_check_planned() );

		// The check that runs now still counts as scheduled, but must plan the next one.
		add_action( Rop_Cron_Helper::CRON_NAMESPACE_CHECK, array( $this->cron, 'restart_lost_task' ) );
		do_action( Rop_Cron_Helper::CRON_NAMESPACE_CHECK );
		$this->assertTrue( $this->is_check_planned() );
	}

	/**
	 * Without Action Scheduler nothing changes: no restart and no record of the last activity.
	 */
	public function test_sites_on_wp_cron_are_left_alone() {
		$cron = new Rop_Cron_Helper();
		$cron->record_activity();
		$cron->restart_lost_task();

		$this->assertFalse( $this->is_planned() );
		$this->assertFalse( $this->is_check_planned() );
		$this->assertFalse( get_option( Rop_Cron_Helper::LAST_ACTIVITY_OPTION ) );

		$cron->remove_cron();
		$cron->create_cron( false );
		$this->assertTrue( $this->is_planned(), 'The job plans itself on WP-Cron as before.' );
	}

	/**
	 * The checks run on the events of Action Scheduler.
	 */
	public function test_checks_are_hooked() {
		foreach ( array( Rop_Cron_Helper::CRON_NAMESPACE_CHECK, 'action_scheduler_failed_action', 'action_scheduler_unexpected_shutdown' ) as $hook ) {
			$this->assertTrue( has_action( $hook ), $hook );
		}
	}
}
