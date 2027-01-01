<?php
/**
 * The file that defines the class to manage Bluesky api request.
 *
 * A class that is used manipulate text content.
 *
 * @link       https://themeisle.com/
 * @since      9.3.0
 *
 * @package    Rop
 * @subpackage Rop/includes/admin/helpers
 */

/**
 * Class Rop_Bluesky_Api
 *
 * @phpstan-type RopBlueskyPost array{content: string, title?: string, post_url?: string, post_image?: string, mimetype?: array{type: string|false, ...}|'', ...}
 * @phpstan-type RopBlueskyBlob array{size: non-negative-int, ...}
 * @phpstan-type RopBlueskyCard array{'$type': 'app.bsky.embed.external', external: array{uri: non-falsy-string, title: string, description: '', thumb?: RopBlueskyBlob}}
 *
 * @since   9.3.0
 * @link    https://themeisle.com/
 */
class Rop_Bluesky_Api {

	/**
	 * Lexicon maxSize of a link card thumbnail, in bytes.
	 */
	const MAX_THUMB_BYTES = 1000000;

	/**
	 * Holds the API url.
	 *
	 * @var 'https://bsky.social/xrpc'
	 */
	private $api_url = 'https://bsky.social/xrpc';

	/**
	 * Holds the logger
	 *
	 * @since   9.3.0
	 * @access  protected
	 * @var     Rop_Logger $logger The logger handler.
	 */
	protected $logger;

	/**
	 * Why the last post was not shared, for the service. The values can come from the network.
	 *
	 * @var array{message: mixed, status: mixed}
	 */
	private $last_error = array(
		'message' => '',
		'status'  => 0,
	);

	/**
	 * Bluesky indentifier.
	 *
	 * @var string
	 */
	protected $identifier = '';

	/**
	 * Bluesky app password.
	 *
	 * @var string
	 */
	protected $password = '';

	/**
	 * Bluesky refresh token.
	 *
	 * @var string
	 */
	protected $refresh_token = '';

	/**
	 * Construct.
	 *
	 * @param string $identifier    Bluesky identifier.
	 * @param string $password      App password.
	 * @param string $refresh_token Refresh token.
	 */
	public function __construct( $identifier = '', $password = '', $refresh_token = '' ) {
		if ( empty( $identifier ) || empty( $password ) ) {
			return;
		}

		$this->logger        = new Rop_Logger();
		$this->identifier    = $identifier;
		$this->password      = $password;
		$this->refresh_token = $refresh_token;
	}

	/**
	 * Create a session with Bluesky.
	 *
	 * @param bool $update_token Whether to refresh the token or not.
	 *
	 * @return mixed|false
	 */
	public function create_session( $update_token = false ) {
		try {
			$response = wp_remote_post(
				"{$this->api_url}/com.atproto.server.createSession",
				array(
					'headers' => array(
						'Content-Type' => 'application/json',
						'timeout'      => 120,
					),
					'body'    => json_encode(
						array(
							'identifier' => $this->identifier,
							'password'   => $this->password,
						)
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				$this->logger->alert_error( 'Bluesky create session API Error: ' . $response->get_error_message() );
				$this->last_error = array(
					'message' => $response->get_error_message(),
					'status'  => 0,
				);
				return false;
			}

			$status   = wp_remote_retrieve_response_code( $response );
			$response = wp_remote_retrieve_body( $response );
			$this->logger->info( 'Bluesky create session API response: ' . print_r( $response, true ) );
			$response = json_decode( $response );

			if ( isset( $response->error ) ) {
				$this->logger->alert_error( 'Bluesky create session API Error: ' . print_r( $response, true ) );
				$this->last_error = array(
					'message' => $response->error,
					'status'  => $status,
				);
				return false;
			}

			if (
				! is_object( $response ) ||
				empty( $response->did ) ||
				empty( $response->accessJwt ) ||
				empty( $response->refreshJwt )
			) {
				$this->logger->alert_error( 'Bluesky create session API Error: Invalid response: ' . print_r( $response, true ) );
				return false;
			}

			if ( $update_token ) {
				$this->refresh_token = $response->refreshJwt;
				$rop_data            = get_option( 'rop_data' );

				$services  = $rop_data['services'];
				$matched_key = null;

				foreach ( $services as $key => $service ) {
					if ( isset( $service['id'] ) && $service['id'] === $response->did ) {
						$matched_key = $key;
						break;
					}
				}

				if ( $matched_key ) {
					$update_token = array(
						'services' => array(
							$matched_key => array(
								'credentials' => array(
									'identifier' => $this->identifier,
									'password'   => $this->password,
									'refreshJwt' => $this->refresh_token,
								),
							),
						),

					);

					$rop_updated_data = array_replace_recursive( $rop_data, $update_token );

					update_option( 'rop_data', $rop_updated_data );
				}
			}

			return $response;
		} catch ( \Exception $e ) {
			$this->logger->alert_error( 'Bluesky API Error: ' . $e->getMessage() );
			return false;
		}
	}

	/**
	 * Refresh session with Bluesky.
	 *
	 * @return mixed|false Decoded JSON response, or false on failure.
	 */
	public function refresh_session() {
		if ( empty( $this->refresh_token ) ) {
			return $this->create_session( true );
		}

		try {
			$response = wp_remote_post(
				"{$this->api_url}/com.atproto.server.refreshSession",
				array(
					'headers' => array(
						'Content-Type'  => 'application/json',
						'timeout'       => 120,
						'Authorization' => 'Bearer ' . $this->refresh_token,
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				$this->logger->alert_error( 'Bluesky refresh session API Error: ' . $response->get_error_message() );
				$this->last_error = array(
					'message' => $response->get_error_message(),
					'status'  => 0,
				);
				return false;
			}

			$response = wp_remote_retrieve_body( $response );
			$this->logger->info( 'Bluesky refresh session API response: ' . print_r( $response, true ) );
			$response = json_decode( $response );

			if ( isset( $response->error ) ) {
				return $this->create_session( true );
			}

			return $response;
		} catch ( \Exception $e ) {
			$this->logger->alert_error( 'Bluesky API Error: ' . $e->getMessage() );
			return false;
		}
	}

	/**
	 * Get user details.
	 *
	 * @param string $did The DID of the user.
	 * @param string $access_token Optional access token for authenticated requests.
	 *
	 * @return mixed|false
	 */
	public function get_user_details( $did, $access_token = '' ) {
		if ( empty( $did ) || empty( $access_token ) ) {
			$this->logger->alert_error( 'Bluesky get user details API Error: DID or access token is empty.' );
			return false;
		}

		try {
			$response = wp_remote_get(
				"{$this->api_url}/app.bsky.actor.getProfile?" . http_build_query( array( 'actor' => $did ) ),
				array(
					'headers' => array(
						'Content-Type' => 'application/json',
						'timeout'      => 120,
						'Authorization' => 'Bearer ' . $access_token,
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				$this->logger->alert_error( 'Bluesky get user details API Error: ' . $response->get_error_message() );
				return false;
			}

			$response = wp_remote_retrieve_body( $response );
			$response = json_decode( $response );
			$this->logger->info( 'Bluesky get user details API response: ' . print_r( $response, true ) );

			if ( isset( $response->error ) ) {
				$this->logger->alert_error( 'Bluesky create session API Error: ' . print_r( $response, true ) );
				return false;
			}

			return $response;
		} catch ( \Exception $e ) {
			$this->logger->alert_error( 'Bluesky API Error: ' . $e->getMessage() );
			return false;
		}
	}

	/**
	 * Create a post on Bluesky.
	 *
	 * @param string                 $did The DID of the user.
	 * @param RopBlueskyPost|array{} $post The post.
	 * @param 'text'|'link'|'image'  $post_type Type of the post.
	 * @param string                 $hashtags Optional hashtags for the post, as a space-prefixed string.
	 * @param string                 $access_token The access token for authenticated requests.
	 *
	 * @return mixed|false
	 * @since 9.3.0
	 * @throws Exception If the API request fails or returns an error.
	 */
	public function create_post( $did, $post, $post_type, $hashtags, $access_token = '' ) {
		if ( empty( $did ) || empty( $post ) || empty( $access_token ) ) {
			$this->logger->alert_error( 'Bluesky create post API Error: DID, content or access token is empty.' );
			return false;
		}

		try {
			$url = "{$this->api_url}/com.atproto.repo.createRecord";

			$headers = array(
				'Content-Type'  => 'application/json',
				'timeout'       => 120,
				'Authorization' => 'Bearer ' . $access_token,
			);

			$now  = gmdate( 'Y-m-d\TH:i:s\Z' );

			$text = $post['content'] . $hashtags;

			// Bluesky rejects records whose text exceeds 300 grapheme clusters.
			if ( function_exists( 'grapheme_substr' ) ) {
				$text = grapheme_substr( $text, 0, 300 );
			} else {
				$text = mb_substr( $text, 0, 300, 'UTF-8' );
			}

			$record = array(
				'$type'     => 'app.bsky.feed.post',
				'text'      => $text,
				'createdAt' => $now,
			);

			$facets = $this->generate_facets( $text );
			if ( ! empty( $facets ) ) {
				$record['facets'] = $facets;
			}

			$embed = $this->build_embed( $post, $post_type, $access_token );
			if ( ! empty( $embed ) ) {
				$record['embed'] = $embed;
			}

			$response = wp_remote_post(
				$url,
				array(
					'headers' => $headers,
					'body'    => json_encode(
						array(
							'repo'       => $did,
							'collection' => 'app.bsky.feed.post',
							'record'     => $record,
						)
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				$this->logger->alert_error( 'Bluesky create post API Error: ' . $response->get_error_message() );
				$this->last_error = array(
					'message' => $response->get_error_message(),
					'status'  => 0,
				);
				return false;
			}

			$status   = wp_remote_retrieve_response_code( $response );
			$response = wp_remote_retrieve_body( $response );
			$response = json_decode( $response );

			if ( isset( $response->error ) ) {
				$this->logger->alert_error( 'Bluesky create post API Error: ' . print_r( $response, true ) );
				$this->last_error = array(
					'message' => $response->error,
					'status'  => $status,
				);
				return false;
			}

			return $response;
		} catch ( \Exception $e ) {
			$this->logger->alert_error( 'Bluesky API Error: ' . $e->getMessage() );
			return false;
		}
	}

	/**
	 * Get why the last post was not shared.
	 *
	 * @return array{message: mixed, status: mixed} The error message, and the HTTP status when it is known.
	 */
	public function get_last_error(): array {
		return $this->last_error;
	}

	/**
	 * Build the record embed: a link card with the post image as its thumbnail, or an image embed when there is no link.
	 *
	 * @phpstan-param RopBlueskyPost $post
	 * @param array  $post The post.
	 * @param string $post_type    Type of the post.
	 * @param string $access_token The access token for authenticated requests.
	 * @phpstan-param 'text'|'link'|'image' $post_type
	 * @phpstan-param non-empty-string $access_token
	 *
	 * @return array{}|RopBlueskyCard|array{'$type': 'app.bsky.embed.images', images: array{array{alt: string, image: RopBlueskyBlob}}} The embed, or an empty array when there is nothing to embed.
	 */
	private function build_embed( array $post, string $post_type, string $access_token ): array {
		if ( ! in_array( $post_type, array( 'link', 'image' ), true ) ) {
			return array();
		}

		$embed = $this->get_external_post_url( $post );
		if ( 'link' === $post_type && empty( $embed ) ) {
			return array();
		}

		if ( empty( $post['post_image'] ) || empty( $post['mimetype']['type'] ) ) {
			return $embed;
		}

		$image_blob = $this->upload_blob( $access_token, $post['post_image'], $post['mimetype']['type'] );
		if ( false === $image_blob ) {
			return $embed;
		}

		if ( empty( $embed ) ) {
			return array(
				'$type'  => 'app.bsky.embed.images',
				'images' => array(
					array(
						'alt'   => isset( $post['title'] ) ? $post['title'] : '',
						'image' => $image_blob,
					),
				),
			);
		}

		// An oversized thumb makes createRecord reject the whole post.
		if ( $image_blob['size'] <= self::MAX_THUMB_BYTES ) {
			$embed['external']['thumb'] = $image_blob;
		}

		return $embed;
	}

	/**
	 * Generate facets for hashtags.
	 *
	 * @param string $text The text to parse.
	 *
	 * @return list<array{index: array{byteStart: int, byteEnd: int}, features: array{array{'$type': 'app.bsky.richtext.facet#tag', tag: string}}}>
	 */
	private function generate_facets( $text ) {
		$facets = array();
		preg_match_all( '/#\S+/', $text, $matches, PREG_OFFSET_CAPTURE );

		if ( ! empty( $matches[0] ) ) {
			foreach ( $matches[0] as $match ) {
				$hashtag = $match[0];
				$start   = $match[1];
				$end     = $start + strlen( $hashtag );

				$facets[] = array(
					'index'    => array(
						'byteStart' => $start,
						'byteEnd'   => $end,
					),
					'features' => array(
						array(
							'$type' => 'app.bsky.richtext.facet#tag',
							'tag'   => ltrim( $hashtag, '#' ),
						),
					),
				);
			}
		}

		return $facets;
	}

	/**
	 * Upload a blob to Bluesky.
	 *
	 * @param string $access_token The access token for authenticated requests.
	 * @param string $image        The image URL.
	 * @param string $mime         The MIME type of the image.
	 * @return RopBlueskyBlob|false
	 */
	public function upload_blob( $access_token, $image, $mime ) {
		if ( empty( $access_token ) || empty( $image ) || empty( $mime ) ) {
			$this->logger->alert_error( 'Bluesky upload blob Error: access token or image body is empty.' );
			return false;
		}

		try {
			$data = $this->get_image_blob_from_url( $image );

			if ( false === $data ) {
				$this->logger->alert_error( 'Bluesky upload blob Error: Failed to fetch image blob from URL.' );
				return false;
			}

			$upload_response = wp_remote_post(
				"{$this->api_url}/com.atproto.repo.uploadBlob",
				array(
					'headers' => array(
						'Content-Type'  => $mime,
						'Authorization' => 'Bearer ' . $access_token,
					),
					'body'    => $data,
				)
			);

			if ( is_wp_error( $upload_response ) ) {
				$this->logger->alert_error( 'Bluesky upload blob Error: ' . $upload_response->get_error_message() );
				return false;
			}

			$blob_data = json_decode( wp_remote_retrieve_body( $upload_response ), true );

			if ( empty( $blob_data['blob'] ) ) {
				$this->logger->alert_error( 'Bluesky upload blob Error: No blob returned from upload.' );
				return false;
			}

			return $blob_data['blob'];
		} catch ( \Exception $e ) {
			$this->logger->alert_error( 'Bluesky upload blob Error: ' . $e->getMessage() );
			return false;
		}
	}

	/**
	 * Fetch image binary data from a URL.
	 *
	 * @param string $image_url The image URL.
	 *
	 * @return non-falsy-string|false Image binary data, or false when the request fails or the response is not an image.
	 */
	public function get_image_blob_from_url( $image_url ) {
		if ( empty( $image_url ) ) {
			$this->logger->alert_error( 'Bluesky get image blob Error: image URL is empty.' );
			return false;
		}

		$response = wp_remote_get( $image_url, array( 'timeout' => 30 ) );

		if ( is_wp_error( $response ) ) {
			$this->logger->alert_error( 'Bluesky get image blob Error: ' . $response->get_error_message() );
			return false;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			$this->logger->alert_error( 'Bluesky get image blob Error: Unexpected response code ' . $code . '.' );
			return false;
		}

		$content_type = wp_remote_retrieve_header( $response, 'content-type' );
		if ( ! is_string( $content_type ) || 0 !== stripos( $content_type, 'image/' ) ) {
			$this->logger->alert_error( 'Bluesky get image blob Error: The URL did not return an image.' );
			return false;
		}

		$body = wp_remote_retrieve_body( $response );

		if ( empty( $body ) ) {
			$this->logger->alert_error( 'Bluesky get image blob Error: Empty body.' );
			return false;
		}

		return $body;
	}

	/**
	 * Construct the embed object for an external post URL.
	 *
	 * @param RopBlueskyPost $post The post data.
	 * @return array{}|RopBlueskyCard The embed object for the external post URL, or an empty array when the post has no URL.
	 */
	private function get_external_post_url( $post ) {
		if ( empty( $post['post_url'] ) ) {
			return array();
		}

		return array(
			'$type'   => 'app.bsky.embed.external',
			'external' => array(
				'uri'         => $post['post_url'],
				'title'       => isset( $post['title'] ) ? $post['title'] : '',
				'description' => '',
			),
		);
	}
}
