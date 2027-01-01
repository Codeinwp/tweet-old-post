<?php
/**
 * The file that defines the class to manage telegram api request.
 *
 * A class that is used manipulate text content.
 *
 * @link       https://themeisle.com/
 * @since      9.1.3
 *
 * @package    Rop
 * @subpackage Rop/includes/admin/helpers
 */

/**
 * Class Rop_Content_Helper
 *
 * @since   9.1.3
 * @link    https://themeisle.com/
 */
class Rop_Telegram_Api {

	/**
	 * Holds the API url.
	 *
	 * @var non-empty-string
	 */
	private $api_url = 'https://api.telegram.org/bot';

	/**
	 * Holds the logger
	 *
	 * @since   9.1.3
	 * @access  protected
	 * @var     Rop_Logger $logger The logger handler.
	 */
	protected $logger;

	/**
	 * Why the last message was not sent, for the service. The values can come from the network.
	 *
	 * @var array{message: mixed, status: mixed}
	 */
	private $last_error = array(
		'message' => '',
		'status'  => 0,
	);

	/**
	 * Construct.
	 *
	 * @param string $token API token.
	 */
	public function __construct( $token = '' ) {
		if ( empty( $token ) ) {
			return;
		}
		$this->logger   = new Rop_Logger();
		$this->api_url .= $token;
	}

	/**
	 * Get profile data.
	 *
	 * @throws Throwable Utils unwrap.
	 *
	 * @return object|false The Telegram bot user object, or false on failure.
	 */
	public function get_user_accounts() {
		try {
			$response = wp_remote_get(
				$this->api_url . '/getMe',
				array(
					'headers' => array(
						'timeout' => 120,
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				$this->logger->alert_error( 'Telegram accounts verify credentials API Error: ' . $response->get_error_message() );
				return false;
			}
			$response = wp_remote_retrieve_body( $response );
			$this->logger->info( 'Telegram accounts verify credentials API response: ' . print_r( $response, true ) );
			$response = json_decode( $response );

			if ( empty( $response->ok ) ) {
				$this->logger->alert_error( 'Telegram accounts verify credentials API Error: ' . print_r( $response, true ) );
				return false;
			}
			return $response->result;
		} catch ( \Exception $e ) {
			$this->logger->alert_error( 'Telegram API Error: ' . $e->getMessage() );
			return false;
		}
	}

	/**
	 * Get user profile photo.
	 *
	 * @param int $user_id Telegram user ID.
	 * @return string
	 */
	public function get_profile_photo( $user_id = 0 ) {
		try {
			$response = wp_remote_get(
				$this->api_url . '/getUserProfilePhotos',
				array(
					'headers' => array(
						'timeout' => 120,
					),
					'body'    => array(
						'user_id' => $user_id,
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				$this->logger->alert_error( 'Telegram Profile Photos API Error: ' . $response->get_error_message() );
				return '';
			}
			$response = wp_remote_retrieve_body( $response );
			$this->logger->info( 'Telegram Profile Photos API response: ' . print_r( $response, true ) );
			$response = json_decode( $response );

			if ( empty( $response->ok ) ) {
				$this->logger->alert_error( 'Telegram Profile Photos API Error: ' . print_r( $response, true ) );
				return '';
			}
			if ( ! empty( $response->result->photos ) ) {
				$photos = reset( $response->result->photos[0] );
				if ( isset( $photos->file_id ) ) {
					$response = wp_remote_get(
						$this->api_url . '/getFile',
						array(
							'headers' => array(
								'timeout' => 120,
							),
							'body'    => array(
								'file_id' => $photos->file_id,
							),
						)
					);
					if ( is_wp_error( $response ) ) {
						$this->logger->alert_error( 'Telegram File API Error: ' . $response->get_error_message() );
						return '';
					}
					$response = wp_remote_retrieve_body( $response );
					$this->logger->info( 'Telegram File API  response: ' . print_r( $response, true ) );
					$response = json_decode( $response );
					if ( empty( $response->ok ) ) {
						$this->logger->alert_error( 'Telegram File API Error: ' . print_r( $response, true ) );
						return '';
					}
					return str_replace( '/bot', '/file/bot', $this->api_url ) . '/' . $response->result->file_path;
				}
			}
			return '';
		} catch ( \Exception $e ) {
			$this->logger->alert_error( 'Telegram API Error: ' . $e->getMessage() );
		}
		return '';
	}

	/**
	 * Get why the last message was not sent.
	 *
	 * @return array{message: mixed, status: mixed} The error message, and the HTTP status when it is known.
	 */
	public function get_last_error(): array {
		return $this->last_error;
	}

	/**
	 * Send message.
	 *
	 * @param array<string, mixed> $args API args.
	 *
	 * @return false|object
	 */
	public function send_message( $args = array() ) {
		try {
			$message_type = 'sendMessage';
			if ( isset( $args['photo'] ) ) {
				$message_type = 'sendPhoto';
			}
			if ( isset( $args['video'] ) ) {
				$message_type = 'sendVideo';
			}
			$response = wp_remote_get(
				$this->api_url . '/' . $message_type,
				array(
					'headers' => array(
						'timeout' => 120,
					),
					'body'    => $args,
				)
			);

			if ( is_wp_error( $response ) ) {
				$this->logger->alert_error( sprintf( 'Telegram %s API Error: %s', $message_type, $response->get_error_message() ) );
				$this->last_error = array(
					'message' => $response->get_error_message(),
					'status'  => 0,
				);
				return false;
			}
			$response = wp_remote_retrieve_body( $response );
			$response = json_decode( $response );

			if ( empty( $response->ok ) ) {
				$this->logger->alert_error( sprintf( 'Telegram %s API Error: %s', $message_type, print_r( $response, true ) ) );
				$this->last_error = array(
					'message' => $response->description ?? '',
					'status'  => $response->error_code ?? 0,
				);
				return false;
			}
			return $response->result;
		} catch ( \Exception $e ) {
			$this->logger->alert_error( 'Telegram API Error: ' . $e->getMessage() );
			return false;
		}
	}
}
