<?php
/**
 * The file that defines the class in charge of
 * preparing the queue post format.
 *
 * A class that is used to format the content with respect to post format options.
 *
 * @link       https://themeisle.com/
 * @since      8.0.0
 *
 * @package    Rop
 * @subpackage Rop/includes/admin/helpers
 */

/**
 * Class Rop_Post_Format_Helper
 *
 * @since   8.0.0
 * @link    https://themeisle.com/
 *
 * @phpstan-import-type RopPostFormat from Rop_Post_Format_Model
 *
 * The post details that every service receives in share(). Built by get_formated_object(),
 * then passed through the rop_formatted_post_object filter, so the shape stays open.
 *
 * @phpstan-type RopPostDetails array{
 *     post_id: mixed,
 *     title: string,
 *     account_id: string|false,
 *     service: string,
 *     content: mixed,
 *     hashtags: mixed,
 *     post_url: mixed,
 *     post_image?: string,
 *     mimetype: array{ext: string|false, type: string|false}|'',
 *     short_url: mixed,
 *     short_url_service: mixed,
 *     post_with_image: mixed,
 *     shortner_credentials: mixed,
 *     ...
 * }
 */
class Rop_Post_Format_Helper {

	/**
	 * Stores the post format options if not false.
	 *
	 * @since   8.0.0
	 * @access  private
	 * @var RopPostFormat|array{}|false $post_format The post format options or false.
	 */
	private $post_format = false;
	/**
	 * Stores the account id.
	 *
	 * @since   8.0.0
	 * @access  private
	 * @var string|false $account_id The account id used.
	 */
	private $account_id = false;

	/**
	 * When variations exist, the message build_content function is ran first
	 * This will set the number of variation.
	 * We will store that number in this variable and get the variation image
	 * Attached to the message.
	 *
	 * @since 8.4.4
	 * @access private
	 * @var int|null $sequential_index The variation index used for images
	 */
	private $sequential_index = null;

	/**
	 * Formats an object from the post data for sharing.
	 *
	 * @since   8.0.0
	 * @access  public
	 *
	 * @param   int      $post_id The post ID.
	 * @param   string|0 $account_id The post account id, or 0 to use the post format already set.
	 *
	 * @return RopPostDetails|array{} Empty when no account is given and no post format is set.
	 */
	public function get_formated_object( $post_id, $account_id = 0 ) {
		if ( ! empty( $account_id ) ) {
			$this->set_post_format( $account_id );
		} else {
			if ( empty( $this->post_format ) ) {
				return array();
			}
		}

		if ( function_exists( 'icl_object_id' ) || class_exists( 'TRP_Translate_Press' ) ) {
			$selector = new Rop_Posts_Selector_Model;
			$post_id  = $selector->rop_wpml_id( $post_id, $this->account_id );
		}

		$service                            = $this->get_service();
		$content                            = $this->build_content( $post_id );
		$filtered_post                      = array();
		$filtered_post['post_id']           = $post_id;
		$filtered_post['title']             = html_entity_decode( $this->get_translate_content( get_the_title( $post_id ) ) );
		$filtered_post['account_id']        = $this->account_id;
		$filtered_post['service']           = $service;
		$filtered_post['content']           = apply_filters( 'rop_content_filter', $content['display_content'], $post_id, $account_id, $service );
		$filtered_post['hashtags']          = $content['hashtags'];
		$filtered_post['post_url']          = $this->build_url( $post_id );
		$filtered_post['post_image']        = $this->build_image( $post_id );
		$filtered_post['mimetype']          = empty( $filtered_post['post_image'] ) ? '' : wp_check_filetype( $filtered_post['post_image'] );
		$filtered_post['short_url']         = $this->post_format['short_url'];
		$filtered_post['short_url_service'] = ( $this->post_format['short_url'] ) ? $this->post_format['short_url_service'] : '';
		$filtered_post['post_with_image']   = $this->post_format['image'];

		$filtered_post['shortner_credentials'] = ( isset( $this->post_format['shortner_credentials'] ) ) ? $this->post_format['shortner_credentials'] : array();

		return apply_filters( 'rop_formatted_post_object', $filtered_post, $post_id, $this->account_id );
	}

	/**
	 * Assign the post format settings.
	 *
	 * @since   8.0.0
	 * @access  public
	 *
	 * @param   string $account_id The account ID.
	 *
	 * @return void
	 */
	public function set_post_format( $account_id ) {
		$parts             = explode( '_', $account_id );
		$service           = $parts[0];
		$post_format_model = new Rop_Post_Format_Model( $service );
		$this->account_id  = $account_id;
		$this->post_format = $post_format_model->get_post_format( $account_id );
	}

	/**
	 * Get the post format settings.
	 *
	 * @access  public
	 *
	 * @return RopPostFormat|array{}|false
	 */
	public function get_post_format() {
		return $this->post_format;
	}

	/**
	 * Get service by account name.
	 *
	 * @return string Service slug.
	 */
	private function get_service() {
		$parts   = explode( '_', $this->account_id );
		$service = $parts[0];

		return $service;
	}

	/**
	 * Utility method to prepare the content based on the post format settings.
	 *
	 * @since   8.0.0
	 * @access  public
	 *
	 * @param   int $post_id The post object.
	 *
	 * @return array{display_content: string, hashtags: string}
	 */
	public function build_content( $post_id ) {
		$default_content = array(
			'display_content' => '',
			'hashtags'        => '',
		);
		$content_helper  = new Rop_Content_Helper();
		$max_length      = (int) $this->post_format['maximum_length'];

		if ( class_exists( 'Rop_Pro_Post_Format_Helper' ) && 0 < apply_filters( 'rop_pro_plan', -1 ) ) {
			$pro_format_helper = new Rop_Pro_Post_Format_Helper;

			if ( method_exists( $pro_format_helper, 'set_content_helper' ) ) {
				$pro_format_helper->set_content_helper( $content_helper );
				$pro_format_helper->set_post_format( $this->post_format );
			}
		}

		/**
		 * Content edited through queue.
		 */

		$custom_content = get_post_meta( $post_id, '_rop_edit_' . md5( $this->account_id ), true );
		if ( ! empty( $custom_content ) ) {
			$share_content = isset( $custom_content['text'] ) ? $custom_content['text'] : '';
			if ( isset( $pro_format_helper ) ) {
				$share_content = $pro_format_helper->rop_replace_magic_tags( $share_content, $post_id );
			}
			if ( ! empty( $share_content ) ) {

				$share_content = $this->remove_divi_shortcodes( $share_content );
				$share_content = $content_helper->token_truncate( $share_content, $max_length );

				$default_content['display_content'] = $share_content;
				return $default_content;
			}
		}

		$settings = new Rop_Settings_Model();
		$general_settings = $settings->get_settings();

		/**
		 * Check custom messages(share variations) if exists.
		 */
		$custom_messages = get_post_meta( $post_id, 'rop_custom_messages_group', true );

		// If share variations exist for this post and the option to use them is turned on
		if (
			! empty( $custom_messages ) &&
			! empty( $general_settings['custom_messages'] ) &&
			empty( $this->post_format['override_share_variations'] )
		) {

			$custom_messages_share_order = $settings->get_custom_messages_share_order();

			if ( $custom_messages_share_order ) {
				$sequential_account_index = get_post_meta( $post_id, 'rop_variation_index', true );

				if ( ! is_array( $sequential_account_index ) ) {
					$sequential_account_index = array();
				}
				$sequential_index = ( ! empty( $sequential_account_index ) && isset( $sequential_account_index[ $this->account_id ] ) ) ? absint( $sequential_account_index[ $this->account_id ] ) : 0;

				$share_content          = $custom_messages[ $sequential_index ]['rop_custom_description'];
				$this->sequential_index = $sequential_index; // Will be used to get the variation image

				$new_index = $sequential_index + 1;
				$count     = count( $custom_messages ) - 1;

				if ( $new_index <= $count ) {
					$sequential_account_index[ $this->account_id ] = $new_index;
					update_post_meta( $post_id, 'rop_variation_index', $sequential_account_index );
				} else {
					unset( $sequential_account_index[ $this->account_id ] );
					update_post_meta( $post_id, 'rop_variation_index', $sequential_account_index );
				}
			} else {
				$messages_count = count( $custom_messages );
				$random_index   = 0;
				if ( $messages_count > 1 ) {
					$random_index = rand( 0, ( $messages_count - 1 ) );
				}
				$this->sequential_index = $random_index; // Will be used to get the variation image
				$share_content          = $custom_messages[ $random_index ]['rop_custom_description'];
			}

			if ( isset( $pro_format_helper ) ) {
				$share_content = $pro_format_helper->rop_replace_magic_tags( $share_content, $post_id );
			}

			$share_content = $this->remove_divi_shortcodes( $share_content );
			$share_content = $content_helper->token_truncate( $share_content, $max_length );

			$default_content['display_content'] = $share_content;
			return $default_content;
		}

		if ( empty( $this->post_format ) ) {
			return $default_content;
		}
		/**
		 * Generate content based on the post format settings.
		 */

		$base_content = $this->build_base_content( $post_id );
		$result       = $this->make_hashtags( $base_content, $content_helper, $post_id );

		$result['content'] = $this->remove_divi_shortcodes( $result['content'] );

		$base_content  = $content_helper->token_truncate( $result['content'], $max_length );
		$custom_length = $this->get_custom_length();

		$hashtags = $result['hashtags'];
		$size     = $max_length - ( $this->string_length( $hashtags ) ) - $custom_length;
		if ( $size <= 0 ) {
			$size = $max_length;
		}
		$service = $this->get_service();
		if ( 'twitter' === $service && $this->post_format['include_link'] ) {
			$size = $size - 24;
		}
		$base_content = $content_helper->token_truncate( $base_content, $size );

		$base_content = $this->append_custom_text( $base_content, $post_id );
		/**
		 * Adds safe check for content length.
		 */
		$response = array(
			'display_content' => $content_helper->token_truncate( $base_content, $max_length ),
			'hashtags'        => $hashtags,
		);

		return $response;

	}

	/**
	 * Creates the base content as specified by the post format option.
	 *
	 * @since   8.0.0
	 * @access  private
	 *
	 * @param   int $post_id The post object.
	 *
	 * @return mixed|string
	 */
	private function build_base_content( $post_id ) {

		$post_title = apply_filters( 'rop_share_post_title', $this->get_translate_content( get_the_title( $post_id ) ), $post_id );
		$post_title = html_entity_decode( $post_title );

		$post_content = apply_filters( 'rop_share_post_content', $this->get_translate_content( get_post_field( 'post_content', $post_id ) ), $post_id );
		$content      = '';
		$post_format  = $this->post_format['post_content'];

		// Guards against PRO options being used when the license is expired.
		if ( 'custom_content' === $post_format ) {
			$global_settings = new Rop_Global_Settings();
			if ( 0 <= $global_settings->license_type() ) {
				$post_format = 'post_title';
			}
		}

		switch ( $post_format ) {
			case 'post_title':
				$content = $post_title;
				break;
			case 'post_content':
				$content = $post_content;
				break;
			case 'post_title_content':
				$content = $post_title . apply_filters( 'rop_title_content_separator', ' ' ) . $post_content;
				break;
			case 'post_excerpt':
				$excerpt = get_post_field( 'post_excerpt', $post_id );
				// If the excerpt is empty let's fallback to the post content
				if ( ! empty( $excerpt ) ) {
					$content = $excerpt;
				} else {
					$content = $post_content;
				}
				$content = $this->get_translate_content( $content );
				break;
			case 'custom_field':
				$content = $this->get_custom_field_value( $post_id, $this->post_format['custom_meta_field'] );
				$content = $this->get_translate_content( $content );
				break;
			case 'custom_content':
				$content = '';
				break;
			case 'yoast_seo_title':
				if ( function_exists( 'YoastSEO' ) ) {
					// See https://developer.yoast.com/blog/yoast-seo-14-0-using-yoast-seo-surfaces/
					$content = YoastSEO()->meta->for_post( $post_id )->title;
				} else {
					$content = $post_title;
				}
				$content = $this->get_translate_content( $content );
				break;
			case 'yoast_seo_description':
				if ( function_exists( 'YoastSEO' ) ) {
					$content = YoastSEO()->meta->for_post( $post_id )->description;
				} else {
					$content = $post_content;
				}
				// This is empty if user doesn't add a custom description
				// So lets fall back to post content
				if ( empty( $content ) ) {
					$content = $post_content;
				}
				$content = $this->get_translate_content( $content );
				break;
			case 'yoast_seo_title_description':
				if ( function_exists( 'YoastSEO' ) ) {
					$title       = YoastSEO()->meta->for_post( $post_id )->title;
					$description = YoastSEO()->meta->for_post( $post_id )->description;

					// This is empty if user doesn't add a custom description
					// So lets fall back to post content
					if ( empty( $description ) ) {
						$description = $post_content;
					}

					$content = $title . ' ' . $description;
				} else {
					$content = $post_title . apply_filters( 'rop_title_content_separator', ' ' ) . $post_content;
				}
				$content = $this->get_translate_content( $content );
				break;
			default:
				$content = $post_title;
				break;
		}

		$content = strip_shortcodes( $content );
		$content = wp_strip_all_tags( html_entity_decode( $content, ENT_QUOTES ) );

		$content = trim( $content );
		$content = $this->remove_divi_shortcodes( $content );

		return $content;
	}

	/**
	 * Utility method to retrieve custom values from post.
	 *
	 * @since   8.0.0
	 * @access  public
	 *
	 * @param   int    $post_id The post ID.
	 * @param   string $field_key The field key name.
	 *
	 * @return mixed
	 */
	public function get_custom_field_value( $post_id, $field_key ) {
		if ( empty( $field_key ) ) {
			return '';
		}

		return get_post_meta( $post_id, $field_key, true );
	}

	/**
	 * Utility method to append custom content if specified by the post format option.
	 *
	 * @since   8.0.0
	 * @access  private
	 *
	 * @return int<0, max>
	 */
	private function get_custom_length() {
		if ( empty( $this->post_format['custom_text'] ) ) {
			return 0;
		}

		return $this->string_length( $this->post_format['custom_text'] ) + 1; // For the extra space

	}

	/**
	 * Wrapper around strlen/mb_strlen for string length.
	 *
	 * @param string $string String to check.
	 *
	 * @return int<0, max> String length.
	 */
	public function string_length( $string ) {
		if ( function_exists( 'mb_strlen' ) ) {
			return mb_strlen( $string );
		}

		return strlen( $string );
	}

	/**
	 * Utility method to filter content and generate hashtags as specified by the post format options.
	 *
	 * @since   8.0.0
	 * @access  private
	 *
	 * @param   string             $content The content to filter.
	 * @param   Rop_Content_Helper $content_helper The content helper class. Used for processing.
	 * @param   int                $post The post object.
	 *
	 * @return array{hashtags_length: int, hashtags: string, content: string}
	 */
	private function make_hashtags( $content, Rop_Content_Helper $content_helper, $post ) {
		$hashtags_length = intval( $this->post_format['hashtags_length'] );
		if ( empty( $hashtags_length ) ) {
			return array(
				'hashtags_length' => 0,
				'hashtags'        => '',
				'content'         => $content,
			);
		}
		switch ( $this->post_format['hashtags'] ) {
			case 'common-hashtags':
				$result = $this->get_common_hashtags();
				break;
			case 'categories-hashtags':
				$result = $this->get_categories_hashtags( $post );
				break;
			case 'tags-hashtags':
				$result = $this->get_tags_hashtags( $post );
				break;
			case 'custom-hashtags':
				$result = $this->get_custom_hashtags( $post );
				break;
			default: // no-hashtags
				$result = array();
				break;
		}// End switch().

		if ( empty( $result ) ) {
			return array(
				'hashtags_length' => 0,
				'hashtags'        => '',
				'content'         => $content,
			);
		}
		$result   = $this->clean_hashtags( $result );
		$hashtags = '';
		$result   = array_filter( $result, fn( $value ) => $this->string_length( $value ) > 0 );
		$result   = array_map(
			function ( $value ) {
				return str_replace( '#', '', $value );
			},
			$result
		);

		$service = $this->get_service();

		foreach ( $result as $hashtag ) {
			if ( $content_helper->mark_hashtags( $content, $hashtag ) !== false && 'tumblr' !== $service ) { // if the hashtag exists in $content
				$content = $content_helper->mark_hashtags( $content, $hashtag ); // simply add a # there
				$hashtags_length --; // subtract 1 for the # we added to $content
			} elseif ( $this->string_length( $hashtag . $hashtags ) <= $hashtags_length || $hashtags_length == 0 ) {
				$hashtags = $hashtags . ' #' . preg_replace( '/-/', '', $hashtag );
			}
		}

		return array(
			'hashtags_length' => $hashtags_length,
			'hashtags'        => $hashtags,
			'content'         => $content,
		);

	}

	/**
	 * Utility method to generate the common hashtags.
	 *
	 * @since   8.0.0
	 * @access  private
	 *
	 * @return non-empty-list<string>
	 */
	private function get_common_hashtags() {
		return explode( ',', str_replace( ' ', ',', $this->post_format['hashtags_common'] ) );
	}

	/**
	 * Utility method to generate the categories hashtags.
	 *
	 * @since   8.0.0
	 * @access  private
	 *
	 * @param   int $post_id The post object.
	 *
	 * @return array<string>
	 */
	private function get_categories_hashtags( $post_id ) {

		if ( class_exists( 'Rop_Pro_Post_Format_Helper' ) && 0 < apply_filters( 'rop_pro_plan', -1 ) ) {
			$pro_format_helper = new Rop_Pro_Post_Format_Helper;
		}

		if ( ! isset( $pro_format_helper ) ) {
			$post_categories = get_the_category( $post_id );
			if ( empty( $post_categories ) ) {
				return array();
			}

			return wp_list_pluck( $post_categories, 'name' );
		} else {
			return $pro_format_helper->pro_get_categories_hashtags( $post_id );
		}

	}

	/**
	 * Utility method to generate the tags hashtags.
	 *
	 * @since   8.0.0
	 * @access  private
	 *
	 * @param   int $post_id The post object.
	 *
	 * @return array<string>
	 */
	private function get_tags_hashtags( $post_id ) {

		if ( class_exists( 'Rop_Pro_Post_Format_Helper' ) && 0 < apply_filters( 'rop_pro_plan', -1 ) ) {
			$pro_format_helper = new Rop_Pro_Post_Format_Helper;
		}

		if ( ! isset( $pro_format_helper ) ) {
			$tags = wp_get_post_tags( $post_id );
			if ( empty( $tags ) ) {
				return array();
			}

			return wp_list_pluck( $tags, 'name' );
		} else {
			return $pro_format_helper->pro_get_tags_hashtags( $post_id );
		}

	}

	/**
	 * Utility method to generate the custom hashtags.
	 *
	 * @since   8.0.0
	 * @access  private
	 *
	 * @param   int $post_id The post object.
	 *
	 * @return list<string>
	 */
	private function get_custom_hashtags( $post_id ) {

		if ( empty( $this->post_format['hashtags_custom'] ) ) {

			return array();
		}

		$hashtag = get_post_meta( $post_id, $this->post_format['hashtags_custom'], true );
		// split custom hashtags by space or pound sign
		$hashtag = preg_split( '/\s|#/', $hashtag );

		if ( empty( $hashtag ) ) {
			return array();
		}

		return $hashtag;
	}

	/**
	 * Removes certain characters from hashtags.
	 *
	 * @since   8.1.0
	 * @access  private
	 *
	 * @param   array<string>|string $hashtags The hashtags to clean.
	 *
	 * @return array<string>
	 */
	private function clean_hashtags( $hashtags ) {
		// WP terms with > and < are stored as entities
		if ( is_string( $hashtags ) ) {
			$hashtags = array( $hashtags );
		}
		if ( empty( $hashtags ) ) {
			return array();
		}
		$hashtags = array_map(
			function ( $value ) {
				// The invisible parts of an emoji count as marks and joiners, so they would stay in the hashtag. A joiner after a letter or mark is part of the word.
				$value = (string) preg_replace( '/[\x{fe0e}\x{fe0f}\x{20e3}]\x{200d}?|(?<![\p{L}\p{M}])\x{200d}/u', '', $value );
				preg_match_all( Rop_Post_Format_Helper::valid_hashtag_regex(), $value, $matches );

				if ( ! isset( $matches[2] ) || empty( $matches[2] ) ) {
					return '';
				}

				return implode( '', $matches[2] );
			},
			$hashtags
		);

		return $hashtags;
	}

	/**
	 * Get matching hashtag regex.
	 * Based on https://github.com/ngnpope/twitter-text-php
	 *
	 * @return non-falsy-string Regex pattern.
	 * @phpstan-pure
	 */
	public static function valid_hashtag_regex() {
		// Letters and marks of every script, plus the joiners and punctuation that twitter-text allows inside a hashtag.
		$letters = '_\p{L}\p{M}\x{200c}\x{200d}\x{05be}\x{05f3}\x{05f4}\x{309b}\x{309c}\x{3003}\x{0f0b}\x{0f0c}\x{a67e}';
		// Full-width digits count as letters here, so a tag can consist of them.
		$letters .= '\x{ff10}-\x{ff19}';

		$tmp['hashtag_alpha']        = '[' . $letters . ']';
		$tmp['hashtag_alphanumeric'] = '[\p{Nd}' . $letters . ']';
		$tmp['hashtag_boundary']     = '(?:\A|\z|[^&\p{Nd}' . $letters . '])';

		$tmp['hashtag'] = '(' . $tmp['hashtag_boundary'] . ')(' . $tmp['hashtag_alphanumeric'] . '*' . $tmp['hashtag_alpha'] . $tmp['hashtag_alphanumeric'] . '*)';

		$valid_hashtag = '/' . $tmp['hashtag'] . '(?=(.*|$))/iu';

		return $valid_hashtag;
	}

	/**
	 * Utility method to append custom content if specified by the post format option.
	 *
	 * @since   8.0.0
	 * @access  private
	 *
	 * @param   string $content The content to use.
	 * @param   int    $post_id The post ID.
	 *
	 * @return string
	 */
	private function append_custom_text( $content, $post_id ) {

		if ( class_exists( 'Rop_Pro_Post_Format_Helper' ) && 0 < apply_filters( 'rop_pro_plan', -1 ) ) {
			$pro_format_helper = new Rop_Pro_Post_Format_Helper;

			if ( method_exists( $pro_format_helper, 'set_content_helper' ) ) {
				$pro_format_helper->set_content_helper( new Rop_Content_Helper() );
				$pro_format_helper->set_post_format( $this->post_format );
			}
			$this->post_format['custom_text'] = $pro_format_helper->rop_replace_magic_tags( $this->post_format['custom_text'], $post_id );
		}

		if ( empty( $this->post_format['custom_text'] ) ) {
			return $content;
		}

		if ( 'custom_content' === $this->post_format['post_content'] ) {
			return $this->post_format['custom_text'];
		}

		switch ( $this->post_format['custom_text_pos'] ) {
			case 'beginning':
				$content = $this->post_format['custom_text'] . ' ' . $content;
				break;
			default:
				$content = $content . ' ' . $this->post_format['custom_text'];
				break;
		}

		return $content;
	}

	/**
	 * Method to build the URL for a given post object.
	 *
	 * @since   8.0.0
	 * @access  public
	 *
	 * @param   int $post_id The post ID.
	 *
	 * @return mixed
	 */
	public function build_url( $post_id ) {
		$include_link = (bool) $this->post_format['include_link'];
		if ( ! $include_link ) {
			return '';
		}

		$url_post_id = $post_id;

		/*
		 * WPML stores every translation as its own post (with its own slug and
		 * language), so the link must be built from the post id translated to the
		 * account's language. Rewriting only the URL's language afterwards would
		 * keep the original slug and produce links like /fr/{wrong-language-slug}.
		 * See issue #556.
		 */
		if ( function_exists( 'icl_object_id' ) ) {
			$selector    = new Rop_Posts_Selector_Model;
			$url_post_id = $selector->rop_wpml_id( $post_id, $this->account_id );
		}

		if ( $this->post_format['short_url'] && $this->post_format['short_url_service'] === 'wp_short_url' ) {
			$post_url = wp_get_shortlink( $url_post_id );
		} else {
			$post_url = get_permalink( $url_post_id );
		}

		/*
		 * TranslatePress keeps a single post id across languages, so here the
		 * language-specific URL has to be derived from the permalink itself.
		 */
		if ( class_exists( 'TRP_Translate_Press' ) ) {
			$selector = new Rop_Posts_Selector_Model;
			$post_url = $selector->rop_wpml_link( $post_url, $this->account_id );
		}

		if ( isset( $this->post_format['url_from_meta'] ) && $this->post_format['url_from_meta'] && isset( $this->post_format['url_meta_key'] ) && ! empty( $this->post_format['url_meta_key'] ) ) {
			preg_match_all( '#\bhttps?://[^\s()<>]+(?:\([\w\d]+\)|([^[:punct:]\s]|/))#', get_post_meta( $post_id, $this->post_format['url_meta_key'], true ), $match );
			if ( isset( $match[0][0] ) ) {
				$post_url = trim( $match[0][0] );
			}
		}

		if ( get_post_type( $post_id ) === 'attachment' ) {

			$parent_id = wp_get_post_parent_id( $post_id );
			// If attachment was not uploaded to a post set the URL as site homepage
			if ( empty( $parent_id ) ) {
				$post_url = apply_filters( 'rop_attachment_no_parent', get_site_url(), $post_id );
			} else {
				$post_url = get_permalink( $parent_id );
			}
		}

		$post_url        = apply_filters( 'rop_raw_post_url', $post_url, $post_id );
		$global_settings = new Rop_Global_Settings();

		if ( $global_settings->license_type() <= 0 ) {
			$post_url = $this->rop_prepare_utm_link( $post_url, true );
		}

		if ( $global_settings->license_type() > 0 ) {
			$post_url = $this->rop_prepare_utm_link( $post_url, false );
		}

		return $post_url;
	}

	/**
	 * Method to add the UTM tags to the post URL.
	 *
	 * @since   8.6.0
	 * @access  public
	 *
	 * @param   string $post_url The post url.
	 * @param   bool   $free Whether this is a free plan.
	 *
	 * @return string
	 */
	public function rop_prepare_utm_link( $post_url, $free = true ) {

		$settings_model  = new Rop_Settings_Model();

		if ( $settings_model->get_ga_tracking() ) {

			if ( $free ) {

				$params                 = array();
				$params['utm_source']   = 'ReviveOldPost';
				$params['utm_medium']   = 'social';
				$params['utm_campaign'] = 'ReviveOldPost';
				$post_url               = add_query_arg( $params, $post_url );

			} else {

				$utm_source   = $this->get_utm_tags( 'utm_campaign_source' );
				$utm_medium   = $this->get_utm_tags( 'utm_campaign_medium' );
				$utm_campaign = $this->get_utm_tags( 'utm_campaign_name' );

				$params                 = array();
				$params['utm_source']   = empty( $utm_source ) ? 'ReviveOldPost' : $utm_source;
				$params['utm_medium']   = empty( $utm_medium ) ? 'social' : $utm_medium;
				$params['utm_campaign'] = empty( $utm_campaign ) ? 'ReviveOldPost' : $utm_campaign;
				$post_url               = empty( $post_url ) ? '' : add_query_arg( $params, $post_url );

			}
		}

		return $post_url;

	}

	/**
	 * Gets UTM tags
	 *
	 * @since   8.1.0
	 * @access  public
	 *
	 * @param   'utm_campaign_source'|'utm_campaign_medium'|'utm_campaign_name' $tag The UTM tag to pull.
	 *
	 * @return string
	 */
	public function get_utm_tags( $tag ) {
		return $this->set_utm_tags( $tag );
	}

	/**
	 * Sets UTM tags
	 *
	 * @since   8.1.0
	 * @access  public
	 *
	 * @param   'utm_campaign_source'|'utm_campaign_medium'|'utm_campaign_name' $tag The UTM tag to set from get_utm_tags().
	 *
	 * @return string
	 */
	public function set_utm_tags( $tag ) {
		$tags = array();

		$tags['utm_campaign_source'] = $this->get_service();
		$tags['utm_campaign_medium'] = $this->post_format['utm_campaign_medium'];
		$tags['utm_campaign_name']   = $this->post_format['utm_campaign_name'];

		return urlencode( $tags[ $tag ] );
	}

	/**
	 * Get post image share url.
	 *
	 * @param int $post_id Id of the post.
	 *
	 * @return string Post share img, empty when the post has no image URL.
	 */
	public function build_image( $post_id ) {
		$custom_content = get_post_meta( $post_id, '_rop_edit_' . md5( $this->account_id ), true );
		if ( ! empty( $custom_content ) ) {
			$share_image = isset( $custom_content['image'] ) ? $custom_content['image'] : '';
			if ( ! empty( $share_image ) ) {
				return $share_image;
			}
		}

		$image = '';

		if ( class_exists( 'Jetpack_Photon' ) ) {
			// Disable Jetpack Photon filter.
			$photon_bypass = remove_filter( 'image_downsize', array( Jetpack_Photon::instance(), 'filter_image_downsize' ) );
		}

		/**
		 * Check custom images(share variations) if exists.
		 */
		$custom_images = get_post_meta( $post_id, 'rop_custom_images_group', true );
		if ( ! empty( $custom_images ) && ! is_null( $this->sequential_index ) ) {
			/**
			 * The variable $this->sequential_index gets its value from
			 *
			 * @see Rop_Post_Format_Helper::build_content()
			 */
			if ( isset( $custom_images[ $this->sequential_index ], $custom_images[ $this->sequential_index ]['rop_custom_image'] ) ) {
				$image_id = $custom_images[ $this->sequential_index ]['rop_custom_image'];
				if ( is_numeric( $image_id ) ) {
					$image = wp_get_attachment_url( absint( $image_id ) );
					if ( ! empty( $image ) ) {
						$this->sequential_index = null;
					}
				}
			}
		}

		if ( empty( $image ) ) {
			// Get image from featured image, if attachment post type (Video or image); get attachment URL.
			if ( get_post_type( $post_id ) === 'attachment' ) {
				$image = wp_get_attachment_url( $post_id );
			} elseif ( has_post_thumbnail( $post_id ) ) {
				$image = get_the_post_thumbnail_url( $post_id, 'large' );
			}
			// Core returns false when the image URL is missing, for example a deleted attachment.
			if ( false === $image ) {
				$image = '';
			}
		}

		if ( isset( $photon_bypass ) && class_exists( 'Jetpack_Photon' ) ) {
			// Re-enable Jetpack Photon filter.
			add_filter( 'image_downsize', array( Jetpack_Photon::instance(), 'filter_image_downsize' ), 10, 3 );
		}

		return apply_filters( 'rop_post_share_image', $image, $post_id );
	}

	/**
	 * Returns the short url for the given service.
	 *
	 * @Throws  Exception If a service can not be built and defaults to passed URL.
	 *
	 * @since   8.0.0
	 * @access  public
	 *
	 * @param   string               $url The URL to shorten.
	 * @param   string               $short_url_service The shorten service. Used by the factory to build the service.
	 * @param   array<string, mixed> $credentials Optional. If needed the service credentials.
	 *
	 * @return string
	 */
	public function get_short_url( $url, $short_url_service, $credentials = array() ) {

		try {
			$shortner_factory = new Rop_Shortner_Factory();
			$shortner_service = $shortner_factory->build( $short_url_service );
			if ( ! empty( $credentials ) ) {
				$shortner_service->set_credentials( $credentials );
			}
			$short_url = $shortner_service->shorten_url( $url );
		} catch ( Exception $exception ) {
			$log = new Rop_Logger();
			$log->alert_error( 'Could NOT get short URL for option <' . $short_url_service . '>. Error: ' . $exception->getMessage() );
			$short_url = $url;
		}

		return $short_url;
	}

	/**
	 * Returns content without divi pagebuilder shortcodes.
	 *
	 * Strip_shortcodes() doesn't remove divi shortcodes, so we remove it with regex.
	 *
	 * @since   8.5.2
	 * @access  public
	 *
	 * @param   string $content The content to strip the shortcodes from.
	 *
	 * @return string
	 */
	public function remove_divi_shortcodes( $content ) {

		// bail if divi builder not active
		if ( ! defined( 'ET_BUILDER_PLUGIN_ACTIVE' ) && ! defined( 'ET_BUILDER_THEME' ) ) {
			return $content;
		}

		$content = preg_replace( '/\[\/?et_pb.*?\]/', '', $content );
		return $content;
	}

	/**
	 * Get translated content if TranslatePress plugin is activated.
	 *
	 * @param string $content Orignal content.
	 *
	 * @return string
	 */
	private function get_translate_content( $content ) {
		if ( ! class_exists( 'TRP_Translate_Press' ) || empty( $this->post_format['wpml_language'] ) ) {
			return $content;
		}

		trp_switch_language( $this->post_format['wpml_language'] );

		$trp                = TRP_Translate_Press::get_trp_instance();
		$languages          = $trp->get_component( 'languages' );
		$translation_render = $trp->get_component( 'translation_render' );
		return $translation_render->translate_page( $content );
	}

}
