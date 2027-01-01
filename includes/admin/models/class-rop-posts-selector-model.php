<?php
/**
 * The model for the post selection of the plugin.
 *
 * @link       https://themeisle.com
 * @since      8.0.0
 *
 * @package    Rop
 * @subpackage Rop/admin/models
 */

/**
 * Class Rop_Posts_Selector_Model
 *
 * @phpstan-type TaxQueryClause array{relation: 'AND'|'OR', taxonomy: mixed, terms: mixed, include_children: true, operator: 'IN'|'NOT IN'}
 *
 * @phpstan-import-type RopSelectedPostType from Rop_Settings_Model
 * @phpstan-import-type RopPostFormat from Rop_Post_Format_Model
 */
class Rop_Posts_Selector_Model extends Rop_Model_Abstract {

	/**
	 * Holds the buffer which filters the results.
	 *
	 * @since   8.0.0
	 * @access  private
	 * @var     array<string, array<int, int>> $buffer The buffer to filter the results by.
	 */
	private $buffer = array();

	/**
	 * Holds the block post ID's.
	 *
	 * @since   8.0.0
	 * @access  private
	 * @var     array<string, array<int, int>> $blocked The blocked post ID's to filter the results by.
	 */
	private $blocked = array();

	/**
	 * Stores the Rop_Settings_Model instance.
	 *
	 * @since   8.0.0
	 * @access  private
	 * @var     Rop_Settings_Model $settings The model instance.
	 */
	private $settings;

	/**
	 * Per-account keyword filter override taken from the account post format.
	 *
	 * Null means "no per-account override" — the global keyword filter applies.
	 * Set per call to select() so it never leaks between accounts.
	 *
	 * @since   9.3.7
	 * @access  private
	 * @var     array{keywords: non-empty-list<non-empty-string>, exclude: bool}|null
	 */
	private $post_format_keyword_override = null;

	/**
	 * Rop_Posts_Selector_Model constructor.
	 *
	 * @since   8.0.0
	 * @access  public
	 */
	public function __construct() {
		parent::__construct();
		$this->settings = new Rop_Settings_Model();
		$this->buffer   = wp_parse_args( $this->get( 'posts_buffer' ), $this->buffer );
		$this->blocked  = wp_parse_args( $this->get( 'posts_blocked' ), $this->blocked );
	}

	/**
	 * Method to retrieve taxonomies.
	 *
	 * @param array<mixed> $data Contains an array of post types to get the taxonomies for. Can also contain a language code passed by the langauge selector option on the Post Format settings for an account.
	 *
	 * @return list<array{name: string, value: int, tax: string, selected: bool}>
	 * @since   8.0.0
	 * @access  public
	 */
	public function get_taxonomies( $data = array() ) {

		$post_types = array();

		if ( empty( $data['language_code'] ) ) {
			$post_types = $data;
		} else {
			$post_types = $data['post_types'];
			$language_code = $data['language_code'];
		}

		if ( empty( $post_types ) ) {
			return array();
		}

		$taxonomies = array();

		$wpml_current_lang = $this->get_current_language();

		if ( ( function_exists( 'icl_object_id' ) || class_exists( 'TRP_Translate_Press' ) ) && ! empty( $language_code ) ) {
			// changes the language of global query to use the specfied language
			$this->switch_language( $language_code );
		}

		// Here We are refreshing the taxonomies "on page load"
		// This method fires whenever the post format page is brought into view.
		// We're refreshing the taxonomies based on whether that first account has a language assigned or not
		if ( ( function_exists( 'icl_object_id' ) || class_exists( 'TRP_Translate_Press' ) ) && empty( $language_code ) && ! empty( $this->data['active_accounts'] ) && is_array( $this->data['active_accounts'] ) ) {
			// check the first active account and it's post format and see if it has a language code.
			$first_account_id = array_key_first( $this->data['active_accounts'] );
			$post_format_model = new Rop_Post_Format_Model;
			$post_format = $post_format_model->get_post_format( $first_account_id );
			$first_account_lang = ! empty( $post_format['wpml_language'] ) ? $post_format['wpml_language'] : '';

			if ( ! empty( $first_account_lang ) ) {
				// changes the language of global query to use the specfied language
				$this->switch_language( $first_account_lang );
			}
		}

		foreach ( $post_types as $post_type_name ) {

			$post_type_taxonomies = get_object_taxonomies( $post_type_name, 'objects' );

			$post_type_taxonomies = $this->ignore_taxonomies( $post_type_taxonomies );

			foreach ( $post_type_taxonomies as $post_type_taxonomy ) {

				$taxonomy = get_taxonomy( $post_type_taxonomy->name );

				if ( empty( $taxonomy ) ) {
					continue;
				}

				$terms = get_terms( $post_type_taxonomy->name );
				if ( empty( $terms ) ) {
					continue;
				}

				$tax_name = $taxonomy->labels->singular_name;

				foreach ( $terms as $term ) {
					/*
					$translated_term_id = apply_filters( 'wpml_object_id', $term->term_id, $taxonomy->name, FALSE, $lang );
					$args = array('element_id' => $translated_term_id, 'element_type' => $taxonomy->name );
					$lang_details = apply_filters( 'wpml_element_language_details', null, $args );
					$translated_name =  apply_filters( 'wpml_translated_language_name', NULL, $lang_details->language_code, $lang_details->language_code );
					*/

					array_push(
						$taxonomies,
						array(
							'name'     => $tax_name . ': ' . $term->name,
							'value'    => $term->term_id,
							'tax'      => $taxonomy->name,
							'selected' => false,
						)
					);
				}
			}
		}

		if ( ( function_exists( 'icl_object_id' ) || class_exists( 'TRP_Translate_Press' ) ) && ! ( empty( $language_code ) && empty( $first_account_lang ) ) ) {
			// set language back to original
			$this->restore_language( $wpml_current_lang );
		}

		if ( empty( $taxonomies ) ) {
			return array();
		}

		return $taxonomies;
	}

	/**
	 * Utility method to ignore certain taxonomies.
	 *
	 * @param array<string, mixed> $taxes Taxonomies to filter.
	 *
	 * @return array<string, mixed> Filtered taxonomy list.
	 */
	public function ignore_taxonomies( $taxes ) {
		if ( isset( $taxes['post_format'] ) ) {
			unset( $taxes['post_format'] );
		}

		return apply_filters( 'rop_ignore_taxonmies', $taxes );
	}

	/**
	 * Utility method to retrieve posts.
	 *
	 * @param array<int, RopSelectedPostType>  $selected_post_types The selected post types.
	 * @param array<int, array<string, mixed>> $taxonomies The selected taxonomies.
	 * @param bool                             $exclude The exclude taxonomies flag.
	 * @param string                           $search A search query.
	 * @param bool                             $show_excluded_posts Whether to list only the excluded posts.
	 * @param int|false                        $page The results page, or false to get up to 500 posts.
	 *
	 * @return list<array{name: string, value: int, selected: bool}>
	 * @since   8.0.0
	 * @access  public
	 */
	public function get_posts( $selected_post_types, $taxonomies, $exclude, $search = '', $show_excluded_posts = false, $page = 1 ) {
		$search = strval( $search );

		$args = array(
			'posts_per_page'         => 100,
			'update_post_meta_cache' => false,
		);
		if ( $page === false ) {
			$args['no_found_rows']  = false;
			$args['posts_per_page'] = 500;
		} else {
			$args['paged'] = $page;
		}
		if ( ! empty( $search ) ) {
			$args['s'] = $search;
		}
		$excluded = $this->get_excluded_posts();
		/**
		 * Return empty if the excluded list is empty and we want to show excluded posts.
		 */
		if ( empty( $excluded ) && $show_excluded_posts ) {
			return array();
		}
		if ( $show_excluded_posts ) {
			$args['post__in'] = $excluded;
		} else {
			$post_types        = $this->build_post_types( $selected_post_types );
			$tax_queries       = $this->build_tax_query( array( 'taxonomies' => $taxonomies, 'exclude' => $exclude ) );
			$args['post_type'] = $post_types;
			$args['tax_query'] = $tax_queries;
		}
		$posts_array     = new WP_Query( $args );
		$formatted_posts = array();

		foreach ( $posts_array->posts ?? array() as $post ) {
			array_push(
				$formatted_posts,
				array(
					'name'     => $post->post_title,
					'value'    => $post->ID,
					'selected' => $show_excluded_posts ? true : in_array( $post->ID, $excluded ),
				)
			);
		}
		wp_reset_postdata();

		return $formatted_posts;
	}

	/**
	 * Get excluded posts ids.
	 *
	 * @return array<int, int> Excluded posts ids.
	 */
	private function get_excluded_posts() {
		$excluded_posts = $this->settings->get_selected_posts();
		if ( empty( $excluded_posts ) ) {
			return array();
		}
		if ( ! isset( $excluded_posts[0]['value'] ) ) {
			return $excluded_posts;
		}

		return wp_list_pluck( $excluded_posts, 'value' );
	}

	/**
	 * Utility method to build the post types from settings.
	 *
	 * @param array<int, RopSelectedPostType> $selected_post_types [optional] Pass post_type data to use instead of settings.
	 *
	 * @return list<string>
	 * @since   8.0.0
	 * @access  private
	 */
	private function build_post_types( $selected_post_types = array() ) {
		$post_types = array();

		$post_type_to_use = $this->settings->get_selected_post_types();
		if ( ! empty( $selected_post_types ) ) {
			$post_type_to_use = $selected_post_types;
		}

		foreach ( $post_type_to_use as $post_type ) {
			array_push( $post_types, $post_type['value'] );
		}

		return $post_types;
	}

	/**
	 * Utility method to build the taxonomies query.
	 *
	 * @param array<string, mixed> $custom_data [optional] Pass an associative array with taxonomies and exclude options to use.
	 *
	 * @return array<int|string, 'AND'|'OR'|TaxQueryClause>
	 * @since   8.0.0
	 * @access  private
	 */
	private function build_tax_query( $custom_data = array() ) {

		$exclude    = $this->settings->get_exclude_taxonomies();
		$taxonomies = $this->settings->get_selected_taxonomies();

		if ( ! empty( $custom_data ) && isset( $custom_data['taxonomies'] ) && isset( $custom_data['exclude'] ) ) {
			$exclude    = $custom_data['exclude'];
			$taxonomies = $custom_data['taxonomies'];
		}
		$operator = ( $exclude === true ) ? 'NOT IN' : 'IN';

		$tax_queries = array( 'relation' => $exclude ? 'AND' : 'OR' );
		if ( ! empty( $taxonomies ) ) {
			foreach ( $taxonomies as $taxonomy ) {
				$tmp_query = array();
				$term_id   = $taxonomy['value'];
				if ( empty( $term_id ) ) {
					continue;
				}
				if ( $term_id === 'all' ) {
					continue;
				}
				$tmp_query['relation'] = ( $exclude ) ? 'AND' : 'OR';
				$tmp_query['taxonomy'] = $taxonomy['tax'];

				$tmp_query['terms']            = $term_id;
				$tmp_query['include_children'] = true;
				$tmp_query['operator']         = $operator;
				array_push( $tax_queries, $tmp_query );
			}
		} else {
			$tax_queries = array();
		}

		return $tax_queries;
	}

	/**
	 * Method to retrieve the posts based on general settings and filtered by the buffer.
	 *
	 * @param string|false $account_id The account ID to filter by. Default false, don't filter by account.
	 *
	 * @return array<int, int>|null Post IDs, or null when share-once sharing is already done for the account.
	 * @since   8.0.0
	 * @access  public
	 *
	 * @see Rop_Queue_Model::get_queue For how this function is getting used
	 */
	public function select( $account_id = false ) {
		$post_types  = $this->build_post_types();
		$post_format = $this->get_filter_post_format( $account_id );
		$tax_queries = $this->apply_post_format_filters( $post_format );

		if ( ( function_exists( 'icl_object_id' ) || class_exists( 'TRP_Translate_Press' ) ) && ! empty( $post_format['wpml_language'] ) ) {
			$wpml_current_lang = $this->get_current_language();
			// changes the language of global query to use the specfied language for the account.
			$this->switch_language( $post_format['wpml_language'] );
		}

		try {
			return $this->select_posts( $account_id, $post_types, $tax_queries );
		} finally {
			if ( ( function_exists( 'icl_object_id' ) || class_exists( 'TRP_Translate_Press' ) ) && ! empty( $post_format['wpml_language'] ) ) {
				// Sets WP language back to what user set it.
				$this->restore_language( $wpml_current_lang );
			}
		}
	}

	/**
	 * Get the post format whose filters apply to an account.
	 *
	 * @param string|false $account_id The account ID, or false for no account.
	 *
	 * @return RopPostFormat|array{} Empty when there is no account or the plan has no per-account filters.
	 */
	private function get_filter_post_format( $account_id ) {
		$license_type = ( new Rop_Global_Settings() )->license_type();
		if ( $license_type <= 0 || 7 === $license_type || empty( $account_id ) ) {
			return array();
		}

		$service = explode( '_', $account_id )[0];

		return ( new Rop_Post_Format_Model( $service ) )->get_post_format( $account_id );
	}

	/**
	 * Set the keyword override and build the taxonomies query from a post format.
	 *
	 * Filters the post format does not define fall back to the general settings.
	 *
	 * @param RopPostFormat|array{} $post_format The post format to read the filters from.
	 *
	 * @return array<int|string, 'AND'|'OR'|TaxQueryClause>
	 */
	private function apply_post_format_filters( array $post_format ) {
		// Reset per-account overrides so they never leak between accounts.
		$this->post_format_keyword_override = null;

		$keywords = Rop_Settings_Model::parse_keyword_string( $post_format['keyword_filter'] ?? '' );
		if ( ! empty( $keywords ) ) {
			$this->post_format_keyword_override = array(
				'keywords' => $keywords,
				'exclude'  => filter_var( $post_format['exclude_keywords'] ?? true, FILTER_VALIDATE_BOOLEAN ),
			);
		}

		if ( empty( $post_format['taxonomy_filter'] ) ) {
			return $this->build_tax_query();
		}

		return $this->build_tax_query(
			array(
				'taxonomies' => $post_format['taxonomy_filter'],
				'exclude'    => filter_var( $post_format['exclude_taxonomies'] ?? false, FILTER_VALIDATE_BOOLEAN ),
			)
		);
	}

	/**
	 * Check whether the account's current filters still select a post.
	 *
	 * @param int    $post_id The post ID to check.
	 * @param string $account_id The account ID.
	 *
	 * @return bool
	 */
	private function matches_account_filters( $post_id, $account_id ) {
		$tax_queries = $this->apply_post_format_filters( $this->get_filter_post_format( $account_id ) );
		$args        = $this->build_query_args( $this->build_post_types(), $tax_queries, array() );
		// is_post_eligible() checks the age limits.
		unset( $args['date_query'], $args['rop_minimum_age_dates'] );
		$args['post__in'] = array( $post_id );

		if ( ! function_exists( 'icl_object_id' ) && ! class_exists( 'TRP_Translate_Press' ) ) {
			return ! empty( $this->query_with_keywords( $args ) );
		}

		$current_language = $this->get_current_language();
		// Queued posts are in this language, see rop_wpml_id().
		$this->switch_language( $this->get_account_language( $account_id ) );

		try {
			return ! empty( $this->query_with_keywords( $args ) );
		} finally {
			$this->restore_language( $current_language );
		}
	}

	/**
	 * Select the posts to share, resetting the buffer when it runs out.
	 *
	 * @param string|false                                 $account_id  The account ID, or false for every account.
	 * @param array<int, string>                           $post_types  The post types to query.
	 * @param array<int|string, 'AND'|'OR'|TaxQueryClause> $tax_queries The taxonomies query array.
	 *
	 * @return array<int, int>|null Post IDs, or null when share-once sharing is already done for the account.
	 */
	private function select_posts( $account_id, array $post_types, array $tax_queries ): ?array {
		$excluded_by_user = $this->get_excluded_posts();
		$results          = $this->query_results( $account_id, $post_types, $tax_queries, $excluded_by_user );

		/**
		 * If share more than once is active, we have no more posts and the buffer is filled
		 * reset the buffer and query again.
		 */
		if ( empty( $results ) && $this->has_buffer_items( $account_id ) && $this->settings->get_more_than_once() ) {

			$this->clear_buffer( $account_id );

			$results = $this->query_results( $account_id, $post_types, $tax_queries, $excluded_by_user );

		} elseif ( empty( $results ) && $this->has_buffer_items( $account_id ) && ! $this->settings->get_more_than_once() ) {

			$service  = new Rop_Services_Model;
			$log      = new Rop_Logger();
			$accounts = get_option( 'rop_one_time_share_accounts' );

			if ( ! is_array( $accounts ) ) {
				$accounts = array();
			}

			if ( in_array( $account_id, $accounts ) ) {
				return null;
			}

			$admin_email = get_option( 'admin_email' );
			$subject     = Rop_I18n::get_labels( 'emails.share_once_sharing_done_subject' );
			$message     = Rop_I18n::get_labels( 'emails.share_once_sharing_done_message' );

			array_push( $accounts, $account_id );
			update_option( 'rop_one_time_share_accounts', $accounts );

			$count                 = count( array_keys( get_option( 'rop_one_time_share_accounts' ) ) );
			$active_accounts_count = count( array_keys( $service->get_active_accounts() ) );

			if ( $count === $active_accounts_count ) {
				if ( wp_mail( $admin_email, $subject, $message ) ) {
					$log->alert_error( $message );
				}
			}
		}

		// Clear entire buffer if only one post id remains in the list of available ones that can be added to queue
		// Helps in preventing the same post from being added to the queue over and over again
		$results_count = count( $results );

		if ( $results_count <= 1 && $this->settings->get_more_than_once() ) {

			$this->clear_buffer( $account_id );
			$results = $this->query_results( $account_id, $post_types, $tax_queries, $excluded_by_user );

		}

		return $results;
	}

	/**
	 * Utility method to query the DB for posts.
	 *
	 * @param string|false                                 $account_id The account ID, or false for every account.
	 * @param array<int, string>                           $post_types The post types array.
	 * @param array<int|string, 'AND'|'OR'|TaxQueryClause> $tax_queries The taxonomies query array.
	 * @param array<int, int>                              $excluded_by_user Excluded post ID's by the user.
	 *
	 * @return array<int, int>
	 * @since   8.0.0
	 * @since   9.0.6 Added code to prevent posts from being scheduled if they are already in the queue when there's more than enough unique posts available to schedule.
	 * @access  private
	 */
	private function query_results( $account_id, $post_types, $tax_queries, $excluded_by_user ) {

		$exclude = $this->build_exclude( $account_id, $excluded_by_user );

		$posts = $this->query_with_keywords( $this->build_query_args( $post_types, $tax_queries, $exclude ) );

		/**
		 * Exclude the ids from the excluded array.
		 */
		$posts = array_diff( $posts, $exclude );

		$number_of_posts_to_share = ( new Rop_Settings_Model )->get_number_of_posts();
		$events_per_account = Rop_Scheduler_Model::EVENTS_PER_ACCOUNT;

		/**
		 * If the number of available posts(post pool) is greater than whats allowed per account(10),
		 * Then drop posts that are already scheduled in favor of having a posts pool comprising of posts that are not scheduled yet.
		 */
		if ( count( $posts ) > ( $number_of_posts_to_share * $events_per_account ) ) {
			$queue = get_option( 'rop_queue', array() );
			$account_queue = $queue['queue'][ $account_id ] ?? '';
			if ( ! empty( $account_queue ) ) {
				$current_account_queue = array_unique( array_merge( ...$account_queue ) );
				$posts = array_diff( $posts, $current_account_queue );
			}
		}

		/**
		 * Reset indexes to avoid missing ones.
		 */
		$posts = array_values( $posts );

		if ( function_exists( 'icl_object_id' ) || class_exists( 'TRP_Translate_Press' ) ) {
			$posts = $this->rop_wpml_id( $posts, $account_id );
		}

		if ( ! empty( $posts ) ) {
			wp_reset_postdata();
		}

		return $posts;
	}

	/**
	 * Run a posts query with the active keyword filter.
	 *
	 * @param array<string, mixed> $args The query arguments, returning post IDs.
	 *
	 * @return array<int, int>
	 */
	private function query_with_keywords( array $args ) {
		/**
		 * Optional keyword filtering on post title/content. Only active when the
		 * user has entered keywords; otherwise the query is untouched. A per-account
		 * (post format) filter takes precedence over the global one. The filter is
		 * added only around this query and guarded by a custom query var so no other
		 * query is ever affected.
		 */
		if ( is_array( $this->post_format_keyword_override ) ) {
			$keywords        = $this->post_format_keyword_override['keywords'];
			$exclude_keyword = ! empty( $this->post_format_keyword_override['exclude'] );
		} else {
			$keywords        = $this->settings->get_keyword_filter();
			$exclude_keyword = $this->settings->get_exclude_keywords();
		}
		if ( ! empty( $keywords ) ) {
			$args['rop_keyword_filter'] = array(
				'keywords' => $keywords,
				'exclude'  => $exclude_keyword,
			);
			add_filter( 'posts_where', array( $this, 'filter_keyword_where' ), 10, 2 );
		}

		if ( ! empty( $args['rop_minimum_age_dates'] ) ) {
			add_filter( 'posts_where', array( $this, 'filter_minimum_age_where' ), 10, 2 );
		}

		$query = new WP_Query( $args );

		remove_filter( 'posts_where', array( $this, 'filter_minimum_age_where' ), 10 );
		if ( ! empty( $keywords ) ) {
			remove_filter( 'posts_where', array( $this, 'filter_keyword_where' ), 10 );
		}
		// echo $query->request;
		return wp_parse_id_list( $query->posts ?? array() );
	}

	/**
	 * Utility method to build an exclusion list.
	 *
	 * @param string|false    $account_id The account ID, or false for every account.
	 * @param array<int, int> $excluded_by_user Excluded post ID's by the user.
	 *
	 * @return array<non-negative-int, int>
	 * @uses $blocked buffer ( banned posts ).
	 * @uses $buffer ( skipped or already shared posts ).
	 *
	 * @since   8.0.0
	 * @access  private
	 */
	private function build_exclude( $account_id, $excluded_by_user = array() ) {
		$exclude = array();
		if ( $account_id ) {
			$exclude = ( isset( $this->buffer[ $account_id ] ) ) ? $this->buffer[ $account_id ] : array();
			$blocked = ( isset( $this->blocked[ $account_id ] ) ) ? $this->blocked[ $account_id ] : array();
			$exclude = array_merge( $exclude, $blocked );
		}
		$exclude = array_merge( $exclude, $excluded_by_user );
		$exclude = array_unique( $exclude );

		return $exclude;
	}

	/**
	 * Utility method to build the args array for the get post method.
	 *
	 * @param array<int, string>                           $post_types The post types array.
	 * @param array<int|string, 'AND'|'OR'|TaxQueryClause> $tax_queries The taxonomies query array.
	 * @param array<int, int>                              $exclude The excluded posts array.
	 *
	 * @return array{
	 *     no_found_rows: true,
	 *     posts_per_page: int|float,
	 *     update_post_meta_cache: false,
	 *     update_post_term_cache: false,
	 *     post_status: array{'publish', 1?: 'inherit'},
	 *     fields: 'ids',
	 *     post_type: array<int, string>,
	 *     tax_query?: array<int|string, 'AND'|'OR'|TaxQueryClause>,
	 *     post_mime_type?: array<int, string>,
	 *     meta_query?: array{relation: 'OR', 0: array{relation: 'AND', 0: array{key: '_rop_media_share', value: 'on'}, 1: array{key: '_wp_attached_file', compare: 'EXISTS'}}, 1: array{key: '_wp_attached_file', compare: 'NOT EXISTS'}},
	 *     date_query?: array{relation: 'AND', 0: array{before: string}|array{after: non-falsy-string}, 1?: array{after: non-falsy-string}},
	 *     rop_minimum_age_dates?: array<string, non-falsy-string>
	 * }
	 * @since   8.0.0
	 * @access  private
	 */
	private function build_query_args( $post_types, $tax_queries, $exclude ) {

		$rop_quantity_of_posts = apply_filters( 'rop_quantity_of_posts', 1000 );

		$admin = new Rop_Admin();
		$args  = array(
			'no_found_rows'          => true,
			'posts_per_page'         => ( $rop_quantity_of_posts + count( $exclude ) ),
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'post_status'            => array( 'publish' ),
			'fields'                 => 'ids',
			'post_type'              => $post_types,
			'tax_query'              => $tax_queries,
		);
		// Special arguments for attachment post type.
		if ( in_array( 'attachment', $post_types ) ) {
			$args['post_mime_type'] = $admin->rop_supported_mime_types()['all'];
			$args['post_status'][]  = 'inherit';
			$args['meta_query']     = array(
				'relation' => 'OR',
				array(
					'relation' => 'AND',
					array(
						'key'   => '_rop_media_share',
						'value' => 'on',
					),
					array(
						'key'     => '_wp_attached_file',
						'compare' => 'EXISTS',
					),
				),
				array(
					'key'     => '_wp_attached_file',
					'compare' => 'NOT EXISTS',
				),
			);
		}
		$min_ages = array();
		foreach ( $post_types as $post_type ) {
			$min_ages[ $post_type ] = $this->get_minimum_age( $post_type );
		}
		if ( count( array_unique( $min_ages ) ) > 1 ) {
			$args['rop_minimum_age_dates'] = array_filter( array_map( array( $this, 'get_post_age_date' ), $min_ages ) );
		}
		$min_age_date = $this->get_post_age_date( empty( $min_ages ) ? $this->settings->get_minimum_post_age() : min( $min_ages ) );
		if ( ! empty( $min_age_date ) ) {
			$args['date_query'][]['before'] = $min_age_date;
		}
		$max_age_date = $this->get_post_age_date( $this->settings->get_maximum_post_age() );
		if ( ! empty( $max_age_date ) ) {
			$args['date_query'][]['after'] = $max_age_date;
		}
		if ( ! empty( $args['date_query'] ) ) {
			$args['date_query']['relation'] = 'AND';
		}
		if ( empty( $tax_queries ) ) {
			unset( $args['tax_query'] );
		}

		return $args;
	}

	/**
	 * Check whether the user excluded a post from sharing, or banned it for the account.
	 *
	 * @param int    $post_id    The post ID to check.
	 * @param string $account_id The account ID, or empty to check only the excluded posts.
	 *
	 * @return bool
	 */
	private function is_excluded_or_blocked( int $post_id, string $account_id ): bool {
		$excluded = array_merge( $this->get_excluded_posts(), $this->blocked[ $account_id ] ?? array() );

		return in_array( $post_id, wp_parse_id_list( $excluded ), true );
	}

	/**
	 * Check whether a post has reached the minimum post age setting.
	 *
	 * @param WP_Post $post The post to check.
	 *
	 * @return bool True when no minimum age is set or the post is old enough.
	 */
	private function has_reached_minimum_age( WP_Post $post ): bool {
		$min_age_date = $this->get_post_age_date( $this->get_minimum_age( $post->post_type ) );

		return empty( $min_age_date ) || strtotime( $post->post_date ) < strtotime( $min_age_date );
	}

	/**
	 * Get the minimum age that the posts of a post type must have.
	 *
	 * @param string $post_type The post type name.
	 *
	 * @return int The age in days.
	 */
	private function get_minimum_age( string $post_type ): int {
		$setting = $this->settings->get_minimum_post_age();
		/**
		 * Filters the minimum post age for one post type.
		 *
		 * @param mixed  $days      The age in whole days, by default the one from the general settings. Return a number from 0
		 *                          to 36500 (100 years). A value that is not a number is ignored, and part of a day counts as a day.
		 * @param string $post_type The post type name.
		 */
		$days = apply_filters( 'rop_minimum_post_age', $setting, $post_type );

		if ( $days === $setting || ! is_numeric( $days ) ) {
			return $setting;
		}

		return (int) min( 36500, max( 0, ceil( (float) $days ) ) );
	}

	/**
	 * Utility method to get the boundary date of a post age limit.
	 *
	 * @param int $age_limit The limit in days, or 0 when it is not set.
	 *
	 * @return ''|non-falsy-string The boundary date in `Y-m-d` format, or an empty string when there is no limit.
	 * @access  private
	 */
	private function get_post_age_date( int $age_limit ) {
		if ( empty( $age_limit ) ) {
			return '';
		}

		return date( 'Y-m-d', strtotime( '-' . $age_limit . ' days' ) );
	}

	/**
	 * Method to check if a post still satisfies the maximum post age setting.
	 *
	 * @param int $post_id The post ID to check.
	 *
	 * @return bool True when no maximum age is set or the post is still young enough.
	 * @access  public
	 */
	public function is_post_within_maximum_age( $post_id ) {
		$max_age_date = $this->get_post_age_date( $this->settings->get_maximum_post_age() );
		if ( empty( $max_age_date ) ) {
			return true;
		}

		$post_date = get_post_field( 'post_date', $post_id );
		if ( empty( $post_date ) ) {
			return false;
		}

		return strtotime( $post_date ) > strtotime( $max_age_date );
	}

	/**
	 * Method to check whether a post is still eligible for sharing.
	 *
	 * @param int    $post_id The post ID to check.
	 * @param string $account_id The account whose filters must also select the post, or empty to skip that check.
	 *
	 * @return bool
	 * @access  public
	 */
	public function is_post_eligible( $post_id, $account_id = '' ) {
		$post = get_post( $post_id );

		// Settings saved during the sharing job apply. The stored buffer does not: it already lists the due posts.
		$this->forget_cached_option( $this->namespace );
		$stored         = new self();
		$this->settings = $stored->settings;
		$this->blocked  = $stored->blocked;

		if ( ! $post instanceof WP_Post ) {
			$eligible = false;
		} else {
			// The statuses the selector query allows, `inherit` covers attachments.
			$allowed_statuses = array( 'publish' );
			if ( 'attachment' === $post->post_type ) {
				$allowed_statuses[] = 'inherit';
			}

			$eligible = in_array( $post->post_status, $allowed_statuses, true )
				&& $this->is_post_within_maximum_age( $post_id )
				&& $this->has_reached_minimum_age( $post )
				&& ! $this->is_excluded_or_blocked( $post->ID, $account_id )
				&& ( empty( $account_id ) || $this->matches_account_filters( $post_id, $account_id ) );
		}

		/**
		 * Filters whether an already queued post is still eligible for sharing.
		 *
		 * @param bool   $eligible   Whether the post is eligible.
		 * @param int    $post_id    The post ID being checked.
		 * @param string $account_id The account ID, or an empty string when no account was checked.
		 */
		return (bool) apply_filters( 'rop_is_post_eligible', $eligible, $post_id, $account_id );
	}

	/**
	 * Append a keyword condition to the posts query WHERE clause.
	 *
	 * Hooked on `posts_where` only while the selector query runs. It acts solely
	 * on queries carrying the `rop_keyword_filter` query var, matching the
	 * keywords against the post title or content. In exclude mode posts matching
	 * any keyword are removed; in include mode only matching posts are kept.
	 *
	 * @since   9.3.7
	 * @access  public
	 *
	 * @param string   $where The WHERE clause of the query.
	 * @param WP_Query $query The current WP_Query instance.
	 *
	 * @return string
	 */
	public function filter_keyword_where( $where, $query ) {
		global $wpdb;

		$config = $query->get( 'rop_keyword_filter' );
		if ( empty( $config ) || empty( $config['keywords'] ) || ! is_array( $config['keywords'] ) ) {
			return $where;
		}

		$clauses = array();
		foreach ( $config['keywords'] as $keyword ) {
			$like      = '%' . $wpdb->esc_like( $keyword ) . '%';
			$clauses[] = $wpdb->prepare( "({$wpdb->posts}.post_title LIKE %s OR {$wpdb->posts}.post_content LIKE %s)", $like, $like );
		}

		$group = '( ' . implode( ' OR ', $clauses ) . ' )';
		$where .= ! empty( $config['exclude'] ) ? " AND NOT {$group}" : " AND {$group}";

		return $where;
	}

	/**
	 * Leave out the posts that are too young for their own post type.
	 *
	 * Hooked on `posts_where` only while a selector query runs whose post types have different minimum ages.
	 *
	 * @param string   $where The WHERE clause of the query.
	 * @param WP_Query $query The current WP_Query instance.
	 *
	 * @return string
	 */
	public function filter_minimum_age_where( $where, $query ) {
		global $wpdb;

		$dates = $query->get( 'rop_minimum_age_dates' );
		if ( ! is_array( $dates ) ) {
			return $where;
		}

		foreach ( $dates as $post_type => $date ) {
			$where .= $wpdb->prepare( " AND NOT ({$wpdb->posts}.post_type = %s AND {$wpdb->posts}.post_date >= %s)", $post_type, $date . ' 00:00:00' );
		}

		return $where;
	}

	/**
	 * Method to determine if the buffer is empty or not.
	 *
	 * @param string|false $account_id The account ID for which to check.
	 *
	 * @return bool
	 * @since   8.0.0
	 * @access  public
	 */
	public function has_buffer_items( $account_id ) {
		$this->buffer = wp_parse_args( $this->get( 'posts_buffer' ), $this->buffer );
		return ( isset( $this->buffer[ $account_id ] ) ) ? true : false;
	}

	/**
	 * Get the current buffer in the Database.
	 *
	 * @since 9.0.6
	 * @return array<string, array<int, int>>|null An array of Accounts and the post IDs that have been shared.
	 */
	public function get_buffer() {
		return $this->get( 'posts_buffer' );
	}

	/**
	 * Check if a post has already been shared to an account.
	 *
	 * Checks the account buffer for a given Post ID.
	 *
	 * @since 9.0.6
	 * @param mixed $account_id The account ID to check.
	 * @param mixed $post_id The Post ID to look for.
	 * @return bool Wher or not the post ID exists in the buffer(meaning if it has already been shared).
	 */
	public function buffer_has_post_id( $account_id, $post_id ) {

		$buffer = $this->get_buffer();
		$account_posts = $buffer[ $account_id ] ?? array();

		$post_ids = array_values( $account_posts );

		if ( in_array( $post_id, $post_ids ) ) {
			return true;
		}

		return false;

	}

	/**
	 * Method to clear buffer.
	 *
	 * @param bool|string $account_id The account ID to clear buffer filter. Default false, clear all.
	 *
	 * @return void
	 * @since   8.0.0
	 * @access  public
	 */
	public function clear_buffer( $account_id = false ) {
		if ( $account_id ) {
			unset( $this->buffer[ $account_id ] );
		} else {
			$admin = new Rop_Admin();
			$admin->rop_clear_one_time_share_accounts();
			$this->buffer = array();
		}
		$this->set( 'posts_buffer', $this->buffer );
	}


	/**
	 * Utility method to mark a post ID as blocked.
	 *
	 * @param string $account_id The account ID.
	 * @param int    $post_id The post ID.
	 *
	 * @return void
	 * @since   8.0.0
	 * @access  public
	 */
	public function mark_as_blocked( $account_id, $post_id ) {
		if ( ! isset( $this->blocked[ $account_id ] ) ) {
			$this->blocked[ $account_id ] = array();
		}
		if ( ! in_array( $post_id, $this->blocked[ $account_id ] ) ) {
			array_push( $this->blocked[ $account_id ], $post_id );
		}

		$this->set( 'posts_blocked', $this->blocked );
	}

	/**
	 * Utility method to clear blocked posts.
	 *
	 * @return void
	 * @since   9.0.0
	 * @access  public
	 */
	public function clear_blocked_posts() {
		$this->blocked = array();
		$this->set( 'posts_blocked', $this->blocked );
	}

	/**
	 * Method to update the buffer.
	 *
	 * @param string $account_id The account ID.
	 * @param int    $post_id The post ID.
	 * @param   bool   $refresh Whether to refresh the rop_data property in parent abstract class with new rop_data option value.
	 *
	 * @return bool Whether the buffer option was updated.
	 * @since   8.0.0
	 * @acess   public
	 */
	public function update_buffer( $account_id, $post_id, $refresh = false ) {
		if ( ! isset( $this->buffer[ $account_id ] ) ) {
			$this->buffer[ $account_id ] = array();
		}
		if ( ! in_array( $post_id, $this->buffer[ $account_id ] ) ) {
			array_push( $this->buffer[ $account_id ], $post_id );
		}

		return $this->set( 'posts_buffer', $this->buffer, $refresh );
	}

	/**
	 * How many publish now entries a single drain may consume.
	 */
	const PUBLISH_NOW_BATCH_SIZE = 300;

	/**
	 * Get the number of publish now entries a single drain may consume.
	 *
	 * @access public
	 * @return positive-int
	 */
	public static function get_publish_now_batch_size() {
		$batch_size = (int) apply_filters( 'rop_publish_now_batch_size', self::PUBLISH_NOW_BATCH_SIZE );

		return $batch_size > 0 ? $batch_size : self::PUBLISH_NOW_BATCH_SIZE;
	}

	/**
	 * Get posts to be published now.
	 *
	 * @access public
	 * @return array<mixed>
	 */
	public function get_publish_now_posts() {
		$settings_model = new Rop_Settings_Model();
		$post_types     = wp_list_pluck( $settings_model->get_selected_post_types(), 'value' );

		// fetch all post_types that need to be published now.
		$query = new WP_Query(
			array(
				'post_type'   => $post_types,
				'meta_query'  => array(
					array(
						'key'   => 'rop_publish_now',
						'value' => 'yes',
					),
					array( // NOTE: Extra check since the previous versions were not deleting the status correctly.
						'key'   => 'rop_publish_now_status',
						'value' => 'queued',
					),
				),
				'posts_per_page' => self::get_publish_now_batch_size(), // NOTE: WP_Query ignores `numberposts`; without this the batch silently fell back to the site's `posts_per_page` option.
				'orderby'     => 'modified',
				'order'       => 'ASC',
				'fields'      => 'ids',
			)
		);

		$posts = array();

		if ( $query->have_posts() ) {
			while ( $query->have_posts() ) {
				$query->the_post();
				$posts[] = $query->post;
			}
		}

		return $posts;
	}

	/**
	 * Method to get WPML post id
	 *
	 * @param mixed        $post_id The post ID.
	 * @param string|false $account_id The account ID, or empty for the default language.
	 *
	 * @return  mixed
	 * @since   8.1.7
	 * @access   public
	 */
	public function rop_wpml_id( $post_id, $account_id = '' ) {

		$lang_code = '';

		$post = $post_id;

		if ( ! empty( $account_id ) ) {
			$lang_code = $this->get_account_language( $account_id );
		}

		if ( is_array( $post_id ) ) {

			$post = array();

			foreach ( $post_id as $id ) {

				$post_type = get_post_type( $id );
				$wpml_post = apply_filters( 'wpml_object_id', $id, $post_type, false, $lang_code );

				if ( ! empty( $wpml_post ) ) {

					if ( get_post_status( $wpml_post ) !== 'publish' ) {
						continue;
					}

					$post[] = $wpml_post;
				}
			}
		} else {

			$post = '';
			$post_type = get_post_type( $post_id );
			$wpml_post = apply_filters( 'wpml_object_id', $post_id, $post_type, false, $lang_code );

			if ( get_post_status( $wpml_post ) === 'publish' ) {
				$post = $wpml_post;
			}
		}

		if ( ! empty( $post ) ) {
			return $post;
		} else {
			// Return original passed in post id if none of the conditions are met.
			return $post_id;
		}

	}

	/**
	 * Method to get WPML modified URL for appropriate language
	 *
	 * @param string       $url The post URL.
	 * @param string|false $account_id The account ID, or empty for the default language.
	 *
	 * @return  string
	 * @since   8.1.7
	 * @access   public
	 */
	public function rop_wpml_link( $url, $account_id ) {

		$lang_code = '';

		if ( ! empty( $account_id ) ) {
			$lang_code = $this->get_account_language( $account_id );
		}

		$wpml_url = $this->converter_permalink( $url, $lang_code );

		return $wpml_url;
	}

	/**
	 * Get the language an account shares in.
	 *
	 * @param string $account_id The account ID.
	 *
	 * @return string The account language, or the site default when none is set.
	 */
	private function get_account_language( $account_id ) {
		$post_format = ( new Rop_Post_Format_Model() )->get_post_format( $account_id );

		return ! empty( $post_format['wpml_language'] ) ? $post_format['wpml_language'] : $this->get_default_language();
	}

	/**
	 * Get default language.
	 *
	 * @return string
	 */
	public function get_default_language() {
		if ( class_exists( 'TRP_Translate_Press' ) ) {
			$trp_settings     = TRP_Translate_Press::get_trp_instance()->get_component( 'settings' )->get_settings();
			$default_language = isset( $trp_settings['default-language'] ) ? $trp_settings['default-language'] : '';
			return $default_language;
		}
		return apply_filters( 'wpml_default_language', null );
	}

	/**
	 * Converter post permalink using language code.
	 *
	 * @param string $url Post URL.
	 * @param string $lang_code Language code.
	 *
	 * @return string
	 */
	public function converter_permalink( $url, $lang_code ) {
		if ( class_exists( 'TRP_Translate_Press' ) ) {
			$url_converter = TRP_Translate_Press::get_trp_instance()->get_component( 'url_converter' );
			return $url_converter->get_url_for_language( $lang_code, $url );
		}
		return apply_filters( 'wpml_permalink', $url, $lang_code );
	}

	/**
	 * Get current language code.
	 *
	 * @return string
	 */
	public function get_current_language() {
		if ( class_exists( 'TRP_Translate_Press' ) ) {
			global $TRP_LANGUAGE;
			return $TRP_LANGUAGE;
		}
		return apply_filters( 'wpml_current_language', null );
	}

	/**
	 * Language Switch.
	 *
	 * @param string|null $language_code Language code, or null to close a nested WPML switch.
	 *
	 * @return void
	 */
	public function switch_language( $language_code ) {
		if ( class_exists( 'TRP_Translate_Press' ) ) {
			trp_switch_language( $language_code );
		} else {
			do_action( 'wpml_switch_language', $language_code );
		}
	}

	/**
	 * Undo a switch_language() call.
	 *
	 * @param string|null $language_code Language code active before the switch.
	 *
	 * @return void
	 */
	public function restore_language( ?string $language_code ): void {
		// WPML 5.0+ nests switches and only null closes one; TranslatePress and older WPML need the code back.
		$wpml_nests_switches = ! class_exists( 'TRP_Translate_Press' ) && defined( 'ICL_SITEPRESS_VERSION' ) && version_compare( ICL_SITEPRESS_VERSION, '5.0', '>=' );
		$this->switch_language( $wpml_nests_switches ? null : $language_code );
	}
}
