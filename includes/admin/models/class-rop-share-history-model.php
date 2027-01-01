<?php
/**
 * The file that defines the model for the share history.
 *
 * @link       https://themeisle.com/
 *
 * @package    Rop
 * @subpackage Rop/includes/admin/models
 */

/**
 * Class Rop_Share_History_Model
 *
 * Keeps the last shares of each account in an option of its own, which is not autoloaded.
 *
 * The times are Unix timestamps; `sent` has milliseconds, to keep the order of shares in the same second.
 * `id` and `url` are the ID and the address of the post on the network, `error` is a short text for the user.
 *
 * @phpstan-type RopShareRecord array{
 *     post: int,
 *     service: string,
 *     source: string,
 *     planned: int,
 *     sent: float,
 *     success: bool,
 *     id: string,
 *     url: string,
 *     error: string
 * }
 * @phpstan-type RopShareHistory array{records: list<RopShareRecord>, last_success: int}
 */
class Rop_Share_History_Model {

	/**
	 * How the option of every account starts. Also used in uninstall.php.
	 */
	const OPTION_PREFIX = 'rop_share_history_';

	/**
	 * The number of shares kept for an account.
	 */
	const MAX_RECORDS = 100;

	/**
	 * The number of shares on a page.
	 */
	const PER_PAGE = 10;

	/**
	 * The seconds to wait for another share to the same account to be saved.
	 */
	const LOCK_TIMEOUT = 2;

	/**
	 * Add a share to the history of an account.
	 *
	 * Sharing goes on whatever happens here: a share that cannot be saved is left out.
	 *
	 * @param string               $account_id The account ID.
	 * @param array<string, mixed> $record     The share.
	 * @phpstan-param RopShareRecord $record
	 *
	 * @return void
	 */
	public static function add( string $account_id, array $record ): void {
		global $wpdb;

		try {
			$option   = self::get_option_name( $account_id );
			$lock     = 'rop_' . md5( $wpdb->prefix . $option );
			$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, self::LOCK_TIMEOUT ) );

			if ( '0' === $acquired ) {
				return;
			}

			try {
				// Another request may have saved a share since this one cached the option.
				wp_cache_delete( $option, 'options' );
				wp_cache_delete( 'notoptions', 'options' );

				$record['error'] = $record['success'] ? '' : self::get_error_text( $record['error'] );
				$record['url']   = esc_url_raw( $record['url'], array( 'http', 'https' ) );

				$history              = self::get_history( $account_id );
				$history['records'][] = $record;
				$history['records']   = array_slice( $history['records'], -self::MAX_RECORDS );
				if ( $record['success'] ) {
					$history['last_success'] = (int) $record['sent'];
				}

				update_option( $option, $history, false );
			} finally {
				// Without lock support (e.g. SQLite) there is nothing to release.
				if ( '1' === $acquired ) {
					$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
				}
			}
		} catch ( Throwable $error ) {
			( new Rop_Logger() )->info( 'A share was not added to the share history: ' . $error->getMessage() );
		}
	}

	/**
	 * Delete the history of accounts.
	 *
	 * @param array<int, string> $account_ids The account IDs.
	 *
	 * @return void
	 */
	public static function delete( array $account_ids ): void {
		foreach ( $account_ids as $account_id ) {
			delete_option( self::get_option_name( $account_id ) );
		}
	}

	/**
	 * A page of the shares of all connected accounts, newest first, and the totals of each account.
	 *
	 * @param string $account_id Show only this account; all accounts when empty.
	 * @param string $result     Show only 'success' or 'error'; both when empty.
	 * @param int    $page       The page, from 1.
	 *
	 * @return array{
	 *     accounts: list<array{id: string, name: string, shared: int, failed: int, last_success: string}>,
	 *     records: list<array{when: string, post: string, account: string, source: string, success: bool, error: string, url: string}>,
	 *     has_more: bool
	 * }
	 */
	public function get_page( string $account_id = '', string $result = '', int $page = 1 ): array {
		$accounts = array();
		$records  = array();

		foreach ( ( new Rop_Services_Model() )->get_connected_accounts() as $id => $account ) {
			$history = self::get_history( $id );
			$shared  = count( array_filter( array_column( $history['records'], 'success' ) ) );
			$name    = self::get_account_name( $account );

			$accounts[] = array(
				'id'           => $id,
				'name'         => $name,
				'shared'       => $shared,
				'failed'       => count( $history['records'] ) - $shared,
				'last_success' => $history['last_success'] ? self::format_time( $history['last_success'] ) : '',
			);

			if ( '' !== $account_id && $account_id !== $id ) {
				continue;
			}
			foreach ( $history['records'] as $record ) {
				if ( '' === $result || ( 'success' === $result ) === $record['success'] ) {
					$records[] = array( 'account' => $name ) + $record;
				}
			}
		}

		usort(
			$records,
			static function ( array $a, array $b ): int {
				return $b['sent'] <=> $a['sent'];
			}
		);

		$offset = ( $page - 1 ) * self::PER_PAGE;

		return array(
			'accounts' => $accounts,
			'records'  => array_map(
				static function ( array $record ): array {
					return array(
						'when'    => self::format_time( (int) $record['sent'] ),
						'post'    => self::get_post_title( $record['post'] ),
						'account' => $record['account'],
						'source'  => $record['source'],
						'success' => $record['success'],
						'error'   => $record['error'],
						'url'     => $record['url'],
					);
				},
				array_slice( $records, $offset, self::PER_PAGE )
			),
			'has_more' => count( $records ) > $offset + self::PER_PAGE,
		);
	}

	/**
	 * The option that holds the history of an account.
	 *
	 * @param string $account_id The account ID, hashed because its length has no limit.
	 *
	 * @return string
	 */
	private static function get_option_name( string $account_id ): string {
		return self::OPTION_PREFIX . md5( $account_id );
	}

	/**
	 * The stored history of an account.
	 *
	 * @param string $account_id The account ID.
	 *
	 * @return RopShareHistory
	 */
	private static function get_history( string $account_id ): array {
		/**
		 * Only add() writes the option.
		 *
		 * @var RopShareHistory|false $history
		 */
		$history = get_option( self::get_option_name( $account_id ) );

		return is_array( $history ) ? $history : array(
			'records'      => array(),
			'last_success' => 0,
		);
	}

	/**
	 * The reason to store for a failed share.
	 *
	 * @param string $error What the service said, empty when it gave no reason.
	 *
	 * @return string At most 255 characters.
	 */
	private static function get_error_text( string $error ): string {
		return mb_substr( '' === $error ? Rop_I18n::get_labels( 'share_errors.other' ) : $error, 0, 255 );
	}

	/**
	 * The network and the name of an account.
	 *
	 * @param array<string, mixed> $account The account.
	 *
	 * @return string
	 */
	private static function get_account_name( array $account ): string {
		$network = 'instagram_account' === ( $account['account_type'] ?? '' )
			? 'Instagram'
			: ( new Rop_Services_Factory() )->build( $account['service'] )->get_network_name();

		return $network . ': ' . $account['user'];
	}

	/**
	 * The title of a shared post, or its ID when it has none or was deleted.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return string Plain text.
	 */
	private static function get_post_title( int $post_id ): string {
		$title = html_entity_decode( get_post_field( 'post_title', $post_id ), ENT_QUOTES );

		return '' === $title ? '#' . $post_id : $title;
	}

	/**
	 * A time in the format and the timezone of the site.
	 *
	 * @param int $timestamp The Unix timestamp.
	 *
	 * @return string
	 */
	private static function format_time( int $timestamp ): string {
		return (string) wp_date( Rop_Scheduler_Model::get_date_format(), $timestamp );
	}
}
