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
		if ( 200 !== wp_remote_retrieve_response_code( $response ) || empty( $data['access_token'] ) || empty( $data['refresh_token'] ) || empty( $data['expires_in'] ) ) {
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
	 * Rotate the stored pair before continuing.
	 *
	 * @return bool
	 */
	private function refresh() {
		$id = 'twitter_' . $this->credentials['x_user_id'];
		// ponytail: serialize refreshes for 30 seconds, twice the token request timeout.
		$lock = 'rop_x_refresh_' . $id;
		// A concurrent run may be rotating the pair: wait for it, then re-read below.
		for ( $i = 0; get_transient( $lock ) && $i < 5; $i++ ) {
			sleep( 1 );
		}
		if ( get_transient( $lock ) ) {
			return false;
		}
		set_transient( $lock, 1, 30 );
		try {
			$model = new Rop_Services_Model();
			$service = $model->get_authenticated_services( 'twitter' )[ $id ] ?? array();
			$current = $service['credentials'] ?? array();
			if ( empty( $current['refresh_token'] ) ) {
				return false;
			}
			if ( $current['refresh_token'] !== $this->credentials['refresh_token'] && $current['expires_at'] > time() + 300 ) {
				$this->credentials = $current;
				return true;
			}
			$pair = self::token( $current, array( 'grant_type' => 'refresh_token', 'refresh_token' => $current['refresh_token'] ) );
			if ( $pair ) {
				$this->credentials = array_merge( $current, $pair );
				$service['credentials'] = $this->credentials;
				( new Rop_Services_Model() )->add_authenticated_service( array( $id => $service ) );
				$saved = ( new Rop_Services_Model() )->get_authenticated_services( 'twitter' );
				if ( ( $saved[ $id ]['credentials']['refresh_token'] ?? '' ) === $pair['refresh_token'] ) {
					return true;
				}
			}
			( new Rop_Logger() )->alert_error( __( 'Token refresh failed. Please reconnect your X account.', 'tweet-old-post' ) );
			return false;
		} finally {
			delete_transient( $lock );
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
		if ( $this->credentials['expires_at'] <= time() + 300 && ! $this->refresh() ) {
			return (object) array( 'status' => 503 );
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
					'body' => null === $body ? null : wp_json_encode( (object) $body ),
				)
			);
			if ( 401 !== wp_remote_retrieve_response_code( $response ) || $retry || ! $this->refresh() ) {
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
		return $this->request( 'media/upload?command=STATUS&media_id=' . rawurlencode( $id ) );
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
			require_once ABSPATH . 'wp-admin/includes/file.php'; // @phpstan-ignore requireOnce.fileNotFound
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
