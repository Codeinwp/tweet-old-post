<?php
/**
 * The model for the post format options of the plugin.
 *
 * @link       https://themeisle.com
 * @since      8.0.0
 *
 * @package    Rop
 * @subpackage Rop/admin/models
 */

/**
 * Class Rop_Post_Format_Model
 *
 * The post format options of one account. The keys come from the service defaults in
 * Rop_Global_Settings; the values are read back from the database, so they stay mixed.
 *
 * @phpstan-type RopPostFormat array{
 *     wpml_language?: mixed,
 *     post_content: mixed,
 *     custom_meta_field: mixed,
 *     maximum_length: mixed,
 *     custom_text: mixed,
 *     custom_text_pos: mixed,
 *     include_link: mixed,
 *     url_from_meta: mixed,
 *     url_meta_key: mixed,
 *     short_url: mixed,
 *     short_url_service: mixed,
 *     hashtags: mixed,
 *     hashtags_length: mixed,
 *     hashtags_common: mixed,
 *     hashtags_custom: mixed,
 *     hashtags_randomize: mixed,
 *     shortner_credentials: mixed,
 *     image: mixed,
 *     utm_campaign_medium: mixed,
 *     utm_campaign_name: mixed,
 *     share_link_in_comment?: mixed,
 *     share_link_text?: mixed,
 *     x_premium?: mixed,
 *     keyword_filter?: mixed,
 *     exclude_keywords?: mixed,
 *     ...
 * }
 */
class Rop_Post_Format_Model extends Rop_Model_Abstract {

	/**
	 * Holds the post format data.
	 *
	 * @since   8.0.0
	 * @access  private
	 * @var     array<string, RopPostFormat> $post_format The post format options array.
	 */
	private $post_format = array();

	/**
	 * Holds the default post format global options.
	 *
	 * @since   8.0.0
	 * @access  private
	 * @var     array<string, mixed> $defaults The post format default options, of one service or of all services.
	 */
	private $defaults;

	/**
	 * Holds the current service name.
	 *
	 * @since   8.0.0
	 * @access  private
	 * @var     string|false $service_name The current service name, false for all services.
	 */
	private $service_name;

	/**
	 * Rop_Post_Format_Model constructor.
	 *
	 * @since   8.0.0
	 * @access  public
	 *
	 * @param   string|false $service_name The name of the service. Default false. Returns all.
	 */
	public function __construct( $service_name = false ) {
		parent::__construct();
		$global_settings    = new Rop_Global_Settings();
		$this->defaults     = $global_settings->get_default_post_format( $service_name );
		$this->service_name = $service_name;
		$this->post_format  = ( $this->get( 'post_format' ) != null ) ? $this->get( 'post_format' ) : array();
	}

	/**
	 * Utility method to retrieve post_format from DB
	 * and merge them with the global defaults,
	 *
	 * @since   8.0.0
	 * @access  public
	 *
	 * @param   string|false $account_id The account ID for which to retrieve options.
	 *
	 * @return ($account_id is non-falsy-string ? RopPostFormat|array{} : array<string, RopPostFormat>)
	 */
	public function get_post_format( $account_id = false ) {
		$post_format_from_db = $this->get_post_formats();
		if ( empty( $account_id ) ) {
			return $post_format_from_db;
		}
		$selected_post_format = array();
		if ( isset( $post_format_from_db[ $account_id ] ) ) {
			$selected_post_format = $post_format_from_db[ $account_id ];
		}

		return $selected_post_format;
	}

	/**
	 * Return post formats array.
	 *
	 * @return array<string, RopPostFormat> Array of formats.
	 */
	public function get_post_formats() {
		$services        = new Rop_Services_Model();
		$active_accounts = $services->get_active_accounts();

		$saved_formats = $this->get( 'post_format' );
		$saved_formats = ( is_array( $saved_formats ) ) ? $saved_formats : array();
		$valid_formats = array();
		foreach ( $active_accounts as $account_id => $data ) {
			$valid_formats[ $account_id ] = isset( $saved_formats[ $account_id ] ) ? $saved_formats[ $account_id ] : ( empty( $this->service_name ) ? $this->defaults[ $data['service'] ] : $this->defaults );
		}

		return $valid_formats;
	}

	/**
	 * Method to add a post format per. account. Clears the account's queue so it refills under the saved filters.
	 *
	 * @since   8.0.0
	 * @access  public
	 *
	 * @param   string               $account_id The account ID for which to add post format.
	 * @param   array<string, mixed> $data The post format data.
	 *
	 * @return void
	 */
	public function add_update_post_format( $account_id, $data ) {
		$data                             = wp_parse_args( $data, $this->defaults );
		$this->post_format[ $account_id ] = $data;
		$this->set( 'post_format', $this->post_format );
		( new Rop_Queue_Model() )->clear_queue( $account_id );
	}

	/**
	 * Method to remove a post format per. account. Clears the account's queue so it refills under the default filters.
	 *
	 * @since   8.0.0
	 * @access  public
	 *
	 * @param   string $account_id The account ID for which to update post format.
	 *
	 * @return void
	 */
	public function remove_post_format( $account_id ) {
		unset( $this->post_format[ $account_id ] );

		$this->set( 'post_format', $this->post_format );
		( new Rop_Queue_Model() )->clear_queue( $account_id );
	}

}
