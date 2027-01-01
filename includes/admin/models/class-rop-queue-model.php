<?php
/**
 * The model for managing the posts queued for sharing.
 *
 * @link       https://themeisle.com
 * @since      8.0.0
 *
 * @package    Rop
 * @subpackage Rop/admin/models
 */

/**
 * Class Rop_Queue_Model
 *
 * @phpstan-import-type RopPostDetails from Rop_Post_Format_Helper
 */
class Rop_Queue_Model extends Rop_Model_Abstract {

	/**
	 * Posts whose instant share lock this request holds.
	 *
	 * @var array<int, true>
	 */
	private static $held_publish_now_locks = array();


	/**
	 * Holds the logger
	 *
	 * @since   8.0.0
	 * @access  protected
	 * @var     Rop_Logger $logger The logger handler.
	 */
	protected $logger;
	/**
	 * How often to retry clearing an account while other requests save the queue.
	 */
	const CLEAR_ATTEMPTS = 10;

	/**
	 * Holds the queue namespace.
	 *
	 * @since   8.0.0
	 * @access  private
	 * @var     'queue' $queue_namespace The queue option key.
	 */
	private $queue_namespace = 'queue';
	/**
	 * Holds the active queue.
	 *
	 * @since   8.0.0
	 * @access  private
	 * @var     array<string, array<int, array<int, int>>> $queue The active queue array.
	 */
	private $queue;
	/**
	 * An instance of the Posts Selector.
	 *
	 * @since   8.0.0
	 * @access  private
	 * @var     Rop_Posts_Selector_Model An instance of the Posts Selector.
	 */
	private $selector;

	/**
	 * An instance of the Scheduler Model
	 *
	 * @since   8.0.0
	 * @access  private
	 * @var     Rop_Scheduler_Model An instance of the Scheduler Model.
	 */
	private $scheduler;

	/**
	 * Rop_Queue_Model constructor.
	 *
	 * @since   8.0.0
	 * @access  public
	 */
	public function __construct() {
		parent::__construct( 'rop_queue' );

		$this->selector  = new Rop_Posts_Selector_Model();
		$this->logger    = new Rop_Logger();
		$this->scheduler = new Rop_Scheduler_Model();
		$this->load_queue();
	}

	/**
	 * Load the active queue from the model data.
	 *
	 * @return void
	 */
	private function load_queue() {
		$queue       = $this->get( $this->queue_namespace );
		$this->queue = is_array( $queue ) ? $queue : array();
	}

	/**
	 * Update a queue object with custom data, passed by the user.
	 *
	 * @param string               $account_id The account ID.
	 * @param int                  $post_id The post ID referenced.
	 * @param array<string, mixed> $custom_data The custom data.
	 *
	 * @return true
	 * @since   8.0.0
	 * @access  public
	 */
	public function update_queue_object( $account_id, $post_id, $custom_data ) {
		$key             = '_rop_edit_' . md5( $account_id );
		$custom_data_old = get_post_meta( $post_id, $key, true );
		if ( ! is_array( $custom_data_old ) ) {
			$custom_data_old = array();
		}
		$custom_data = wp_parse_args( $custom_data, $custom_data_old );
		update_post_meta( $post_id, $key, $custom_data );

		return true;
	}

	/**
	 * Utility method to remove from queue.
	 *
	 * @param int    $timestamp The timestamp which we should clear.
	 * @param string $account_id The account ID.
	 * @param bool   $refresh Whether to refresh the rop_data property in parent abstract class with new rop_data option value.
	 *
	 * @return bool
	 * @since   8.0.0
	 * @access  public
	 */
	public function remove_from_queue( $timestamp, $account_id, $refresh = false ) {
		$index = $this->scheduler->remove_timestamp( $timestamp, $account_id );
		if ( isset( $this->queue[ $account_id ], $this->queue[ $account_id ][ $index ] ) ) {
			$posts = $this->queue[ $account_id ][ $index ];
		} else {
			return false;
		}

		if ( empty( $posts ) ) {
			return false;
		}

		unset( $this->queue[ $account_id ][ $index ] );
		$this->update_queue( $this->queue );
		foreach ( $posts as $post ) {
			$this->selector->update_buffer( $account_id, $post, $refresh );
		}

		return true;
	}

	/**
	 * How long a post stays reserved for "Share now" when the request dies.
	 *
	 * Shorter than the 15 minutes in which the sharing job still sends a due event.
	 */
	const SHARE_NOW_TIMEOUT = 10 * MINUTE_IN_SECONDS;

	/**
	 * The option with the posts that "Share now" is sending. Also used in uninstall.php.
	 */
	const CLAIMS_OPTION = 'rop_share_now';

	/**
	 * Load what other requests saved in the queue and the buffer.
	 *
	 * @return void
	 */
	private function reload() {
		$this->forget_cached_option( $this->namespace );
		$this->forget_cached_option( 'rop_data' );
		$this->data     = get_option( $this->namespace, array() );
		$this->selector = new Rop_Posts_Selector_Model();
		$this->load_queue();
	}

	/**
	 * Get the posts that "Share now" is sending, from the database. Needs the lock.
	 *
	 * @return array<string, int> When each claim ends, by account and post.
	 */
	private function get_claims(): array {
		// An option, because an object cache can drop a transient while the post is on its way.
		$this->forget_cached_option( self::CLAIMS_OPTION );

		return array_filter(
			(array) get_option( self::CLAIMS_OPTION, array() ),
			static function ( $end ): bool {
				return $end > time();
			}
		);
	}

	/**
	 * Claim a post, or end its claim. Needs the lock.
	 *
	 * @param int    $post_id    The post ID.
	 * @param string $account_id The account ID.
	 * @param int    $seconds    How long the claim lasts, 0 to end it.
	 *
	 * @return bool Whether it was saved.
	 */
	private function set_claim( int $post_id, string $account_id, int $seconds ): bool {
		return update_option( self::CLAIMS_OPTION, array( $account_id . '|' . $post_id => time() + $seconds ) + $this->get_claims(), false );
	}

	/**
	 * Reserve a queued post for "Share now", so the sharing job does not send it at the same time.
	 *
	 * @param int    $post_id    The post ID.
	 * @param string $account_id The account ID.
	 *
	 * @return bool False when the post is not in the queue of the account, or is already being shared.
	 */
	public function reserve_post( int $post_id, string $account_id ): bool {
		return self::with_publish_now_lock(
			0,
			function () use ( $post_id, $account_id ): bool {
				$this->reload();
				if ( isset( $this->get_claims()[ $account_id . '|' . $post_id ] ) || ! in_array( $post_id, array_merge( array(), ...array_values( $this->queue[ $account_id ] ?? array() ) ) ) ) {
					return false;
				}

				return $this->set_claim( $post_id, $account_id, self::SHARE_NOW_TIMEOUT );
			}
		);
	}

	/**
	 * End the reservation of a post that "Share now" could not send. The post keeps its place in the queue.
	 *
	 * @param int    $post_id    The post ID.
	 * @param string $account_id The account ID.
	 *
	 * @return void
	 */
	public function release_post( int $post_id, string $account_id ): void {
		self::with_publish_now_lock(
			0,
			function () use ( $post_id, $account_id ): void {
				$this->set_claim( $post_id, $account_id, 0 );
			}
		);
	}

	/**
	 * Take a post that "Share now" sent out of the queue, and count it as shared.
	 *
	 * @param int    $post_id    The post ID.
	 * @param string $account_id The account ID.
	 * @param int    $shared_id  The post that was sent: the translation, when the account shares one.
	 *
	 * @return void
	 */
	public function finish_post( int $post_id, string $account_id, int $shared_id ): void {
		self::with_publish_now_lock(
			0,
			function () use ( $post_id, $account_id, $shared_id ): void {
				$this->reload();
				$this->selector->update_buffer( $account_id, $shared_id );
				$this->selector->update_buffer( $account_id, $post_id );
				$this->skip_post( $post_id, $account_id );
				$this->set_claim( $post_id, $account_id, 0 );
			}
		);
	}

	/**
	 * Take a due event out of the queue and get the posts to share.
	 *
	 * @param int    $timestamp  The time of the event.
	 * @param string $account_id The account ID.
	 *
	 * @return list<int> The posts the event has now. Empty when "Share now" has taken or is sending one of
	 *                   them: the event then stays for the next run.
	 */
	public function take_event( $timestamp, $account_id ): array {
		return self::with_publish_now_lock(
			0,
			function () use ( $timestamp, $account_id ): array {
				$this->reload();
				// The times move up when an earlier event is taken, so the posts have to move too.
				$this->queue[ $account_id ] = array_values( $this->queue[ $account_id ] ?? array() );

				$index = array_search( $timestamp, $this->scheduler->get_upcoming_events( $account_id ) );
				$posts = false === $index ? array() : ( $this->queue[ $account_id ][ $index ] ?? array() );
				if ( empty( $posts ) ) {
					return array();
				}
				$claims = $this->get_claims();
				foreach ( $posts as $post_id ) {
					if ( isset( $claims[ $account_id . '|' . $post_id ] ) ) {
						return array();
					}
				}

				// Refresh the options data, so settings or access tokens saved during the run are not overwritten.
				$this->remove_from_queue( $timestamp, $account_id, true );

				return array_values( $posts );
			}
		);
	}

	/**
	 * Update queue object.
	 *
	 * @param array<string, array<int, array<int, int>>> $queue New queue to update.
	 *
	 * @return void
	 */
	public function update_queue( $queue ) {
		$this->set( $this->queue_namespace, $queue );
		$this->queue = $queue;
	}

	/**
	 * Removes an account from queue
	 *
	 * @param string $account_id The account ID.
	 *
	 * @return void
	 * @since   8.0.0
	 * @access  public
	 */
	public function remove_account_from_queue( $account_id ) {
		unset( $this->queue[ $account_id ] );
		$this->set( $this->queue_namespace, $this->queue );
	}

	/**
	 * Mark a post_id as blocked for the account.
	 *
	 * @param int    $post_id The post id.
	 * @param string $account_id The account ID.
	 *
	 * @return bool Ban status.
	 * @since   8.0.0
	 * @access  public
	 */
	public function ban_post( $post_id, $account_id ) {
		$queue = $this->get_queue();
		if ( empty( $queue ) ) {
			return false;
		}

		if ( ! isset( $queue[ $account_id ] ) ) {
			return false;
		}
		$this->selector->mark_as_blocked( $account_id, $post_id );
		foreach ( $queue[ $account_id ] as $key => $posts ) {
			$queue[ $account_id ][ $key ] = array_diff( $posts, array( $post_id ) );
			$queue[ $account_id ][ $key ] = array_values( $queue[ $account_id ][ $key ] );
		}
		$this->update_queue( $queue );

		return true;

	}

	/**
	 * Method to retrieve the queue based on the number of timeline events.
	 * It creates the queue order, refill it in case that we don't have enought elements.
	 *
	 * @return array<string, array<int, array<int, int>>>
	 * @since   8.0.0
	 * @access  public
	 */
	public function get_queue() {
		$settings    = new Rop_Settings_Model();
		$no_of_posts = $settings->get_number_of_posts();

		$upcoming_events = $this->scheduler->get_all_upcoming_events();

		$current_queue   = $this->queue;
		if ( empty( $upcoming_events ) ) {
			return array();
		}
		$normalized_queue = array();
		$event_queue = array();

		foreach ( $upcoming_events as $account_id => $events ) {

			$account_queue                   = isset( $current_queue[ $account_id ] ) ? $current_queue[ $account_id ] : array();
			// Normalizes the array keys so next available posts can go to the bottom of the Sharing Queue (stack)
			$account_queue = array_values( $account_queue );

			$normalized_queue[ $account_id ] = array();

			$post_pool = '';
			$post_pool = $this->selector->select( $account_id );

			if ( empty( $post_pool ) ) {

				$last_log_displayed = get_transient( 'rop_no_posts_log_displayed' );
				$display_interval   = 12 * HOUR_IN_SECONDS;
				if ( ! $last_log_displayed || ( time() - $last_log_displayed ) > $display_interval ) {
					$this->logger->alert_error( 'No posts are available to share for your account. Try activating the Share more than once option or changing the minimum and maximum post age setting to widen the pool of available posts.' );
					set_transient( 'rop_no_posts_log_displayed', time(), $display_interval );
				}
				continue;
			}

			foreach ( $events as $index => $event ) {
				$event_queue = isset( $account_queue[ $index ] ) ? $account_queue[ $index ] : array();
				/**
				 * Bail if we have queue already filled for this account.
				 */
				if ( count( $event_queue ) === $no_of_posts ) {
					$normalized_queue[ $account_id ][ $index ] = $event_queue;
					continue;
				}
				/**
				 * If we have more posts in queue than necessary, slice them.
				 * This might happen when user changes the no of posts shared.
				 */
				if ( count( $event_queue ) > $no_of_posts ) {
					$normalized_queue[ $account_id ][ $index ] = array_slice( $event_queue, 0, $no_of_posts );
					continue;
				}

				$items_needed = $no_of_posts - count( $event_queue );
				$i            = 0;

				while ( $i < $items_needed ) {
					if ( empty( $post_pool ) ) {
						break;
					}
					$rand_key      = rand( 0, count( $post_pool ) - 1 );
					// Grab a random post id from the pool to add to the queue.
					$post_id       = $post_pool[ $rand_key ];

					$event_queue[] = $post_id;
					unset( $post_pool[ $rand_key ] );

					$post_pool = array_values( $post_pool );
					$i++;

				}

				$current_normalized_queue = $normalized_queue[ $account_id ];
				// Get the last 4 items in the queue.
				$last_four = array_slice( $current_normalized_queue, apply_filters( 'rop_allowed_consecutive_posts', -4 ) );

				$is_consecutive = array_search( $event_queue, $last_four );

				/**
				* If the new entry is not the same as any of the last 4 items, then add it to the queue.
				* Here we're preventing posts from being scheduled too close to each other for any specific account.
				*/
				if ( $is_consecutive === false && ! empty( $event_queue ) ) {
					$normalized_queue[ $account_id ][ $index ] = $event_queue;
				}
			}
		}

		$this->set( $this->queue_namespace, $normalized_queue );
		$this->queue = $normalized_queue;

		return $normalized_queue;
	}

	/**
	 * Method to retrieve the queue formatted for display.
	 *
	 * @return list<array{time: int, post_data: array{time: int, account_id: string, date: string, post_id: int, content: RopPostDetails|array{}}, post_id: int}>
	 * @since   8.0.0
	 * @access  public
	 */
	public function get_ordered_queue() {
		$cron_helper = new Rop_Cron_Helper();
		/**
		 * Bail if the sharing is not started.
		 */
		if ( $cron_helper->get_status() === false ) {
			return array();
		}
		$queue   = $this->build_queue();
		$ordered = array();

		foreach ( $queue as $account_id => $data ) {
			foreach ( $data as $index => $events_posts ) {
				if ( ! isset( $events_posts['posts'] ) ) {
					continue;
				}
				foreach ( $events_posts['posts'] as $post_id ) {
					/**
					 * Prevent showing due posts in the frontend queue.
					 * It will cover delays between posts are sent to the networks and removal from the queue.
					 */
					if ( Rop_Scheduler_Model::get_current_time() > $events_posts['time'] ) {
						continue;
					}

					/*
					* Prevents queue from showing posts that do not exist
					* on the website. This can occur when a post is deleted
					* and queue hasn't yet refreshed.
					*/
					if ( empty( get_post_status( $post_id ) ) ) {
						continue;
					}

					$ordered[] = array(
						'time'      => $events_posts['time'],
						'post_data' => array(
							'time'       => $events_posts['time'],
							'account_id' => $account_id,
							'date'       => Rop_Scheduler_Model::get_date( $events_posts['time'] ),
							'post_id'    => $post_id,
							'content'    => $this->prepare_post_object( $post_id, $account_id ),
						),
						'post_id'   => $post_id,
					);
				}
			}
		}
		usort(
			$ordered,
			function ( $a, $b ) {
				return ( ( $a['time'] ) - ( $b['time'] ) );
			}
		);

		return $ordered;
	}

	/**
	 * Method to build the queue for posts to be published on update/create.
	 *
	 * @access  public
	 *
	 * @return array<string, array<int, array{post: array{int}, custom_instant_share_message: mixed, claim: string}>>
	 */
	public function build_queue_publish_now() {
		$selector = new Rop_Posts_Selector_Model();
		$posts    = $selector->get_publish_now_posts();

		$normalized_queue = array();
		if ( ! $posts ) {
			return $normalized_queue;
		}

		$index = 0;
		foreach ( $posts as $post_id ) {
			$claim    = wp_generate_uuid4();
			$accounts = self::with_publish_now_lock(
				$post_id,
				function () use ( $post_id, $claim ) {
					return $this->claim_publish_now_accounts( $post_id, $claim );
				},
				static function (): array {
					// Another request holds the post: the next pass takes it.
					( new Rop_Cron_Helper() )->manage_cron( array( 'action' => 'publish-now' ) );

					return array();
				}
			);

			if ( empty( $accounts ) ) {
				continue;
			}

			foreach ( $accounts as $account_id => $custom_instant_share_message ) {
				$normalized_queue[ $account_id ][ $index ] = array(
					'post'                         => array( $post_id ),
					'custom_instant_share_message' => $custom_instant_share_message,
					'claim'                        => $claim,
				);
			}
			$index ++;
		}

		// A full batch means more entries are still waiting. The drain runs on a single event, so
		// without another pass a freshly published post sitting behind a large backlog would wait
		// for an unrelated share event. Each pass clears its own batch, so this always terminates.
		if ( count( $posts ) >= Rop_Posts_Selector_Model::get_publish_now_batch_size() ) {
			( new Rop_Cron_Helper() )->manage_cron( array( 'action' => 'publish-now' ) );
		}

		return $normalized_queue;
	}

	/**
	 * Take the accounts a post is queued to share to, retiring the entry when it cannot be shared.
	 *
	 * @param positive-int $post_id The post ID.
	 * @param string       $claim   Identifies this drain's history entries, for its results.
	 *
	 * @return array<array-key, mixed> Custom messages keyed by account ID; empty when nothing is shared.
	 */
	private function claim_publish_now_accounts( $post_id, string $claim ) {
		// Another drain took it while this one waited for the lock.
		if ( 'yes' !== get_post_meta( $post_id, 'rop_publish_now', true ) ) {
			return array();
		}

		// update the meta so that when the post loads again after publishing, the checkboxes are cleared.
		update_post_meta( $post_id, 'rop_publish_now', 'no' );

		$accounts = self::get_stored_publish_now_accounts( $post_id );
		if ( ! $accounts ) {
			// NOTE: retire it through the same path as an expired entry. Clearing only the
			// status would leave `queued` history rows behind, and the editor treats those as
			// an active share, so it would spin on "Posting to social media…" forever.
			$this->expire_publish_now( $post_id, 'has no accounts left to share to' );
			return array();
		}

		$accounts = $this->drop_expired_publish_now_accounts( $post_id, $accounts );
		if ( empty( $accounts ) ) {
			return array();
		}

		// delete the meta so that when the post loads again after publishing, the checkboxes are cleared.
		delete_post_meta( $post_id, 'rop_publish_now_accounts' );
		$this->mark_publish_now_claimed( $post_id, $accounts, $claim );

		return $accounts;
	}

	/**
	 * Drop the pending accounts whose own request is too old to be shared.
	 *
	 * Each account expires at its own cutoff, so a later request for another
	 * account cannot extend it. The entry is retired when no account is left.
	 *
	 * @param positive-int            $post_id  The post ID.
	 * @param array<array-key, mixed> $accounts Pending custom messages, keyed by account ID.
	 *
	 * @return array<array-key, mixed> The accounts that can still be shared.
	 */
	public function drop_expired_publish_now_accounts( int $post_id, array $accounts ): array {
		$queued_at = $this->get_publish_now_queue_times( $post_id );
		$cutoff    = time() - $this->get_publish_now_expiration();
		$fresh     = array_filter(
			$accounts,
			static function ( $account_id ) use ( $queued_at, $cutoff ): bool {
				return isset( $queued_at[ $account_id ] ) && $queued_at[ $account_id ] >= $cutoff;
			},
			ARRAY_FILTER_USE_KEY
		);

		if ( empty( $fresh ) ) {
			$this->expire_publish_now( $post_id );
		} elseif ( count( $fresh ) < count( $accounts ) ) {
			$this->mark_publish_now_expired( $post_id, array_diff_key( $accounts, $fresh ) );
			$this->logger->info( sprintf( 'Publish now request for post %d expired for some accounts before it could be shared, skipping them.', $post_id ) );
		}

		return $fresh;
	}

	/**
	 * Maximum age, in seconds, of a publish now queue entry.
	 *
	 * @return int
	 */
	private function get_publish_now_expiration() {
		return apply_filters( 'rop_publish_now_expiration', DAY_IN_SECONDS );
	}

	/**
	 * The accounts stored for a post's instant share.
	 *
	 * Reads only a stored value: without one, the meta API returns the registered
	 * default, every active account.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return array<array-key, mixed> Custom share messages, keyed by account ID.
	 */
	public static function get_stored_publish_now_accounts( $post_id ): array {
		if ( ! metadata_exists( 'post', $post_id, 'rop_publish_now_accounts' ) ) {
			return array();
		}

		$accounts = get_post_meta( $post_id, 'rop_publish_now_accounts', true );

		return is_array( $accounts ) ? $accounts : array();
	}

	/**
	 * Run a change to a post's pending instant share under a per-post database lock.
	 *
	 * Share requests and the cron drain both read, then rewrite, the pending accounts;
	 * the lock keeps them from interleaving. A nested call for the same post reuses
	 * the lock, since older MySQL versions free it on a second `GET_LOCK()`. Without
	 * lock support (e.g. SQLite, where `GET_LOCK()` is a stub) the work runs unlocked.
	 *
	 * @template T
	 *
	 * @param int                  $post_id The post ID, or 0 to lock the sharing queue.
	 * @param callable(): T        $work    The work to run.
	 * @param (callable(): T)|null $busy    Runs instead, when another request keeps the lock past the timeout;
	 *                                      null to wait for the lock however long it is held.
	 *
	 * @return T
	 */
	public static function with_publish_now_lock( int $post_id, callable $work, ?callable $busy = null ) {
		global $wpdb;

		if ( isset( self::$held_publish_now_locks[ $post_id ] ) ) {
			return $work();
		}

		// Hashed: MySQL rejects lock names over 64 characters, and the table prefix has no length limit.
		$name = 'rop_publish_now_' . md5( $wpdb->prefix . $post_id );
		do {
			$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 5 ) );
		} while ( '0' === $acquired && null === $busy );

		if ( '0' === $acquired ) {
			return $busy();
		}

		// Another request may have changed the meta since this request cached it.
		wp_cache_delete( $post_id, 'post_meta' );

		if ( '1' !== $acquired ) {
			return $work();
		}

		self::$held_publish_now_locks[ $post_id ] = true;

		try {
			return $work();
		} finally {
			unset( self::$held_publish_now_locks[ $post_id ] );
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}

	/**
	 * The accounts the post's queued share is waiting for or is sending to.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return list<array-key> The account IDs.
	 */
	public function get_queued_share_accounts( int $post_id ): array {
		if ( 'queued' !== get_post_meta( $post_id, 'rop_publish_now_status', true ) ) {
			return array();
		}

		return array_keys( self::get_stored_publish_now_accounts( $post_id ) + $this->get_publish_now_queue_times( $post_id ) );
	}

	/**
	 * When each account's pending request was queued.
	 *
	 * A stalled cron must not blast months-old queue entries to the accounts
	 * once it recovers. An account's queue time is its newest "queued" entry in
	 * the sharing history; accounts without one predate the history meta and
	 * are stale by definition.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return array<array-key, int> Queue time, keyed by account ID.
	 */
	private function get_publish_now_queue_times( $post_id ): array {
		$queued_at = array();
		$history   = get_post_meta( $post_id, 'rop_publish_now_history', true );

		if ( is_array( $history ) ) {
			foreach ( $history as $item ) {
				if (
					is_array( $item ) &&
					isset( $item['account'], $item['status'], $item['timestamp'] ) &&
					'queued' === $item['status'] &&
					is_numeric( $item['timestamp'] )
				) {
					$queued_at[ $item['account'] ] = max( $queued_at[ $item['account'] ] ?? 0, (int) $item['timestamp'] );
				}
			}
		}

		return $queued_at;
	}

	/**
	 * Drop a publish now request without sharing it.
	 *
	 * @param positive-int $post_id The post ID.
	 * @param string       $reason  Why the request was dropped, for the log line.
	 *
	 * @return void
	 */
	private function expire_publish_now( $post_id, $reason = 'expired before it could be shared' ) {
		delete_post_meta( $post_id, 'rop_publish_now_accounts' );
		delete_post_meta( $post_id, 'rop_publish_now_status' );

		$this->mark_publish_now_expired( $post_id, null );

		$this->logger->info( sprintf( 'Publish now request for post %d %s, skipping.', $post_id, $reason ) );
	}

	/**
	 * Close the queued instant share of a post that is no longer published.
	 *
	 * This includes the accounts the cron already took, as it may never report
	 * them; a late result still fills its entry.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return void
	 */
	public function cancel_pending_publish_now( int $post_id ): void {
		if ( $post_id < 1 || 'queued' !== get_post_meta( $post_id, 'rop_publish_now_status', true ) ) {
			return;
		}

		update_post_meta( $post_id, 'rop_publish_now', 'no' );
		$this->expire_publish_now( $post_id, 'was unpublished before it could be shared' );
	}

	/**
	 * Mark queued history entries as expired.
	 *
	 * @param int                          $post_id  The post ID.
	 * @param array<array-key, mixed>|null $accounts Only the entries of these accounts the cron has not taken, keyed by account ID; null for all entries.
	 *
	 * @return void
	 */
	private function mark_publish_now_expired( $post_id, ?array $accounts ): void {
		$history = get_post_meta( $post_id, 'rop_publish_now_history', true );
		if ( ! is_array( $history ) ) {
			return;
		}

		foreach ( $history as $i => $item ) {
			if (
				is_array( $item ) && isset( $item['status'] ) && 'queued' === $item['status'] &&
				( null === $accounts || ( empty( $item['claimed'] ) && isset( $item['account'] ) && array_key_exists( $item['account'], $accounts ) ) )
			) {
				$history[ $i ]['status'] = 'expired';
			}
		}
		update_post_meta( $post_id, 'rop_publish_now_history', $history );
	}

	/**
	 * Mark the queued history entries the cron takes, so only their own result
	 * fills them and a new request for the same account gets its own entry.
	 *
	 * An entry an earlier drain took and never reported is expired; a late
	 * result still fills it.
	 *
	 * @param int                     $post_id  The post ID.
	 * @param array<array-key, mixed> $accounts The accounts taken, keyed by account ID.
	 * @param string                  $claim    Identifies this drain's entries.
	 *
	 * @return void
	 */
	private function mark_publish_now_claimed( $post_id, array $accounts, string $claim ): void {
		$history = get_post_meta( $post_id, 'rop_publish_now_history', true );
		if ( ! is_array( $history ) ) {
			return;
		}

		foreach ( $history as $i => $item ) {
			if ( is_array( $item ) && 'queued' === ( $item['status'] ?? null ) && isset( $item['account'] ) && array_key_exists( $item['account'], $accounts ) ) {
				if ( empty( $item['claimed'] ) ) {
					$history[ $i ]['claimed'] = $claim;
				} else {
					$history[ $i ]['status'] = 'expired';
				}
			}
		}
		update_post_meta( $post_id, 'rop_publish_now_history', $history );
	}

	/**
	 * Method to build the queue according to the timeline.
	 *
	 * @return array<string, array<int, array<string, mixed>>>
	 * @since   8.0.0
	 * @access  public
	 */
	public function build_queue() {
		$queue            = $this->get_queue();

		$upcoming_events  = $this->scheduler->get_all_upcoming_events();
		$normalized_queue = array();
		foreach ( $upcoming_events as $account_id => $events ) {
			$account_queue                   = $queue[ $account_id ];
			$normalized_queue[ $account_id ] = array();
			foreach ( $events as $index => $event ) {
				if ( empty( $account_queue[ $index ] ) ) {
					continue;
				}
				$normalized_queue[ $account_id ][ $index ] = array(
					'time'  => $event,
					'posts' => $account_queue[ $index ],
				);
			}
		}

		return $normalized_queue;
	}

	/**
	 * Rebuilds the post object using the updated post format
	 * and preserving the old user settings. Or creates a new one.
	 *
	 * @param integer $post_id A WordPress Post Object.
	 * @param string  $account_id The account ID.
	 *
	 * @return RopPostDetails|array{}
	 * @since   8.0.0
	 * @access  private
	 */
	public function prepare_post_object( $post_id, $account_id ) {
		$post_format_helper = new Rop_Post_Format_Helper();
		// $post_format_helper->set_post_format( $account_id );
		$filtered_post = $post_format_helper->get_formated_object( $post_id, $account_id );

		return $filtered_post;
	}

	/**
	 * Method to clear the queue
	 *
	 * @param string|false $account_id The account ID to clear, or false to clear all.
	 *
	 * @return void
	 * @since   8.0.0
	 * @access  public
	 */
	public function clear_queue( $account_id = false ) {
		if ( ! empty( $account_id ) ) {
			$this->clear_account_queue( $account_id );
			return;
		}

		$this->queue = array();
		$this->set( 'queue', $this->queue );
	}

	/**
	 * Empty one account's queue, keeping what other requests save for the other accounts.
	 *
	 * The write only succeeds on the value it was based on; otherwise it starts again from the new one.
	 *
	 * @param string $account_id The account ID.
	 *
	 * @return void
	 */
	private function clear_account_queue( string $account_id ): void {
		global $wpdb;

		for ( $attempt = 0; $attempt < self::CLEAR_ATTEMPTS; $attempt++ ) {
			$stored     = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $this->namespace ) );
			$data       = maybe_unserialize( $stored );
			$this->data = is_array( $data ) ? $data : array();
			$this->load_queue();
			if ( empty( $this->queue[ $account_id ] ) ) {
				break;
			}

			$this->queue[ $account_id ] = array();

			$this->data[ $this->queue_namespace ] = apply_filters( 'rop_set_key_' . $this->queue_namespace, $this->queue );

			$updated = $wpdb->update(
				$wpdb->options,
				array( 'option_value' => maybe_serialize( $this->data ) ),
				array(
					'option_name'  => $this->namespace,
					'option_value' => $stored,
				)
			);
			if ( 0 !== $updated ) {
				break;
			}
		}

		$this->forget_cached_option( $this->namespace );
	}

	/**
	 * Method to skip post for the given account.
	 *
	 * @param int    $post_id The post uid.
	 * @param string $account_id The account ID.
	 *
	 * @return bool
	 * @since   8.0.0
	 * @access  public
	 */
	public function skip_post( $post_id, $account_id ) {
		$queue = $this->get_queue();
		if ( empty( $queue ) ) {
			return false;
		}

		if ( ! isset( $queue[ $account_id ] ) ) {
			return false;
		}
		$this->selector->update_buffer( $account_id, $post_id );
		foreach ( $queue[ $account_id ] as $key => $posts ) {
			$queue[ $account_id ][ $key ] = array_diff( $posts, array( $post_id ) );
			$queue[ $account_id ][ $key ] = array_values( $queue[ $account_id ][ $key ] );
		}
		$this->update_queue( $queue );

		return true;
	}


}
