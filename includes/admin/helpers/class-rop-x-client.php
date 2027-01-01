<?php
/**
 * X v2 user-context HTTP client.
 *
 * @package Rop
 */
class Rop_X_Client {
	/**
	 * Current user credentials.
	 *
	 * @var array<string,mixed>
	 */
	private $credentials;
	/**
	 * Rate limit headers.
	 *
	 * @var array<string,string>
	 */
	private $headers = array();

	/**
	 * Whether X refused the last token request, so only a new sign-in helps.
	 *
	 * @var bool
	 */
	private static $token_refused = false;

	/**
	 * Use a connected X account.
	 *
	 * @param array<string,mixed> $credentials Connected account.
	 */
	public function __construct( $credentials ) {
		$this->credentials = $credentials;
	}

	/**
	 * Exchange an authorization code or rotate a token pair.
	 *
	 * @param array<string,mixed>  $client OAuth client.
	 * @param array<string,string> $body Grant parameters.
	 * @return array<string,mixed>
	 */
	public static function token( $client, $body ) {
		$response = wp_remote_post(
			'https://api.x.com/2/oauth2/token',
			array(
				'redirection' => 0,
				'timeout' => 15,
				'headers' => array(
					'Authorization' => 'Basic ' . base64_encode( $client['client_id'] . ':' . $client['client_secret'] ),
					'Content-Type' => 'application/x-www-form-urlencoded',
				),
				'body' => $body,
			)
		);
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		self::$token_refused = in_array( wp_remote_retrieve_response_code( $response ), array( 400, 401 ), true );
		if ( 200 !== wp_remote_retrieve_response_code( $response ) || empty( $data['access_token'] ) || empty( $data['refresh_token'] ) || empty( $data['expires_in'] ) ) {
			$reason = is_wp_error( $response ) ? $response->get_error_message() : ( $data['error_description'] ?? $data['error'] ?? wp_remote_retrieve_response_code( $response ) );
			( new Rop_Logger() )->alert_error(
				/* translators: %s: the error that X or the HTTP client returned. */
				sprintf( __( 'X rejected the token request: %s', 'tweet-old-post' ), is_scalar( $reason ) ? (string) $reason : wp_json_encode( $reason ) )
			);
			return array();
		}
		return array(
			'auth_type' => 'oauth2',
			'client_id' => $client['client_id'],
			'client_secret' => $client['client_secret'],
			'access_token' => $data['access_token'],
			'refresh_token' => $data['refresh_token'],
			'expires_at' => time() + (int) $data['expires_in'],
		);
	}

	/**
	 * Store the token pair of a connected account.
	 *
	 * The pair lives in its own option, not in rop_data, so a stale copy of
	 * rop_data written later cannot bring back a spent refresh token.
	 * ponytail: the option stays when the account is removed; a reconnect overwrites it.
	 *
	 * @param array<string,mixed> $credentials Credentials with x_user_id and the token pair.
	 * @return bool True when the database holds the pair.
	 */
	public static function save( $credentials ) {
		global $wpdb;
		$name = 'rop_x_token_' . $credentials['x_user_id'];
		$pair = array_intersect_key( $credentials, array_flip( array( 'access_token', 'refresh_token', 'expires_at' ) ) );
		// X has already spent the old refresh token: a lost write means a forced reconnect, so check it and try twice.
		for ( $i = 0; $i < 2; $i++ ) {
			update_option( $name, $pair, false );
			if ( maybe_unserialize( self::read( $name ) ) === $pair ) {
				return true;
			}
			wp_cache_delete( $name, 'options' );
		}
		( new Rop_Logger() )->alert_error(
			/* translators: %s: the database error, if any. */
			sprintf( __( 'Could not save the new X token. The next token refresh can fail. Database error: %s', 'tweet-old-post' ), $wpdb->last_error )
		);
		return false;
	}

	/**
	 * Read a row of the options table without the object cache.
	 *
	 * Another process can write it during this request.
	 *
	 * @param string $name Option name.
	 * @return string
	 */
	private static function read( $name ) {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
	}

	/**
	 * Use the newest stored token pair.
	 *
	 * @return void
	 */
	private function load() {
		$stored = maybe_unserialize( self::read( 'rop_x_token_' . $this->credentials['x_user_id'] ) );
		if ( is_array( $stored ) ) {
			$this->credentials = array_merge( $this->credentials, $stored );
		}
	}

	/**
	 * Claim a lock row. The insert is atomic, so only one run can hold it.
	 *
	 * A run that finds the lock waits until the holder releases it or the
	 * lock expires.
	 *
	 * @param string $name Lock name.
	 * @return string The lock value, or an empty string.
	 */
	private static function lock( $name ) {
		global $wpdb;
		$owner = wp_generate_password( 20, false );
		// ponytail: wait 60 s, enough for a dead holder's lock to expire plus the next holder's refresh.
		for ( $i = 0; $i < 60; $i++ ) {
			// The lifetime starts when this run takes the lock: 30 s, twice the token request timeout.
			$value = $owner . '|' . ( time() + 30 );
			if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $value ) ) ) {
				return $value;
			}
			$held = self::read( $name );
			$expires = (int) substr( (string) strrchr( $held, '|' ), 1 );
			if ( '' !== $held && $expires < time() ) {
				self::unlock( $name, $held );
				continue;
			}
			sleep( 1 );
		}
		return '';
	}

	/**
	 * Release a lock only if it still has this value.
	 *
	 * @param string $name Lock name.
	 * @param string $value Lock value from lock().
	 * @return void
	 */
	private static function unlock( $name, $value ) {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => $name, 'option_value' => $value ) );
	}

	/**
	 * Rotate the stored pair before continuing.
	 *
	 * @return bool
	 */
	private function refresh() {
		self::$token_refused = empty( $this->credentials['refresh_token'] );
		$lock = 'rop_x_refresh_' . $this->credentials['x_user_id'];
		$held = self::lock( $lock );
		if ( '' === $held ) {
			( new Rop_Logger() )->alert_error( __( 'Token refresh failed. Please reconnect your X account.', 'tweet-old-post' ) );
			return false;
		}
		try {
			$spent = $this->credentials['refresh_token'] ?? '';
			$this->load();
			// Another run rotated the pair while this one waited.
			if ( ( $this->credentials['refresh_token'] ?? '' ) !== $spent && $this->credentials['expires_at'] > time() + 300 ) {
				return true;
			}
			$pair = empty( $this->credentials['refresh_token'] ) ? array() : self::token( $this->credentials, array( 'grant_type' => 'refresh_token', 'refresh_token' => $this->credentials['refresh_token'] ) );
			if ( ! $pair ) {
				( new Rop_Logger() )->alert_error( __( 'Token refresh failed. Please reconnect your X account.', 'tweet-old-post' ) );
				return false;
			}
			$this->credentials = array_merge( $this->credentials, $pair );
			self::save( $this->credentials );
			return true;
		} finally {
			self::unlock( $lock, $held );
		}
	}

	/**
	 * Retry once after an unauthorized response.
	 *
	 * @param string                   $path Endpoint.
	 * @param array<string,mixed>|null $body JSON or null for GET.
	 * @return object
	 */
	private function request( $path, $body = null ) {
		$this->headers = array();
		$this->load();
		if ( $this->credentials['expires_at'] <= time() + 300 && ! $this->refresh() ) {
			return (object) array( 'status' => self::$token_refused ? 401 : 503 );
		}
		foreach ( array( false, true ) as $retry ) {
			$response = wp_remote_request(
				'https://api.x.com/2/' . $path,
				array(
					'method' => null === $body ? 'GET' : 'POST',
					'redirection' => 0,
					'timeout' => 60,
					'headers' => array(
						'Authorization' => 'Bearer ' . $this->credentials['access_token'],
						'Content-Type' => 'application/json',
					),
					'body' => null === $body ? '' : (string) wp_json_encode( (object) $body ),
				)
			);
			if ( 401 !== wp_remote_retrieve_response_code( $response ) || $retry ) {
				break;
			}
			if ( ! $this->refresh() ) {
				if ( ! self::$token_refused ) {
					return (object) array( 'status' => 503 );
				}
				break;
			}
		}
		foreach ( wp_remote_retrieve_headers( $response ) as $key => $value ) {
			if ( 0 === stripos( $key, 'x-' ) ) {
				$this->headers[ str_replace( '-', '_', strtolower( $key ) ) ] = $value;
			}
		}
		$data = (object) json_decode( wp_remote_retrieve_body( $response ) );
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status < 200 || $status >= 300 ) {
			$data->status = $status ? $status : 503;
			unset( $data->data );
		}
		return $data;
	}

	/**
	 * Return normalized response headers.
	 *
	 * @return array<string,string>
	 */
	public function getLastXHeaders() {
		return $this->headers;
	}

	/**
	 * Read from X.
	 *
	 * @param string $path Endpoint.
	 * @return object The answer; has a `status` only when the request failed.
	 */
	public function get( $path ) {
		return $this->request( $path );
	}

	/**
	 * Publish a tweet or reply.
	 *
	 * @param string              $path Endpoint.
	 * @param array<string,mixed> $body Tweet or reply.
	 * @return object
	 */
	public function post( $path, $body ) {
		return $this->request( $path, $body );
	}

	/**
	 * Check media processing.
	 *
	 * @param string $id Media ID.
	 * @return object
	 */
	public function mediaStatus( $id ) {
		$status = $this->request( 'media/upload?command=STATUS&media_id=' . rawurlencode( $id ) );
		// v2 nests processing_info in data; the caller reads it at the top level, as TwitterOAuth returned it.
		return isset( $status->data->processing_info ) ? $status->data : $status;
	}

	/**
	 * Upload an image or stream a video or GIF.
	 *
	 * @param string               $path Upload endpoint.
	 * @param array<string,string> $args Media metadata and file path.
	 * @param array<string,bool>   $options Upload mode.
	 * @return object
	 */
	public function upload( $path, $args, $options ) {
		$file = $args['media'];
		// get_path_by_url() falls back to the URL when it cannot map it to a file; the legacy client read URLs too.
		if ( preg_match( '#^https?://#i', $file ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			$tmp = download_url( $file );
			if ( is_wp_error( $tmp ) ) {
				return (object) array( 'status' => 503 );
			}
			$args['media'] = $tmp;
			try {
				return $this->upload( $path, $args, $options );
			} finally {
				wp_delete_file( $tmp );
			}
		}
		if ( ! is_readable( $file ) ) {
			return (object) array( 'status' => 503 );
		}
		if ( empty( $options['chunkedUpload'] ) ) {
			$args['media'] = base64_encode( (string) file_get_contents( $file ) );
			return $this->request( $path, $args );
		}
		unset( $args['media'] );
		$args['total_bytes'] = filesize( $file );
		$init = $this->request( $path . '/initialize', $args );
		if ( empty( $init->data->id ) ) {
			return $init;
		}
		$path .= '/' . rawurlencode( $init->data->id );
		$stream = fopen( $file, 'rb' );
		if ( ! $stream ) {
			return (object) array( 'status' => 503 );
		}
		try {
			$index = 0;
			while ( ! feof( $stream ) ) {
				$chunk = fread( $stream, 1024 * 1024 );
				if ( false === $chunk ) {
					return (object) array( 'status' => 503 );
				}
				if ( '' !== $chunk ) {
					$result = $this->request( $path . '/append', array( 'segment_index' => $index++, 'media' => base64_encode( $chunk ) ) );
					if ( isset( $result->errors ) || isset( $result->status ) && $result->status >= 400 ) {
						return $result;
					}
				}
			}
		} finally {
			fclose( $stream );
		}
		return $this->request( $path . '/finalize', array() );
	}
}
