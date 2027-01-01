<?php
/**
 * The model for the general settings of the plugin.
 *
 * @link       https://themeisle.com
 * @since      8.0.0
 *
 * @package    Rop
 * @subpackage Rop/admin/models
 */

/**
 * Class Rop_Settings_Model
 *
 * The general settings. The keys come from the defaults in Rop_Global_Settings, which the
 * saved option is merged with; the values come from the database, so they stay mixed.
 *
 * @phpstan-type RopSelectedPostType array{value: string, name?: string, selected?: bool, ...}
 * @phpstan-type RopGeneralSettings array{
 *     default_interval: mixed,
 *     min_interval: mixed,
 *     step_interval: mixed,
 *     minimum_post_age: mixed,
 *     maximum_post_age: mixed,
 *     number_of_posts: mixed,
 *     more_than_once: mixed,
 *     available_post_types: mixed,
 *     selected_post_types: array<int, RopSelectedPostType>,
 *     available_taxonomies: mixed,
 *     selected_taxonomies: mixed,
 *     exclude_taxonomies: mixed,
 *     keyword_filter: mixed,
 *     exclude_keywords: mixed,
 *     available_posts: mixed,
 *     selected_posts: mixed,
 *     exclude_posts: mixed,
 *     ga_tracking: mixed,
 *     beta_user: mixed,
 *     remote_check: mixed,
 *     custom_messages: mixed,
 *     custom_messages_share_order: mixed,
 *     instant_share: mixed,
 *     instant_share_default: mixed,
 *     start_time: mixed,
 *     minute_interval: mixed,
 *     available_shorteners?: mixed,
 *     update_post_published_date?: mixed,
 *     ...
 * }
 */
class Rop_Settings_Model extends Rop_Model_Abstract {


	/**
	 * Holds the logger
	 *
	 * @since   8.0.0
	 * @access  protected
	 * @var     Rop_Logger $logger The logger handler.
	 */
	protected $logger;
	/**
	 * Holds the general settings data.
	 *
	 * @since   8.0.0
	 * @access  private
	 * @var     RopGeneralSettings $settings The normalized settings merged with defaults.
	 */
	private $settings;
	/**
	 * Holds the defaults settings data.
	 *
	 * @since   8.0.0
	 * @access  private
	 * @var     RopGeneralSettings|array{} $defaults The defaults settings array, empty until the constructor runs.
	 */
	private $defaults = array();

	/**
	 * The available shorteners.
	 *
	 * False indicates availability only in PRO.
	 * But that does not make it automatically available - the filter has to be used.
	 * To remove, remove from the array.
	 *
	 * @since   ?
	 * @access  private
	 * @var     non-empty-array<non-falsy-string, array{id: non-falsy-string, name: non-falsy-string, active: true, is_free: bool}> $shorteners The class defaults for shorteners.
	 */
	private static $shorteners = array(
		'rviv.ly' => array(
			'id' => 'rviv.ly',
			'name' => 'rviv.ly',
			'active' => true,
			'is_free' => true,
		),
		'bit.ly' => array(
			'id' => 'bit.ly',
			'name' => 'bit.ly',
			'active' => true,
			'is_free' => false,
		),
		'firebase' => array(
			'id' => 'firebase',
			'name' => 'google firebase',
			'active' => true,
			'is_free' => false,
		),
		'ow.ly' => array(
			'id' => 'ow.ly',
			'name' => 'ow.ly',
			'active' => true,
			'is_free' => false,
		),
		'is.gd' => array(
			'id' => 'is.gd',
			'name' => 'is.gd',
			'active' => true,
			'is_free' => false,
		),
		'rebrand.ly' => array(
			'id' => 'rebrand.ly',
			'name' => 'rebrand.ly',
			'active' => true,
			'is_free' => false,
		),
		'wp_short_url' => array(
			'id' => 'wp_short_url',
			'name' => 'wp_short_url',
			'active' => true,
			'is_free' => true,
		),
	);

	/**
	 * Rop_Settings_Model constructor.
	 *
	 * @since   8.0.0
	 * @access  public
	 */
	public function __construct() {
		parent::__construct();
		$this->setup_settings();
	}

	/**
	 * Setup settings var.
	 *
	 * @return void
	 */
	private function setup_settings() {
		$global_settings = new Rop_Global_Settings();
		$this->logger    = new Rop_Logger();
		$default         = $global_settings->get_default_settings();
		$this->defaults  = $default;
		$settings        = wp_parse_args( $this->get( 'general_settings' ), $default );
		$this->settings  = $this->normalize_settings( $settings );
	}

	/**
	 * Normalize settings.
	 *
	 * @param RopGeneralSettings $settings The settings to normalize.
	 *
	 * @return RopGeneralSettings
	 */
	private function normalize_settings( $settings ) {

		foreach ( $settings as $key => $setting ) {
			if ( ! is_array( $setting ) ) {
				continue;
			}
			$settings[ $key ] = array_map(
				function ( $value ) {
					if ( ! is_numeric( $value ) ) {
						return $value;
					}
					$value['value'] = intval( $value['value'] );

					return $value;

				},
				$setting
			);
		}
		if ( empty( $settings['selected_post_types'] ) ) {
			$settings['selected_post_types'] = $this->defaults['selected_post_types'];
		}
		// Older versions could save 0, which leaves the queue empty.
		$settings['number_of_posts'] = max( 1, intval( $settings['number_of_posts'] ) );

		return $settings;
	}

	/**
	 * Utility method to retrieve settings form DB
	 * and merge them with the global defaults,
	 *
	 * @since   8.0.0
	 * @access  public
	 *
	 * @param bool $include_dynamic Either we include the dinamyc settings or not.
	 *
	 * @return RopGeneralSettings
	 */
	public function get_settings( $include_dynamic = false ) {
		/**
		 * Load dynamic lists.
		 */
		if ( $include_dynamic ) {
			$this->settings['available_taxonomies'] = $this->get_available_taxonomies( $this->get_selected_post_types() );
			$this->settings['available_post_types'] = $this->get_available_post_types();
			$this->settings['available_shorteners'] = apply_filters(
				'rop_available_shorteners',
				self::$shorteners
			);
		}

		return $this->settings;
	}

	/**
	 * Defines the available taxonomies.
	 *
	 * @param array<mixed> $selected_post_types The selected post types.
	 *
	 * @since   8.0.0
	 * @access  public
	 * @return list<array{name: string, value: int, tax: string, selected: bool}>
	 */
	public function get_available_taxonomies( $selected_post_types ) {
		$post_selector = new Rop_Posts_Selector_Model();
		$taxonomies    = $post_selector->get_taxonomies( $selected_post_types );

		return $taxonomies;
	}

	/**
	 * Getter for selected post types.
	 *
	 * @since   8.0.0
	 * @access  public
	 * @return array<int, RopSelectedPostType>
	 */
	public function get_selected_post_types() {
		return $this->settings['selected_post_types'];
	}

	/**
	 * Defines the available post types.
	 *
	 * @since   8.0.0
	 * @access  public
	 * @return list<array{name: string, value: string, selected: bool}>
	 */
	public function get_available_post_types() {

		$args             = array( 'public' => true, 'show_ui' => true );
		$post_types       = get_post_types( $args, 'objects' );
		$post_types_array = array();
		$selected         = $this->get_selected_post_types();
		$selected         = wp_list_pluck( $selected, 'value' );
		foreach ( $post_types as $type ) {

			array_push(
				$post_types_array,
				array(
					'name'     => $type->label,
					'value'    => $type->name,
					'selected' => in_array( $type->name, $selected ),
				)
			);
		}

		return $post_types_array;
	}

	/**
	 * Getter for start time types.
	 *
	 * @since   8.0.0
	 * @access  public
	 * @return  int
	 */
	public function get_start_time() {
		return $this->settings['start_time'];
	}

	/**
	 * Getter for minimum post age.
	 *
	 * @since   8.0.0
	 * @access  public
	 * @return int
	 */
	public function get_minimum_post_age() {
		return intval( $this->settings['minimum_post_age'] );
	}

	/**
	 * Getter for maximum post age.
	 *
	 * @since   8.0.0
	 * @access  public
	 * @return int
	 */
	public function get_maximum_post_age() {
		return intval( $this->settings['maximum_post_age'] );
	}

	/**
	 * Getter for number of posts to use per. account.
	 *
	 * @since   8.0.0
	 * @access  public
	 * @return mixed
	 */
	public function get_number_of_posts() {
		return $this->settings['number_of_posts'];
	}

	/**
	 * Getter for more than once flag.
	 *
	 * @since   8.0.0
	 * @access  public
	 * @return bool
	 */
	public function get_more_than_once() {
		return (bool) $this->settings['more_than_once'];
	}

	/**
	 * Getter for selected taxonomies.
	 *
	 * @since   8.0.0
	 * @access  public
	 * @return mixed
	 */
	public function get_selected_taxonomies() {
		return $this->settings['selected_taxonomies'];
	}

	/**
	 * Getter for excluded taxonomies.
	 *
	 * @since   8.0.0
	 * @access  public
	 * @return mixed
	 */
	public function get_exclude_taxonomies() {
		return $this->settings['exclude_taxonomies'];
	}

	/**
	 * Getter for the keyword filter list.
	 *
	 * Returns the user supplied keywords as a clean, de-duplicated array.
	 * An empty array means the feature is inactive.
	 *
	 * @since   9.3.7
	 * @access  public
	 * @return  list<non-empty-string>
	 */
	public function get_keyword_filter() {
		$raw = isset( $this->settings['keyword_filter'] ) ? $this->settings['keyword_filter'] : '';

		return self::parse_keyword_string( $raw );
	}

	/**
	 * Parse a comma separated keyword string into a clean, de-duplicated array.
	 *
	 * Shared by the global keyword filter and the per-account (post format) one.
	 *
	 * @since   9.3.7
	 * @access  public
	 *
	 * @param  mixed $raw The raw comma separated keywords.
	 * @return list<non-empty-string>
	 * @phpstan-pure
	 */
	public static function parse_keyword_string( $raw ) {
		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return array();
		}
		$keywords = array_map( 'trim', explode( ',', $raw ) );
		$keywords = array_filter(
			$keywords,
			function ( $keyword ) {
				return '' !== $keyword;
			}
		);

		return array_values( array_unique( $keywords ) );
	}

	/**
	 * Getter for the keyword filter mode.
	 *
	 * When true, posts matching the keywords are excluded from sharing;
	 * when false, only posts matching the keywords are shared.
	 *
	 * @since   9.3.7
	 * @access  public
	 * @return  bool
	 */
	public function get_exclude_keywords() {
		return ! empty( $this->settings['exclude_keywords'] );
	}

	/**
	 * Add one post or a list of posts to the excluded posts list.
	 *
	 * @since   8.0.4
	 * @access  public
	 *
	 * @param int|string|array<int, int|string> $post_id Post id.
	 *
	 * @return bool
	 * @phpstan-assert-if-true int|numeric-string|array<int, int|string> $post_id
	 */
	public function add_excluded_posts( $post_id ) {
		if ( ! is_numeric( $post_id ) && ! is_array( $post_id ) ) {
			return false;
		}
		$posts = $this->get_selected_posts();
		$check = wp_list_pluck( $posts, 'value' );
		if ( is_numeric( $post_id ) ) {
			$post_id = intval( $post_id );
			$post_id = array(
				$post_id,
			);
		}
		$post_id                = array_map(
			function ( $value ) {
				return array(
					'value' => intval( $value ),
				);
			},
			$post_id
		);
		$post_id                = array_filter(
			$post_id,
			function ( $value ) use ( $check ) {
				return ! in_array( $value['value'], $check );
			}
		);
		$posts                  = array_merge( $posts, $post_id );
		$data['selected_posts'] = $posts;
		$this->save_settings( $data );

		return true;
	}

	/**
	 * Getter for selected posts.
	 *
	 * @since   8.0.0
	 * @access  public
	 * @return mixed
	 */
	public function get_selected_posts() {
		return $this->settings['selected_posts'];
	}

	/**
	 * Method to save general settings.
	 *
	 * @since   8.0.0
	 * @access  public
	 *
	 * @param   array<string, mixed> $data The array data to save.
	 *
	 * @return void
	 */
	public function save_settings( $data = array() ) {
		$data = $this->validate_settings( $data );
		$data = array_merge( $this->settings, $data );

		/**
		 * Check if we need to update timeline.
		 */
		if ( $this->get_interval() != $data['default_interval'] ) {
			$schedule = new Rop_Scheduler_Model();
			$schedule->refresh_events();
		}

		$this->settings = $data;
		unset( $data['available_post_types'] );
		$this->set( 'general_settings', $data );
		$queue = new Rop_Queue_Model();
		$queue->clear_queue();
	}

	/**
	 * Sanitize settings data.
	 *
	 * @param array<string, mixed> $data Data to validate.
	 *
	 * @return array<string, mixed> Sanitized data.
	 */
	private function validate_settings( $data ) {
		$global_settings = new Rop_Global_Settings();

		// TODO Move Pro related logic to pro plugin
		if ( isset( $data['default_interval'] ) ) {
			$data['default_interval'] = floatval( $data['default_interval'] );
			if ( $data['default_interval'] < 0.1 ) {
				$this->logger->alert_error( Rop_I18n::get_labels( 'misc.min_interval_6_mins' ) );
				$data['default_interval'] = 0.1;
			}

			$is_new_user     = (int) get_option( 'rop_is_new_user', 0 );
			$min_hours       = $is_new_user ? 12 : 5;

			if ( $global_settings->license_type() > 0 ) {
				$min_hours = 0.5;
			}

			$min_allowed = apply_filters( 'rop_min_interval_bw_shares_min', ROP_DEBUG ? 0.1 : $min_hours );

			if ( $data['default_interval'] < $min_allowed ) {
				$this->logger->alert_error( sprintf( Rop_I18n::get_labels( 'misc.min_interval_between_shares' ), $min_allowed ) );
				$data['default_interval'] = $min_allowed;
			}

			$data['default_interval'] = round( $data['default_interval'], 1 );
		}

		// FIXME This code doesn't seem to do anything.
		// We're actually checking for this in Rop_Scheduler_Model::create_schedule()
		if ( isset( $data['interval_r'] ) ) {
			$data['interval_r'] = floatval( $data['interval_r'] );
			if ( $data['interval_r'] < 0.1 ) {
				$this->logger->alert_error( Rop_I18n::get_labels( 'misc.min_interval_6_mins' ) );
				$data['interval_r'] = 0.1;
			}

			$is_new_user = (int) get_option( 'rop_is_new_user', 0 );
			$min_hours   = $is_new_user ? 12 : 5;

			if ( $global_settings->license_type() > 0 ) {
				$min_hours = 0.5;
			}

			$min_allowed = apply_filters( 'rop_min_interval_bw_shares_min', ROP_DEBUG ? 0.1 : $min_hours );
			if ( $data['interval_r'] < $min_allowed ) {
				$this->logger->alert_error( sprintf( Rop_I18n::get_labels( 'misc.min_interval_between_shares' ), $min_allowed ) );
				$data['interval_r'] = $min_allowed;
			}

			$data['interval_r'] = round( $data['interval_r'], 1 );
		}
		// ***

		// We only need to check this if on General Settings tab.
		// Otherwise it would throw an error in log whenever this method is called anywhere else.
		if ( empty( $data['selected_post_types'] ) && array_key_exists( 'minimum_post_age', $data ) ) {
			$this->logger->alert_error( Rop_I18n::get_labels( 'misc.no_post_types_selected' ) );
			$data['selected_post_types'] = $this->defaults['selected_post_types'];
		}

		// An empty field is sent as null.
		if ( array_key_exists( 'number_of_posts', $data ) ) {
			$data['number_of_posts'] = intval( $data['number_of_posts'] );
			if ( $data['number_of_posts'] < 1 ) {
				$this->logger->alert_error( Rop_I18n::get_labels( 'misc.min_number_of_concurrent_posts' ) );
				$data['number_of_posts'] = 1;
			}
			if ( $data['number_of_posts'] > 4 ) {
				$this->logger->alert_error( Rop_I18n::get_labels( 'misc.max_number_of_concurrent_posts' ) );
				$data['number_of_posts'] = 4;
			}
		}

		if ( isset( $data['keyword_filter'] ) ) {
			$data['keyword_filter'] = sanitize_text_field( $data['keyword_filter'] );
		}

		if ( isset( $data['exclude_keywords'] ) ) {
			$data['exclude_keywords'] = (bool) $data['exclude_keywords'];
		}

		if ( isset( $data['remove_invalid_characters'] ) ) {
			$data['remove_invalid_characters'] = filter_var( $data['remove_invalid_characters'], FILTER_VALIDATE_BOOLEAN );
		}

		return $data;
	}

	/**
	 * Method to retrieve the default interval that should be used.
	 *
	 * @since   8.0.0
	 * @access  public
	 * @return float
	 */
	public function get_interval() {
		return round( $this->settings['default_interval'], 1 );
	}

	/**
	 * Remove post id from excluded list.
	 *
	 * @param int|string $post_id The post ID.
	 *
	 * @since   8.0.0
	 * @access  public
	 * @return bool
	 */
	public function remove_excluded_posts( $post_id ) {
		if ( ! is_numeric( $post_id ) ) {
			return false;
		}
		$post_id = intval( $post_id );
		$posts   = $this->get_selected_posts();
		$values  = wp_list_pluck( $posts, 'value' );
		$key     = array_search( $post_id, $values );
		if ( $key === false ) {
			return false;
		}
		unset( $posts[ $key ] );
		$posts                  = array_values( $posts );
		$data['selected_posts'] = $posts;
		$this->save_settings( $data );

		return true;
	}

	/**
	 * Getter for the beta user option.
	 *
	 * @since   8.0.0
	 * @access  public
	 * @return mixed
	 */
	public function get_beta_user() {
		return $this->settings['beta_user'];
	}

	/**
	 * Getter for remote check option.
	 *
	 * Not being used in plugin currently.
	 *
	 * @since   8.0.0
	 * @access  public
	 * @return mixed
	 */
	public function get_remote_check() {
		return $this->settings['remote_check'];
	}

	/**
	 * Method to retrieve if Google Analytics tracking should be used.
	 *
	 * @since   8.0.0
	 * @access  public
	 * @return mixed
	 */
	public function get_ga_tracking() {
		return isset( $this->settings['ga_tracking'] ) ? $this->settings['ga_tracking'] : false;
	}

	/**
	 * Getter for custom messages(share variations) option.
	 *
	 * @since   8.0.0
	 * @access  public
	 * @return mixed
	 */
	public function get_custom_messages() {
		return isset( $this->settings['custom_messages'] ) ? $this->settings['custom_messages'] : false;
	}

	/**
	 * Getter for custom messages order.
	 *
	 * @since   8.2.2
	 * @access  public
	 * @return mixed
	 */
	public function get_custom_messages_share_order() {
		return isset( $this->settings['custom_messages_share_order'] ) ? $this->settings['custom_messages_share_order'] : false;
	}

	/**
	 * Getter for instant sharing option.
	 *
	 * @since   8.1.1
	 * @access  public
	 * @return mixed
	 */
	public function get_instant_sharing() {
		return isset( $this->settings['instant_share'] ) ? $this->settings['instant_share'] : false;
	}

	/**
	 * Getter for Instant Sharing Default option.
	 *
	 * @since 9.0.6
	 * @access public
	 * @return bool
	 */
	public function get_instant_sharing_by_default() {
		$post_id = get_the_ID();
		if ( $post_id ) {
			$post = get_post( $post_id );
			if ( $post && $post->post_status === 'publish' ) {
				return false;
			}
		}

		return isset( $this->settings['instant_share_default'] ) ? $this->settings['instant_share_default'] : false;
	}

	/**
	 * Getter for Update Post Published Date After Share feature.
	 *
	 * @since 9.0.6
	 * @access public
	 * @return bool
	 */
	public function get_update_post_published_date() {
		return isset( $this->settings['update_post_published_date'] ) ? $this->settings['update_post_published_date'] : false;
	}

	/**
	 * Getter for removing invalid characters from shared posts (X, LinkedIn, Bluesky).
	 *
	 * @access public
	 * @return bool
	 */
	public function get_remove_invalid_characters() {
		return ! empty( $this->settings['remove_invalid_characters'] );
	}

}
