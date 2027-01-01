<?php

/**
 * The admin-specific functionality of the plugin.
 *
 * @link       https://themeisle.com/
 * @since      8.0.0
 *
 * @package    Rop
 * @subpackage Rop/admin
 */

/**
 * The admin-specific functionality of the plugin.
 *
 * Defines the plugin name, version, and two examples hooks for how to
 * enqueue the admin-specific stylesheet and JavaScript.
 *
 * @package    Rop
 * @subpackage Rop/admin
 * @author     ThemeIsle <friends@themeisle.com>
 *
 * @phpstan-import-type RopShareArgs from Rop_Services_Model
 */
class Rop_Admin {

	/**
	 * Accounts the instant share being queued asked for; null outside of one.
	 *
	 * @var array<int, array-key>|null
	 */
	private static $instant_share_accounts = null;

	/**
	 * Instant share meta a REST post request saves, keyed by post ID.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private static $rest_selection = array();

	/**
	 * Posts as they were before the updates still running, keyed by post ID; used on WordPress < 5.6.
	 *
	 * @var array<int, list<WP_Post>>
	 */
	private static $posts_before = array();

	/**
	 * Posts whose share waits for the running REST request to succeed, keyed by request object ID.
	 * A post the request has not created yet has the ID 0.
	 *
	 * @var array<int, array{post_id: int, post_before: WP_Post|null}>
	 */
	private static $rest_saves = array();

	/**
	 * Allowed screen ids used for assets enqueue.
	 *
	 * @var array{dashboard: string, exclude: string, publish_now: array<int|string, string>} Array of script vs. page slugs. If page slugs is an array, then an exact match will occur.
	 */
	private $allowed_screens;

	const RN_LINK = 'https://revive.social/plugins/revive-network/';
	/**
	 * The ID of this plugin.
	 *
	 * @since    8.0.0
	 * @access   private
	 * @var      string $plugin_name The ID of this plugin.
	 */
	private $plugin_name;

	/**
	 * The version of this plugin.
	 *
	 * @since    8.0.0
	 * @access   private
	 * @var      string $version The current version of this plugin.
	 */
	private $version;

	/**
	 * Initialize the class and set its properties.
	 *
	 * @param string $plugin_name The name of this plugin.
	 * @param string $version The version of this plugin.
	 *
	 * @since    8.0.0
	 */
	public function __construct( $plugin_name = '', $version = '' ) {

		$this->plugin_name = $plugin_name;
		$this->version     = $version;
		$this->set_allowed_screens();
		add_action( 'admin_notices', array( &$this, 'display_global_status_warning' ) );

		$global_settings = new Rop_Global_Settings();
		add_filter(
			'rop_pro_plan',
			function() use ( $global_settings ) {
				return $global_settings->license_type();
			}
		);

		add_filter( 'themeisle_sdk_blackfriday_data', array( $this, 'add_black_friday_data' ) );
	}


	/**
	 * Will display an admin notice if there are ROP_STATUS_ALERT consecutive errors.
	 *
	 * @since 8.4.4
	 * @access public
	 *
	 * @return void
	 */
	public function display_global_status_warning() {
		$log                  = new Rop_Logger();
		$is_status_logs_alert = $log->is_status_error_necessary(); // true | false
		if ( $is_status_logs_alert && current_user_can( 'manage_options' ) ) {
			?>
			<div id="rop-status-error" class="notice notice-error is-dismissible">
				<p>
					<strong><?php echo esc_html( Rop_I18n::get_labels( 'general.plugin_name' ) ); ?></strong>:
					<?php echo Rop_I18n::get_labels( 'general.status_error_global' ); ?>
				</p>
			</div>
			<?php
		}
	}

	/**
	 * Register the stylesheets for the admin area.
	 *
	 * @since    8.0.0
	 *
	 * @return void
	 */
	public function enqueue_styles() {

		$page = $this->get_current_page();

		if ( empty( $page ) ) {
			// Always enqueue notices style
			wp_enqueue_style( $this->plugin_name . '_admin_notices', ROP_LITE_URL . 'assets/css/admin-notices.css', '', $this->version, 'all' );
			return;
		}

		$deps = array();
		if ( 'publish_now' !== $page ) {
			wp_enqueue_style( $this->plugin_name . '_core', ROP_LITE_URL . 'assets/css/rop_core.css', array(), $this->version, 'all' );
			$deps = array( $this->plugin_name . '_core' );
		}

		wp_enqueue_style( $this->plugin_name, ROP_LITE_URL . 'assets/css/rop.css', $deps, $this->version, 'all' );
		wp_enqueue_style( $this->plugin_name . '_fa', ROP_LITE_URL . 'assets/css/font-awesome.min.css', array(), $this->version );

	}

	/**
	 * Check if a shortener is in use.
	 *
	 * @param non-empty-string $shortener The shortener to check.
	 *
	 * @return bool If shortener is in use.
	 * @since    8.1.5
	 */
	public function check_shortener_service( $shortener ) {

		$model       = new Rop_Post_Format_Model;
		$post_format = $model->get_post_format();

		$shorteners = array();

		foreach ( $post_format as $account_id => $option ) {
			$shorteners[] = $option['short_url_service'];
		}

		return ( in_array( $shortener, $shorteners ) ) ? true : false;
	}

	/**
	 * Show notice to upgrade bitly.
	 *
	 * @since    8.1.5
	 *
	 * @return void
	 */
	public function bitly_shortener_upgrade_notice() {

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( ! $this->check_shortener_service( 'bit.ly' ) ) {
			return;
		}

		$bitly = get_option( 'rop_shortners_bitly' );

		if ( ! is_array( $bitly ) ) {
			return;
		}

		if ( array_key_exists( 'generic_access_token', $bitly['bitly_credentials'] ) ) {
			return;
		}
		?>
		<div class="notice notice-error is-dismissible">
			<?php echo sprintf( __( '%1$s%2$sRevive Social:%3$s Please upgrade your Bit.ly keys. See this %4$sarticle for instructions.%5$s%6$s', 'tweet-old-post' ), '<p>', '<b>', '</b>', '<a href="' . esc_url( Rop_I18n::docs_url( 'getting-started/how-to-connect-bit-ly-to-revive-old-posts', 'bitly', 'admin-notice' ) ) . '" target="_blank">', '</a>', '</p>' ); ?>
		</div>
		<?php
	}

	/**
	 * Initialize the class and set its properties.
	 *
	 * @since    8.1.5
	 *
	 * @return void
	 */
	private function set_allowed_screens() {

		$general_settings = new Rop_Settings_Model;

		$post_types           = wp_list_pluck( $general_settings->get_selected_post_types(), 'value' );
		$attachment_post_type = array_search( 'attachment', $post_types );

		if ( ! empty( $attachment_post_type ) ) {
			unset( $post_types[ $attachment_post_type ] );
		}

		$this->allowed_screens = array(
			'dashboard'   => 'TweetOldPost',
			'exclude'     => 'rop_content_filters',
			'publish_now' => $post_types,
		);

	}

	/**
	 * Return current ROP admin page.
	 *
	 * @return false|'dashboard'|'exclude'|'publish_now' Page slug.
	 */
	private function get_current_page() {
		$screen = get_current_screen();

		if ( ! isset( $screen->id ) ) {
			return false;
		}
		$page = false;
		foreach ( $this->allowed_screens as $script => $id ) {
			if ( is_array( $id ) ) {
				foreach ( $id as $page_id ) {
					if ( $screen->id === $page_id ) {
						$page = $script;
						break;
					}
				}
			} else {
				if ( strpos( $screen->id, $id ) !== false ) {
					$page = $script;
					continue;
				}
			}
		}

		return $page;
	}

	/**
	 * Whether we will display the toast message related to facebook
	 *
	 * @return false
	 * @since 8.4.3
	 */
	private function facebook_exception_toast_display() {
		$show_the_toast = get_option( 'rop_facebook_domain_toast', 'no' );
		// Will comment this return for now, might be of use later on.
		// return filter_var( $show_the_toast, FILTER_VALIDATE_BOOLEAN );
		return false;
	}

	/**
	 * Method used to decide whether or not to limit taxonomy select
	 *
	 * @return  0|1
	 * @since   8.5.0
	 * @access  public
	 */
	public function limit_tax_dropdown_list() {
		$installed_at_version = get_option( 'rop_first_install_version' );
		if ( empty( $installed_at_version ) ) {
			return 0;
		}
		if ( version_compare( $installed_at_version, '8.5.3', '>=' ) ) {
			return 1;
		}

		return 0;
	}

	/**
	 * Method used to decide whether or not to limit taxonomy select
	 *
	 * @return  0|1
	 * @since   8.6.0
	 * @access  public
	 */
	public function limit_remote_cron_system() {
		$installed_at_version = get_option( 'rop_first_install_version' );
		if ( empty( $installed_at_version ) ) {
			return 0;
		}
		if ( version_compare( $installed_at_version, '8.6.0', '>=' ) ) {
			return 1;
		}

		return 0;
	}

	/**
	 * Method used to decide whether or not to limit exclude posts.
	 *
	 * @return  0|1
	 * @since   8.5.4
	 * @access  public
	 */
	public function limit_exclude_list() {
		$installed_at_version = get_option( 'rop_first_install_version' );
		if ( empty( $installed_at_version ) ) {
			return 0;
		}
		if ( version_compare( $installed_at_version, '8.5.4', '>=' ) ) {
			return 1;
		}

		return 0;
	}

	/**
	 * Register the JavaScript for the admin area.
	 *
	 * @since    8.0.0
	 *
	 * @return void
	 */
	public function enqueue_scripts() {

		$page = $this->get_current_page();
		if ( empty( $page ) ) {
			return;
		}

		wp_enqueue_media();
		wp_register_script( $this->plugin_name . '-dashboard', ROP_LITE_URL . 'assets/js/build/dashboard.js', array('wp-url'), ( ROP_DEBUG ) ? time() : $this->version, false );
		wp_register_script( $this->plugin_name . '-exclude', ROP_LITE_URL . 'assets/js/build/exclude.js', array(), ( ROP_DEBUG ) ? time() : $this->version, false );

		$rop_api_settings = array(
			'root'      => esc_url_raw( rest_url( '/tweet-old-post/v8/api/' ) ),
			'dashboard' => admin_url( 'admin.php?page=TweetOldPost' ),
		);
		if ( current_user_can( 'manage_options' ) ) {
			$rop_api_settings = array(
				'root'       => esc_url_raw( rest_url( '/tweet-old-post/v8/api/' ) ),
				'nonce'      => wp_create_nonce( 'wp_rest' ),
				'dashboard' => admin_url( 'admin.php?page=TweetOldPost' ),
			);
		}

		$services        = new Rop_Services_Model();
		$li_service      = new Rop_Linkedin_Service();
		$tmblr_service   = new Rop_Tumblr_Service();
		$active_accounts = $services->get_active_accounts();

		$added_services = $services->get_authenticated_services();
		$added_networks = 0;
		$accounts_count = count( $added_services );
		if ( $added_services ) {

			$uniq_auth_accounts = array();

			foreach ( $added_services as $key => $service ) {
				if ( isset( $service['service'] ) && ! in_array( $service['service'], $uniq_auth_accounts, true ) ) {
					$uniq_auth_accounts[] = $service['service'];
				}
			}

			$added_networks = count( $uniq_auth_accounts );
		}

		$global_settings = new Rop_Global_Settings();
		$settings        = new Rop_Settings_Model();

		$rop_api_settings['license_data_view']               = $global_settings->get_license_data_view();
		$rop_api_settings['license_type']                    = $global_settings->license_type();
		$rop_api_settings['fb_domain_toast_display']         = $this->facebook_exception_toast_display();
		$rop_api_settings['labels']                          = Rop_I18n::get_labels_frontend();
		$rop_api_settings['upsell_link']                     = Rop_I18n::UPSELL_LINK;
		$rop_api_settings['docs_link']                       = esc_url_raw( Rop_I18n::docs_url( '', 'documentation', 'dashboard' ) );
		$rop_api_settings['pro_installed']                   = ( defined( 'ROP_PRO_VERSION' ) ) ? true : false;
		$rop_api_settings['show_li_app_btn']                 = $li_service->rop_show_li_app_btn();
		$rop_api_settings['show_tmblr_app_btn']              = $tmblr_service->rop_show_tmblr_app_btn();
		$rop_api_settings['staging']                         = $this->rop_site_is_staging();
		$rop_api_settings['rop_get_wpml_active_status']      = $this->rop_get_wpml_active_status();
		$rop_api_settings['rop_get_yoast_seo_active_status'] = $this->rop_get_yoast_seo_active_status();
		$rop_api_settings['rop_is_edit_post_screen']         = $this->rop_is_edit_post_screen();
		$rop_api_settings['rop_get_wpml_languages']          = $this->rop_get_wpml_languages();
		$rop_api_settings['hide_own_app_option']             = $this->rop_hide_add_own_app_option();
		$rop_api_settings['debug']                           = ( ( ROP_DEBUG ) ? 'yes' : 'no' );
		$rop_api_settings['tax_apply_limit']                 = $this->limit_tax_dropdown_list();
		$rop_api_settings['remote_cron_type_limit']          = $this->limit_remote_cron_system();
		$rop_api_settings['exclude_apply_limit']             = $this->limit_exclude_list();
		$rop_api_settings['publish_now']                     = array(
			'instant_share_enabled' => $settings->get_instant_sharing(),
			'instant_share_by_default' => $settings->get_instant_sharing_by_default(),
			'accounts' => $active_accounts,
		);
		$rop_api_settings['custom_messages']                 = $settings->get_custom_messages();
		$rop_api_settings['added_networks']                  = $added_networks;
		$rop_api_settings['rop_cron_remote']                 = filter_var( get_option( 'rop_use_remote_cron', false ), FILTER_VALIDATE_BOOLEAN );
		$rop_api_settings['rop_cron_remote_agreement']       = filter_var( get_option( 'rop_remote_cron_terms_agree', false ), FILTER_VALIDATE_BOOLEAN );

		$admin_url = get_admin_url( get_current_blog_id(), 'admin.php?page=TweetOldPost' );
		$token     = get_option( ROP_INSTALL_TOKEN_OPTION );
		$signature = md5( $admin_url . $token );

		$rop_auth_app_data = array(
			'adminEmail'          => rawurlencode( base64_encode( get_option( 'admin_email' ) ) ),
			'authAppUrl'          => ROP_AUTH_APP_URL,
			'authAppFacebookPath' => ROP_APP_FACEBOOK_PATH,
			'authAppTwitterPath'  => ROP_APP_TWITTER_PATH,
			'authAppLinkedInPath' => ROP_APP_LINKEDIN_PATH,
			'authAppTumblrPath'   => ROP_APP_TUMBLR_PATH,
			'authAppGmbPath'      => ROP_APP_GMB_PATH,
			'authAppVkPath'       => ROP_APP_VK_PATH,
			'authToken'           => $token,
			'adminUrl'            => urlencode( $admin_url ),
			'authSignature'       => $signature,
			'pluginVersion'       => ROP_LITE_VERSION,
		);

		if ( 'publish_now' === $page ) {
			$rop_api_settings['publish_now'] = apply_filters( 'rop_publish_now_attributes', $rop_api_settings['publish_now'] );
			if ( self::is_classic_editor() ) {
				wp_register_script( $this->plugin_name . '-publish_now', ROP_LITE_URL . 'assets/js/build/publish_now.js', array(), ( ROP_DEBUG ) ? time() : $this->version, false );
			} else {
				$asset_file = include ROP_LITE_PATH . '/assets/js/react/build/index.asset.php';
				wp_register_script(
					$this->plugin_name . '-publish_now',
					ROP_LITE_URL . 'assets/js/react/build/index.js',
					$asset_file['dependencies'],
					$asset_file['version'],
					false
				);
			}
		}

		$rop_api_settings['tracking']           = 'yes' === get_option( 'tweet_old_post_logger_flag', 'no' );
		$rop_api_settings['tracking_info_link'] = esc_url_raw( Rop_I18n::docs_url( 'general-guides/revive-old-posts-usage-tracking', 'usage-tracking', 'general-settings' ) );

		$is_new_user  = (int) get_option( 'rop_is_new_user', 0 );
		$install_time = ! $is_new_user ? (int) get_option( 'rop_first_install_date', 0 ) : 0;

		if ( ! $is_new_user && ( $install_time && $install_time >= strtotime( '-1 hour' ) ) ) {
			$is_new_user = update_option( 'rop_is_new_user', 1 );
		}

		$rop_api_settings['is_new_user']           = $is_new_user;
		$rop_api_settings['webhook_pro_available'] = defined( 'ROP_PRO_VERSION' ) && version_compare( ROP_PRO_VERSION, '3.1.0', '>=' ) ? true : false;

		wp_localize_script( $this->plugin_name . '-' . $page, 'ropApiSettings', $rop_api_settings );
		wp_add_inline_script( $this->plugin_name . '-' . $page, 'var ROP_ASSETS_URL = ' . wp_json_encode( ROP_LITE_URL . 'assets/' ) . ';', 'before' );
		wp_localize_script( $this->plugin_name . '-' . $page, 'ropAuthAppData', $rop_auth_app_data );
		wp_enqueue_script( $this->plugin_name . '-' . $page );

		// Deregister the LMS vue-libs script for the ROP dashboard and exclude the page.
		if ( function_exists( 'learn_press_get_current_version' ) && wp_script_is( $this->plugin_name . '-' . $page ) ) {
			wp_deregister_script( 'vue-libs' );
		}

		$is_post_sharing_active = ( new Rop_Cron_Helper() )->get_status() ? 'yes' : 'no';

		if ( ! defined( 'TI_E2E_TESTING' ) || ! TI_E2E_TESTING ) {
			add_filter(
				'themeisle-sdk/survey/' . ROP_PRODUCT_SLUG,
				function( $data, $page_slug ) use ( $accounts_count, $is_post_sharing_active ) {
					$data = $this->get_survey_metadata();

					$extra_attributes = array(
						'accounts_number'      => min( 20, $accounts_count ),
						'post_sharing_enabled' => $is_post_sharing_active,
					);

					$data['attributes'] = array_merge( $data['attributes'], $extra_attributes );

					return $data;
				},
				10,
				2
			);
		}
		// The SDK can show its Help button, survey and AI Connect notice on any screen marked
		// internal, so mark only Revive's own menu pages. $page cannot tell: "Publish now"
		// loads on any screen whose ID matches a saved post type, core screens included.
		$own_pages = array(
			get_plugin_page_hookname( 'TweetOldPost', '' ),
			get_plugin_page_hookname( 'rop_content_filters', 'TweetOldPost' ),
		);
		if ( in_array( get_current_screen()->id, $own_pages, true ) ) {
			do_action( 'themeisle_internal_page', ROP_PRODUCT_SLUG, 'dashboard' );
		}
	}

	/**
	 * Set our supported mime types.
	 *
	 * @return array{image: array<int, string>, video: array<int, string>, all: non-empty-array<int, string>}
	 * @since   8.1.0
	 * @access  public
	 */
	public function rop_supported_mime_types() {

		$accepted_mime_types = array();

		$image_mime_types = apply_filters(
			'rop_accepted_image_mime_types',
			array(
				'image/jpeg',
				'image/png',
				'image/gif',
			)
		);

		$video_mime_types = apply_filters(
			'rop_accepted_video_mime_types',
			array(
				'video/mp4',
				'video/x-m4v',
				'video/quicktime',
				'video/x-ms-asf',
				'video/x-ms-wmv',
				'video/avi',
			)
		);

		$accepted_mime_types['image'] = $image_mime_types;

		$accepted_mime_types['video'] = $video_mime_types;
		// We use empty for non-attachament posts query.
		$accepted_mime_types['all'] = array_merge( $image_mime_types, $video_mime_types, array( '' ) );

		return $accepted_mime_types;

	}

	/**
	 * Detects if is a staging environment
	 *
	 * @param int|string $post_id The post ID, or empty for the current post.
	 *
	 * @return    bool   true/false
	 * @since     8.0.4
	 */
	public static function rop_site_is_staging( $post_id = '' ) {

		if ( get_post_type( $post_id ) === 'revive-network-share' ) {
			return apply_filters( 'rop_dont_work_on_staging', false ); // Allow Revive Network shares to go through by default
		}

		// This would also cover local wp installations
		if ( function_exists( 'wp_get_environment_type' ) ) {
			if ( wp_get_environment_type() !== 'production' ) {
				return apply_filters( 'rop_dont_work_on_staging', true );
			}
		}

		$rop_known_staging = array(
			'IS_WPE_SNAPSHOT',
			'KINSTA_DEV_ENV',
			'WPSTAGECOACH_STAGING',
		);

		foreach ( $rop_known_staging as $rop_staging_const ) {
			if ( defined( $rop_staging_const ) ) {

				return apply_filters( 'rop_dont_work_on_staging', true );

			}
		}
		// wp engine staging function
		if ( function_exists( 'is_wpe_snapshot' ) ) {
			if ( is_wpe_snapshot() ) {

				return apply_filters( 'rop_dont_work_on_staging', true );

			}
		}
		// JETPACK_STAGING_MODE if jetpack is installed and picks up on a staging environment we're not aware of
		if ( defined( 'JETPACK_STAGING_MODE' ) && JETPACK_STAGING_MODE == true ) {
			return apply_filters( 'rop_dont_work_on_staging', true );
		}

		return false;

	}

	/**
	 * Legacy auth callback.
	 *
	 * @return void
	 */
	public function legacy_auth() {
		// TODO Remove this method if we're only going to allow simple
		// Connecting a social account is an administrative action. Bail for any
		// user without the capability so this admin_init callback can't be used
		// by lower-privilege users to trigger the authorization flow.
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$code    = sanitize_text_field( isset( $_GET['code'] ) ? $_GET['code'] : '' );
		$state   = sanitize_text_field( isset( $_GET['state'] ) ? $_GET['state'] : '' );
		$network = sanitize_text_field( isset( $_GET['network'] ) ? $_GET['network'] : '' );
		/**
		 * Legacy Twitter callbacks use a token and verifier.
		 */
		if ( ( empty( $code ) && empty( $state ) ) && $network !== 'twitter' ) {
			return;
		}

		$oauth_token    = sanitize_text_field( isset( $_GET['oauth_token'] ) ? $_GET['oauth_token'] : '' );
		$oauth_verifier = sanitize_text_field( isset( $_GET['oauth_verifier'] ) ? $_GET['oauth_verifier'] : '' );
		/**
		 * Legacy Twitter callbacks use a token and verifier.
		 */
		if ( ( empty( $oauth_token ) || empty( $oauth_verifier ) ) && $network === 'twitter' && ( empty( $code ) || empty( $state ) ) ) {
			return;
		}

		/**
		 * For mastodon code/state params.
		 */
		if ( ( empty( $oauth_token ) || empty( $oauth_verifier ) ) && $state === 'mastodon' ) {
			$network = $state;
		}
		switch ( $network ) {
			case 'linkedin':
				$lk_service = new Rop_Linkedin_Service();
				$lk_service->authorize();
				break;
			case 'twitter':
				$twitter_service = new Rop_Twitter_Service();
				$twitter_service->authorize();
				break;
			case 'pinterest':
				$pinterest_service = new Rop_Pinterest_Service();
				$pinterest_service->authorize();
				break;
			case 'mastodon':
				$mastodon_service = new Rop_Mastodon_Service();
				$mastodon_service->authorize();
				break;
			default:
				$fb_service = new Rop_Facebook_Service();
				$fb_service->authorize();
		}
	}

	/**
	 * The display method for the main dashboard of ROP.
	 *
	 * @since   8.0.0
	 * @access  public
	 *
	 * @return void
	 */
	public function rop_main_page() {
		$this->wrong_pro_version();
		?>
		<div id="rop_core" style="margin: 20px 20px 40px 0;">
			<main-page-panel></main-page-panel>
		</div>
		<?php
	}


	/**
	 * Notice for wrong pro version usage.
	 *
	 * @return void
	 */
	private function wrong_pro_version() {
		if ( defined( 'ROP_PRO_VERSION' ) && ( - 1 === version_compare( ROP_PRO_VERSION, '2.0.0' ) ) ) {
			?>
			<div class="error">
				<p>In order to use the premium features for <b>v8.0</b> of Revive Social you will need to update the
					Premium addon to at least 2.0. In case that you don't see the update, please download from your <a
							href="https://revive.social/your-purchases/" target="_blank">purchase history</a></p>
			</div>
			<?php
		}
	}

	/**
	 * The display method for the main page.
	 *
	 * @since   8.0.0
	 * @access  public
	 *
	 * @return void
	 */
	public function content_filters() {
		$this->wrong_pro_version();
		?>
		<div id="rop_content_filters" style="margin: 20px 20px 40px 0;">
			<exclude-posts-page></exclude-posts-page>
		</div>
		<?php
	}

	/**
	 * Add admin menu items for plugin.
	 *
	 * @since   8.0.0
	 * @access  public
	 *
	 * @return void
	 */
	public function menu_pages() {
		add_menu_page(
			__( 'Revive Social', 'tweet-old-post' ),
			__( 'Revive Social', 'tweet-old-post' ),
			'manage_options',
			'TweetOldPost',
			array(
				$this,
				'rop_main_page',
			),
			'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAxMjIuMyAxMjIuMyI+PGRlZnM+PHN0eWxlPi5he2ZpbGw6I2U2ZTdlODt9PC9zdHlsZT48L2RlZnM+PHRpdGxlPkFzc2V0IDI8L3RpdGxlPjxwYXRoIGNsYXNzPSJhIiBkPSJNNjEuMTUsMEE2MS4xNSw2MS4xNSwwLDEsMCwxMjIuMyw2MS4xNSw2MS4yMiw2MS4yMiwwLDAsMCw2MS4xNSwwWm00MC41NCw2MC4xMUw4Ni41Nyw3NS42Miw0Ny45MywzMi4zOWwtMzMuMDcsMjdIMTJhNDkuMTksNDkuMTksMCwwLDEsOTguMzUsMS4yNFpNMTA5LjM1LDcxYTQ5LjIsNDkuMiwwLDAsMS05Ni42My0xLjJoNS44NEw0Ni44LDQ2Ljc0LDg2LjI0LDkwLjg2bDE5LjU3LTIwLjA3WiIvPjwvc3ZnPg=='
		);
		add_submenu_page(
			'TweetOldPost',
			__( 'Dashboard', 'tweet-old-post' ),
			__( 'Dashboard', 'tweet-old-post' ),
			'manage_options',
			'TweetOldPost',
			array(
				$this,
				'rop_main_page',
			),
			0
		);
		add_submenu_page(
			'TweetOldPost',
			__( 'Exclude Posts', 'tweet-old-post' ),
			__( 'Exclude Posts', 'tweet-old-post' ),
			'manage_options',
			'rop_content_filters',
			array(
				$this,
				'content_filters',
			)
		);
		if ( ! defined( 'REVIVE_NETWORK_VERSION' ) ) {
			$rss_to_social = __( 'RSS to Social', 'tweet-old-post' ) . '<span id="rop-rn-menu" class="dashicons dashicons-external" style="font-size:initial;"></span>';
			add_action(
				'admin_footer',
				function () {
					?>
				<script type="text/javascript">
					jQuery(document).ready(function ($) {
						$('.tsdk-upg-menu-item').parent().attr('target', '_blank');
						$('#rop-rn-menu').parent().attr('target', '_blank');
					});
				</script>
					<?php
				}
			);

			global $submenu;
			if ( isset( $submenu['TweetOldPost'] ) ) {
				$submenu['TweetOldPost'][2] = array(
					$rss_to_social,
					'manage_options',
					tsdk_utmify( self::RN_LINK, 'admin', 'admin_menu' ),
				);
			}
		}
	}

	/**
	 * Publish now upsell
	 *
	 * @since   8.1.0
	 * @access  public
	 *
	 * @return void
	 */
	public function publish_now_upsell() {
		$page = $this->get_current_page();
		if ( empty( $page ) ) {
			return;
		}
		$global_settings = new Rop_Global_Settings;
		$settings        = new Rop_Settings_Model;

		$services        = new Rop_Services_Model();
		$active_accounts = $services->get_active_accounts();

		if ( $settings->get_instant_sharing() && count( $active_accounts ) >= 2 && ! defined( 'ROP_PRO_VERSION' ) ) {
			echo '<div class="misc-pub-section  " style="font-size: 11px;text-align: center;line-height: 1.7em;color: #888;"><span class="dashicons dashicons-lock"></span>' .
				__(
					'Share to more accounts by upgrading to the extended version for ',
					'tweet-old-post'
				) . '<a href="' . tsdk_utmify( Rop_I18n::UPSELL_LINK, 'editor', 'publish_now' ) . '" target="_blank">Revive Social </a>
						</div>';
		}
	}

	/**
	 * Check if we are using the classic editor.
	 *
	 * WPBakery's backend editor and Disable Gutenberg are detected directly. Everything else,
	 * including the Classic Editor plugin's per-user and per-post choice, follows core's
	 * block editor filters, which is how those plugins switch the editor.
	 *
	 * @return bool
	 * @since 8.0.0
	 */
	public static function is_classic_editor() {
		if ( isset( $_GET['wpb-backend-editor'] ) ) {
			// If the wpb-backend-editor is set, we are using the classic editor via WPBakery.
			return true;
		}

		// disable-gutenberg plugin is active.
		if ( class_exists( 'DisableGutenberg' ) ) {
			return true;
		}

		$post_id = ! empty( $_GET['post'] ) ? (int) $_GET['post'] : 0;

		return self::is_block_editor_disabled( $post_id );
	}

	/**
	 * Check whether WordPress disables the block editor for the post being edited.
	 *
	 * Honors the `use_block_editor_for_post` filter, which plugins such as Classic Editor +
	 * use instead of the post type filter. A new post is checked as an auto-draft of the
	 * requested post type, since this can run before core creates the draft.
	 *
	 * @param int $post_id The edited post ID, 0 on the new post screen.
	 *
	 * @return bool
	 */
	private static function is_block_editor_disabled( int $post_id ): bool {
		// WordPress before 5.0 has no block editor.
		if ( ! function_exists( 'use_block_editor_for_post' ) ) {
			return true;
		}

		// Block editor meta box save; core would also check its nonce here.
		if ( isset( $_GET['meta-box-loader'] ) ) {
			return false;
		}

		if ( $post_id ) {
			$post = get_post( $post_id );
		} else {
			$post_type = ! empty( $_GET['post_type'] ) ? sanitize_key( $_GET['post_type'] ) : 'post';
			$post      = new WP_Post(
				(object) array(
					'post_type'   => $post_type,
					'post_status' => 'auto-draft',
					// Stops get_post() from reloading post ID 0.
					'filter'      => 'raw',
				)
			);
		}

		return $post && ! use_block_editor_for_post( $post );
	}

	/**
	 * Creates publish now metabox.
	 *
	 * @since   8.5.0
	 * @access  public
	 *
	 * @param string $screen The post type of the edit screen.
	 *
	 * @return void
	 */
	public function rop_publish_now_metabox( $screen ) {
		if ( ! self::is_classic_editor() ) {
			return;
		}

		$settings_model = new Rop_Settings_Model();

		// Get selected post types from General settings
		$screens = wp_list_pluck( $settings_model->get_selected_post_types(), 'value' );

		if ( empty( $screens ) ) {
			return;
		}

		if ( ! $settings_model->get_instant_sharing() ) {
			return;
		}

		$revive_network_post_type_key = array_search( 'revive-network-share', $screens, true );
		// Remove Revive Network post type. Publish now feature not available for RSS feed items.

		if ( ! empty( $revive_network_post_type_key ) ) {
			unset( $screens[ $revive_network_post_type_key ] );
		}

		foreach ( $screens as $screen ) {
			add_meta_box(
				'rop_publish_now_metabox',
				'Revive Social',
				array( $this, 'rop_publish_now_metabox_html' ),
				$screen,
				'side',
				'high'
			);
		}
	}

	/**
	 * Publish now metabox html.
	 *
	 * @since   8.5.0
	 * @access  public
	 *
	 * @return void
	 */
	public function rop_publish_now_metabox_html() {
		global $post;

		wp_nonce_field( 'rop_publish_now_nonce', 'rop_publish_now_nonce' );
		foreach ( ( new Rop_Queue_Model() )->get_queued_share_accounts( $post->ID ) as $account_id ) {
			printf( '<input type="hidden" name="rop_publish_now_loaded[]" value="%s">', esc_attr( (string) $account_id ) );
		}
		include_once ROP_LITE_PATH . '/includes/admin/views/publish_now.php';

		$this->publish_now_upsell();

	}

	/**
	 * Publish now attributes to be provided to the javascript.
	 *
	 * @param array<string, mixed> $default The default attributes.
	 *
	 * @return array{action: bool, page_active_accounts: mixed, ...<string, mixed>}
	 */
	public function publish_now_attributes( $default ) {
		global $post;

		$meta_value = get_post_meta( $post->ID, 'rop_publish_now', true );
		// Already-published posts only pre-check the box for a still-pending share; the instant-share default is for new posts.
		$default['action'] = 'publish' === get_post_status( $post ) ? 'yes' === $meta_value : 'no' !== $meta_value;
		$default['page_active_accounts'] = get_post_meta( $post->ID, 'rop_publish_now_accounts', true );

		return $default;
	}

	/**
	 * Handles the transition of post status from 'future' to 'publish'.
	 * Triggers the "publish now" functionality when a scheduled post is published.
	 * Closes a pending instant share when the post is unpublished, as only
	 * published posts are shared.
	 *
	 * @param string  $new_status The new status of the post.
	 * @param string  $old_status The previous status of the post.
	 * @param WP_Post $post       The post object.
	 *
	 * @return void
	 */
	public function transition_post_status( $new_status, $old_status, $post ) {
		if ( 'publish' === $old_status && 'publish' !== $new_status ) {
			Rop_Queue_Model::with_publish_now_lock(
				$post->ID,
				static function () use ( $post ): void {
					( new Rop_Queue_Model() )->cancel_pending_publish_now( $post->ID );
				}
			);
			return;
		}

		if ( $old_status !== 'future' || $new_status !== 'publish' ) {
			return;
		}

		// The share waits until the request has saved everything.
		if ( self::is_rest_share_held( $post->ID ) ) {
			return;
		}

		$this->maybe_publish_now( $post->ID, true, $new_status );
	}

	/**
	 * Publish now on post save, hooked to `wp_after_insert_post`.
	 *
	 * Routine edits of an already-published post must not re-queue shares from
	 * leftover meta; on those saves only an explicit metabox submission counts
	 * as sharing intent. Re-sharing from the Block Editor goes through the
	 * REST `share` endpoint instead, which forces the share.
	 *
	 * @param int          $post_id     The post ID.
	 * @param WP_Post      $post        The post object.
	 * @param bool         $update      Whether this is an update.
	 * @param WP_Post|null $post_before The post object before the update, null for new posts.
	 *
	 * @return void
	 */
	public function maybe_publish_now_after_insert( $post_id, $post, $update, $post_before ) {
		unset( self::$rest_selection[ $post_id ] );

		if ( $post_before instanceof WP_Post && 'publish' === $post_before->post_status ) {
			// The Classic metabox keeps the box checked while a share is still pending, so every
			// ordinary save of such a post submits `publish_now`. Re-queueing here would refresh
			// the history timestamp and let a long-stalled entry escape the expiration cutoff,
			// so leave a request that is already queued exactly as it is and add only new accounts.
			if ( ! empty( $_POST['publish_now'] ) ) {
				$this->queue_metabox_accounts( $post_id );
			}
			return;
		}

		// A held share of a scheduled post was not queued at its status change.
		$force = $post_before instanceof WP_Post && 'future' === $post_before->post_status && self::is_rest_share_held( $post_id );
		$this->maybe_publish_now( $post_id, $force );
	}

	/**
	 * Keep the post as it was before an update, for WordPress < 5.6.
	 *
	 * @param int     $post_id     The post ID.
	 * @param WP_Post $post_after  The post after the update.
	 * @param WP_Post $post_before The post before the update.
	 *
	 * @return void
	 */
	public function keep_post_before_update( $post_id, $post_after, $post_before ): void {
		self::$posts_before[ $post_id ][] = $post_before;
	}

	/**
	 * Publish now on post save for WordPress < 5.6, which has no `wp_after_insert_post`.
	 *
	 * @param int     $post_id The post ID.
	 * @param WP_Post $post    The post object.
	 * @param bool    $update  Whether this is an update.
	 *
	 * @return void
	 */
	public function maybe_publish_now_on_save( $post_id, $post, $update ): void {
		$post_before = isset( self::$posts_before[ $post_id ] ) ? array_pop( self::$posts_before[ $post_id ] ) : null;

		// queue_rest_share() handles it once the request has succeeded.
		if ( self::is_rest_share_held( $post_id ) || ( ! $update && self::is_rest_share_held( 0 ) ) ) {
			return;
		}

		$this->maybe_publish_now_after_insert( $post_id, $post, $update, $post_before );
	}

	/**
	 * Whether a running REST request holds the share of a post.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return bool
	 */
	private static function is_rest_share_held( int $post_id ): bool {
		return in_array( $post_id, array_column( self::$rest_saves, 'post_id' ), true );
	}

	/**
	 * Hold the share of the post a REST request creates or updates.
	 *
	 * @param mixed                                 $response The result to send, or null to run the callback.
	 * @param array<string, mixed>                  $handler  The route handler.
	 * @param WP_REST_Request<array<string, mixed>> $request  The request.
	 *
	 * @return mixed
	 */
	public function hold_rest_share( $response, $handler, $request ) {
		$post_id = absint( $request->get_param( 'id' ) );
		$post    = $post_id ? get_post( $post_id ) : null;

		if ( 'GET' !== $request->get_method() && self::is_posts_handler( $handler ) ) {
			self::$rest_saves[ spl_object_id( $request ) ] = array(
				'post_id'     => $post_id,
				'post_before' => $post,
			);
		}

		return $response;
	}

	/**
	 * Queue the share a REST request held, on WordPress < 5.6; a failed request queues nothing.
	 *
	 * @param mixed                                 $response The result of the request.
	 * @param array<string, mixed>                  $handler  The route handler.
	 * @param WP_REST_Request<array<string, mixed>> $request  The request.
	 *
	 * @return mixed
	 */
	public function queue_rest_share( $response, $handler, $request ) {
		$save = self::$rest_saves[ spl_object_id( $request ) ] ?? null;
		$post = empty( $save['post_id'] ) ? null : get_post( $save['post_id'] );
		if ( ! $post instanceof WP_Post || is_wp_error( $response ) ) {
			return $response;
		}

		// WordPress < 5.3 does not save the accounts itself.
		self::apply_rest_selection( $post->ID );

		$this->maybe_publish_now_after_insert( $post->ID, $post, null !== $save['post_before'], $save['post_before'] );

		return $response;
	}

	/**
	 * Drop what a finished REST request held.
	 *
	 * @param mixed                                 $response The result of the request.
	 * @param array<string, mixed>                  $handler  The route handler.
	 * @param WP_REST_Request<array<string, mixed>> $request  The request.
	 *
	 * @return mixed
	 */
	public function release_rest_share( $response, $handler, $request ) {
		$request_id = spl_object_id( $request );

		if ( isset( self::$rest_saves[ $request_id ] ) ) {
			unset( self::$rest_selection[ self::$rest_saves[ $request_id ]['post_id'] ], self::$rest_saves[ $request_id ] );
		}

		return $response;
	}

	/**
	 * Queue the accounts a Classic metabox save of a published post newly asks for.
	 *
	 * The form also submits the accounts that were already queued when it loaded.
	 * Those are not new requests, whatever became of them since.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return void
	 */
	private function queue_metabox_accounts( int $post_id ): void {
		$ticked = (array) ( $_POST['publish_now_accounts'] ?? array() );
		$queued = array_merge(
			(array) ( $_POST['rop_publish_now_loaded'] ?? array() ),
			( new Rop_Queue_Model() )->get_queued_share_accounts( $post_id )
		);

		// A share box ticked without accounts uses the stored selection.
		if ( ! $ticked && ! $queued ) {
			$this->maybe_publish_now( $post_id );
			return;
		}

		$added = array_diff( $ticked, $queued );
		if ( ! $added ) {
			return;
		}

		self::$instant_share_accounts = $added;
		try {
			$this->maybe_publish_now( $post_id, true );
		} finally {
			self::$instant_share_accounts = null;
		}
	}

	/**
	 * Publish now, if enabled.
	 *
	 * This is hooked to the `save_post` action.
	 * The values from the Publish Now metabox are saved to the post meta.
	 *
	 * @param int         $post_id     The post ID.
	 * @param bool        $force       Whether to force the action.
	 * @param string|null $post_status Status already known to the caller, e.g. from a status transition; read from the post when null.
	 *
	 * @return void
	 */
	public function maybe_publish_now( $post_id, $force = false, ?string $post_status = null ) {
		// A persistent object cache can lag behind a status transition.
		$post_status = $post_status ?? get_post_status( $post_id );

		// Check if the status is set to future, for Classic Editor, we will save the publish now meta.
		if ( in_array( $post_status, array( 'future', 'draft' ), true ) ) {
			if ( isset( $_POST['rop_publish_now_nonce'] ) && wp_verify_nonce( $_POST['rop_publish_now_nonce'], 'rop_publish_now_nonce' ) ) {
				$publish = isset( $_POST['publish_now'] ) ? sanitize_text_field( $_POST['publish_now'] ) === 'no' ? 'no' : 'yes' : 'no';
				update_post_meta( $post_id, 'rop_publish_now', $publish );

				// Unticked share box submits no accounts; keep the stored selection instead of emptying it.
				if ( 'no' === $publish ) {
					return;
				}

				$enabled_accounts = array();

				if ( isset( $_POST['publish_now_accounts'] ) && ! empty( $_POST['publish_now_accounts'] ) ) {
					$publish_now_active_accounts_settings = $_POST['publish_now_accounts'];

					foreach ( $publish_now_active_accounts_settings as $account_id ) {
						$custom_message = ! empty( $_POST[ $account_id ] ) ? $_POST[ $account_id ] : '';
						$enabled_accounts[ $account_id ] = $custom_message;
					}
				}

				update_post_meta( $post_id, 'rop_publish_now_accounts', $enabled_accounts );
			}

			return;
		}

		if ( ! in_array( $post_status, array( 'publish' ), true ) ) {
			return;
		}

		// To prevent multiple calls.
		if ( false === $force && false !== get_transient( 'rop_maybe_publish_now_' . $post_id ) ) {
			return;
		}

		set_transient( 'rop_maybe_publish_now_' . $post_id, true, MINUTE_IN_SECONDS );

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( ! wp_doing_cron() && ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		if ( isset( $_POST['publish_now'] ) && ! empty( $_POST['publish_now'] ) ) {
			$publish = sanitize_text_field( $_POST['publish_now'] ) === '1' ? 'yes' : 'no';
		} else {
			$publish = get_post_meta( $post_id, 'rop_publish_now', true );
		}

		if ( empty( $publish ) || 'yes' !== $publish ) {
			return;
		}

		Rop_Queue_Model::with_publish_now_lock(
			$post_id,
			function () use ( $post_id, $publish ): void {
				$this->queue_publish_now( $post_id, $publish );
			}
		);
	}

	/**
	 * Queue the post's selected accounts for instant sharing.
	 *
	 * @param int    $post_id The post ID.
	 * @param string $publish The publish now choice.
	 *
	 * @return void
	 */
	private function queue_publish_now( int $post_id, string $publish ): void {
		if ( isset( $_POST['publish_now_accounts'] ) && ! empty( $_POST['publish_now_accounts'] ) ) {
			$requested        = self::$instant_share_accounts ?? $_POST['publish_now_accounts'];
			$enabled_accounts = self::pending_instant_share_accounts( $post_id );

			foreach ( $requested as $account_id ) {
				$custom_message = ! empty( $_POST[ $account_id ] ) ? $_POST[ $account_id ] : '';
				$enabled_accounts[ $account_id ] = $custom_message;
			}
		} else {
			$enabled_accounts = self::selected_share_accounts( $post_id );
			$requested        = self::$instant_share_accounts;
		}

		$services = new Rop_Services_Model();

		$accounts = $services->get_active_accounts();
		$active   = array_keys( $accounts );

		// has something been added extra?
		$extra = array_diff( array_keys( $enabled_accounts ), $active );

		// reject the extra.
		$enabled = array_diff( array_keys( $enabled_accounts ), $extra );

		if ( empty( $enabled ) ) {
			return;
		}

		// Only the accounts asked for now are queued now; the others keep their own expiry.
		foreach ( array_intersect( $enabled, $requested ?? $enabled ) as $account_id ) {
			$this->update_publish_now_history(
				$post_id,
				array(
					'account'   => $account_id,
					'service'   => $accounts[ $account_id ]['service'],
					'timestamp' => time(),
					'status'    => 'queued',
				)
			);
		}

		// We update the existing publish now meta due to some Block Editor issues where the defaults are returned
		// when we make get_post_meta calls but the values are not saved in the database.
		update_post_meta( $post_id, 'rop_publish_now', $publish );
		update_post_meta( $post_id, 'rop_publish_now_accounts', $enabled_accounts );
		update_post_meta( $post_id, 'rop_publish_now_status', 'queued' );

		$cron = new Rop_Cron_Helper();
		$cron->manage_cron( array( 'action' => 'publish-now' ) );
	}

	/**
	 * The accounts selected for a post; every active account when nothing was selected.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return array<array-key, mixed> Custom share messages, keyed by account ID.
	 */
	private static function selected_share_accounts( int $post_id ): array {
		$accounts = get_post_meta( $post_id, 'rop_publish_now_accounts', true );
		if ( '' === $accounts ) {
			// WordPress < 5.5 ignores the registered default.
			$accounts = array_fill_keys( array_keys( ( new Rop_Services_Model() )->get_active_accounts() ), '' );
		}

		return is_array( $accounts ) ? $accounts : array();
	}

	/**
	 * Queue an instant share of a published post to the given accounts.
	 *
	 * A share still waiting for the cron keeps its accounts; the new ones are
	 * added to it, so a second request cannot drop the first.
	 *
	 * @param positive-int            $post_id  The post ID.
	 * @param array<array-key, mixed> $accounts Custom share messages, keyed by account ID.
	 *
	 * @return true|WP_Error
	 */
	public static function queue_instant_share( int $post_id, array $accounts ) {
		if ( 'publish' !== get_post_status( $post_id ) ) {
			return new WP_Error( 'rop_post_not_published', __( 'Only published posts can be shared.', 'tweet-old-post' ), array( 'status' => 400 ) );
		}

		return Rop_Queue_Model::with_publish_now_lock(
			$post_id,
			static function () use ( $post_id, $accounts ): bool {
				update_post_meta( $post_id, 'rop_publish_now', 'yes' );
				update_post_meta( $post_id, 'rop_publish_now_accounts', array_replace( self::pending_instant_share_accounts( $post_id ), $accounts ) );

				// Inside the lock: the action rewrites the pending accounts too.
				self::$instant_share_accounts = array_keys( $accounts );
				try {
					do_action( 'rop_publish_now_instant_share', $post_id, true );
				} finally {
					self::$instant_share_accounts = null;
				}

				return true;
			},
			static function (): WP_Error {
				return new WP_Error( 'rop_share_busy', __( 'Another share of this post is being queued. Please try again in a moment.', 'tweet-old-post' ), array( 'status' => 409 ) );
			}
		);
	}

	/**
	 * The accounts a post is still waiting to be shared to.
	 *
	 * A selection left from an earlier save is not pending, and neither is an
	 * account whose request is too old to be sent; those are expired here.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return array<array-key, mixed> Custom share messages, keyed by account ID.
	 */
	private static function pending_instant_share_accounts( int $post_id ): array {
		if ( $post_id < 1 || 'queued' !== get_post_meta( $post_id, 'rop_publish_now_status', true ) ) {
			return array();
		}

		$pending = Rop_Queue_Model::get_stored_publish_now_accounts( $post_id );
		if ( array() === $pending ) {
			return array();
		}

		return ( new Rop_Queue_Model() )->drop_expired_publish_now_accounts( $post_id, $pending );
	}

	/**
	 * Update the publish now history for a post.
	 *
	 * @access  public
	 * @param int                                                                                         $post_id The Post ID.
	 * @param array{account: int|string, service: string, timestamp: int, status: string, claim?: string} $new_item The new item to add to the history.
	 *
	 * @return void
	 */
	public function update_publish_now_history( $post_id, $new_item ) {
		Rop_Queue_Model::with_publish_now_lock(
			$post_id,
			static function () use ( $post_id, $new_item ): void {
				self::write_publish_now_history( $post_id, $new_item );
			}
		);
	}

	/**
	 * Add or update an entry of the publish now history, and mark the share done when nothing is queued.
	 *
	 * @param int                                                                                         $post_id  The Post ID.
	 * @param array{account: int|string, service: string, timestamp: int, status: string, claim?: string} $new_item The new item to add to the history.
	 *
	 * @return void
	 */
	private static function write_publish_now_history( $post_id, $new_item ): void {
		$meta_key = 'rop_publish_now_history';

		$history = get_post_meta( $post_id, $meta_key, true );

		if ( ! is_array( $history ) ) {
			$history = array();
		}

		$index = self::find_queued_history_item( $history, $new_item );
		if ( null === $index ) {
			unset( $new_item['claim'] );
			$history[] = $new_item;
		} else {
			$queued            = $history[ $index ];
			$history[ $index ] = array_merge( $queued, $new_item );
			unset( $history[ $index ]['claimed'], $history[ $index ]['claim'] );

			// Shared to again after the cron took it: the new request's entry goes after this result.
			if ( empty( $queued['claimed'] ) && 'queued' !== $new_item['status'] && self::is_pending_instant_share_account( $post_id, $new_item['account'] ) ) {
				$history[] = $queued;
			}
		}

		update_post_meta( $post_id, $meta_key, $history );

		// If there are no more items in the history with status 'queued', we set the status to 'done'.
		$statuses = wp_list_pluck( $history, 'status' );
		if ( ! in_array( 'queued', $statuses, true ) ) {
			update_post_meta( $post_id, 'rop_publish_now_status', 'done' );
		}
	}


	/**
	 * Keep the instant share state the server owns out of REST post requests.
	 *
	 * The block editor saves every registered meta key as it was when the editor
	 * loaded, which would undo a share queued or sent since. The status and the
	 * history are written only by the server. Once the post is published, only the
	 * share requests set the selection: the post status needs no lock, as no share
	 * writer changes it.
	 *
	 * @param mixed                                 $response The result to send, or null to run the callback.
	 * @param array<string, mixed>                  $handler  The route handler.
	 * @param WP_REST_Request<array<string, mixed>> $request  The request.
	 *
	 * @return mixed
	 */
	public function keep_instant_share_state( $response, $handler, $request ) {
		$meta    = $request->get_param( 'meta' );
		$post_id = absint( $request->get_param( 'id' ) );

		if ( ! is_array( $meta ) || ! self::is_posts_handler( $handler ) ) {
			return $response;
		}

		$server_owned = array(
			'rop_publish_now_status'  => true,
			'rop_publish_now_history' => true,
		);
		if ( $post_id && 'publish' === get_post_status( $post_id ) ) {
			$server_owned['rop_publish_now']          = true;
			$server_owned['rop_publish_now_accounts'] = true;
		}

		$meta = array_diff_key( $meta, $server_owned );
		$request->set_param( 'meta', $meta );

		// A new post has no ID yet; keep_created_post_selection() handles it.
		if ( $post_id ) {
			self::keep_rest_selection( $post_id, $meta );
		}

		return $response;
	}

	/**
	 * Whether a REST route handler belongs to a posts controller.
	 *
	 * @param array<string, mixed> $handler The route handler.
	 *
	 * @return bool
	 */
	private static function is_posts_handler( array $handler ): bool {
		$callback = $handler['callback'] ?? null;

		return is_array( $callback ) && $callback[0] instanceof WP_REST_Posts_Controller;
	}

	/**
	 * Watch the REST requests that create posts of a type.
	 *
	 * @param string $post_type The registered post type.
	 *
	 * @return void
	 */
	public function watch_created_posts( $post_type ): void {
		add_action( 'rest_insert_' . $post_type, array( $this, 'keep_created_post_selection' ), 10, 3 );
	}

	/**
	 * Let the REST request that creates a post save its instant share selection.
	 *
	 * Core saves the meta after inserting the post, which may already be published.
	 *
	 * @param WP_Post|WP_Term                       $post     The inserted or updated post; a term when a taxonomy has the post type's name.
	 * @param WP_REST_Request<array<string, mixed>> $request  The request.
	 * @param bool                                  $creating Whether the request creates the post.
	 *
	 * @return void
	 */
	public function keep_created_post_selection( $post, $request, $creating ): void {
		if ( ! $creating || ! $post instanceof WP_Post ) {
			return;
		}

		$request_id = spl_object_id( $request );
		if ( isset( self::$rest_saves[ $request_id ] ) ) {
			self::$rest_saves[ $request_id ]['post_id'] = $post->ID;
		}

		$meta = $request->get_param( 'meta' );
		if ( is_array( $meta ) ) {
			self::keep_rest_selection( $post->ID, $meta );
		}
	}

	/**
	 * Remember the instant share selection a REST request saves for a post.
	 *
	 * @param int                  $post_id The post ID.
	 * @param array<string, mixed> $meta    The meta of the request.
	 *
	 * @return void
	 */
	private static function keep_rest_selection( int $post_id, array $meta ): void {
		$selection = array_intersect_key( $meta, array_flip( array( 'rop_publish_now', 'rop_publish_now_accounts' ) ) );
		if ( $selection ) {
			self::$rest_selection[ $post_id ] = $selection;
		}
	}

	/**
	 * Save the instant share meta of a REST request that core did not save.
	 *
	 * An invalid value keeps the stored one.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return void
	 */
	private static function apply_rest_selection( int $post_id ): void {
		$registered = get_registered_meta_keys( 'post' );

		foreach ( self::$rest_selection[ $post_id ] ?? array() as $meta_key => $value ) {
			$args   = $registered[ $meta_key ];
			$schema = $args['show_in_rest']['schema'] ?? array( 'type' => $args['type'] );
			if ( current_user_can( 'edit_post_meta', $post_id, $meta_key ) && true === rest_validate_value_from_schema( $value, $schema, $meta_key ) ) {
				update_post_meta( $post_id, $meta_key, rest_sanitize_value_from_schema( $value, $schema, $meta_key ) );
			}
		}
	}

	/**
	 * Keep the instant share meta out of the generic meta writers (the Custom
	 * Fields box and its admin-ajax update); REST still writes it through `auth_callback`.
	 *
	 * @param bool   $protected Whether the key is protected.
	 * @param string $meta_key  The meta key.
	 *
	 * @return bool
	 */
	public function protect_instant_share_meta( $protected, $meta_key ) {
		return $protected || 0 === strpos( $meta_key, 'rop_publish_now' );
	}

	/**
	 * Find the queued history entry of the same account.
	 *
	 * A new request updates the entry the cron has not taken yet; a result fills
	 * the entry its drain took, or without a claim the entry the cron took first.
	 *
	 * @param array<array-key, mixed>                                                                     $history  The sharing history.
	 * @param array{account: int|string, service: string, timestamp: int, status: string, claim?: string} $new_item The new item.
	 *
	 * @return array-key|null The entry's index, or null when the account has none.
	 */
	private static function find_queued_history_item( array $history, array $new_item ) {
		if ( ! empty( $new_item['claim'] ) ) {
			return self::find_claimed_history_item( $history, $new_item['claim'], $new_item['account'] );
		}

		$found = array();
		foreach ( $history as $index => $item ) {
			if (
				isset( $item['account'], $item['service'], $item['status'] ) &&
				$item['account'] === $new_item['account'] &&
				$item['service'] === $new_item['service'] &&
				$item['status'] === 'queued'
			) {
				$found[ empty( $item['claimed'] ) ? 'waiting' : 'claimed' ][] = $index;
			}
		}

		if ( 'queued' === $new_item['status'] ) {
			return $found['waiting'][0] ?? null;
		}

		return $found['claimed'][0] ?? $found['waiting'][0] ?? null;
	}

	/**
	 * Find the history entry a drain took for an account.
	 *
	 * @param array<array-key, mixed> $history    The sharing history.
	 * @param string                  $claim      The drain's claim.
	 * @param int|string              $account_id The account ID.
	 *
	 * @return array-key|null The entry's index, or null when the account has none with this claim.
	 */
	private static function find_claimed_history_item( array $history, string $claim, $account_id ) {
		foreach ( $history as $index => $item ) {
			if ( is_array( $item ) && ( $item['claimed'] ?? null ) === $claim && ( $item['account'] ?? null ) === $account_id ) {
				return $index;
			}
		}

		return null;
	}

	/**
	 * Whether a post is waiting to be shared to an account.
	 *
	 * @param int        $post_id    The post ID.
	 * @param int|string $account_id The account ID.
	 *
	 * @return bool
	 */
	private static function is_pending_instant_share_account( $post_id, $account_id ): bool {
		return array_key_exists( $account_id, Rop_Queue_Model::get_stored_publish_now_accounts( $post_id ) );
	}

	/**
	 * Record and log a failed instant share for every post of a queue event.
	 *
	 * @param array<int, int>                   $post_ids     The event's post IDs.
	 * @param string                            $account_id   The account ID.
	 * @param string                            $claim        The drain's claim on the history entries.
	 * @param array{service: string}|false|null $account_data The account, or false when it was removed.
	 * @param Exception                         $exception    The failure.
	 * @param Rop_Logger                        $logger       The logger.
	 *
	 * @return void
	 */
	private function record_publish_now_error( array $post_ids, string $account_id, string $claim, $account_data, Exception $exception, Rop_Logger $logger ): void {
		// A removed account has no data left; its ID starts with the service name.
		$service = (string) ( is_array( $account_data ) ? $account_data['service'] : strtok( $account_id, '_' ) );

		$logger->alert_error( sprintf( Rop_I18n::get_labels( 'accounts.service_error' ), $service ) . ' Error: ' . print_r( $exception->getMessage(), true ) );

		foreach ( $post_ids as $post_id ) {
			$this->update_publish_now_history(
				$post_id,
				array(
					'account'   => $account_id,
					'service'   => $service,
					'timestamp' => time(),
					'status'    => 'error',
					'claim'     => $claim,
				)
			);
		}
	}

	/**
	 * The publish now Cron Job for the plugin.
	 *
	 * @since   8.1.0
	 * @access  public
	 *
	 * @return void
	 */
	public function rop_cron_job_publish_now() {
		$queue           = new Rop_Queue_Model();
		$services_model  = new Rop_Services_Model();
		$logger          = new Rop_Logger();
		$service_factory = new Rop_Services_Factory();
		$pro_format_helper = false;

		if ( class_exists( 'Rop_Pro_Post_Format_Helper' ) && 0 < apply_filters( 'rop_pro_plan', -1 ) ) {
			$pro_format_helper = new Rop_Pro_Post_Format_Helper;
			if ( method_exists( $pro_format_helper, 'set_content_helper' ) ) {
				$pro_format_helper->set_content_helper( new Rop_Content_Helper() );
			}
		}

		$queue_stack = $queue->build_queue_publish_now();

		if ( empty( $queue_stack ) ) {
			$logger->info( 'Publish now queue stack is empty.' );
		} else {
			$logger->info( 'Fetching publish now queue: ' . print_r( $queue_stack, true ) );
		}
		foreach ( $queue_stack as $account_id => $events ) {
			foreach ( $events as $index => $event ) {
				$post    = $event['post'];
				$message = ! empty( $event['custom_instant_share_message'] ) ? $event['custom_instant_share_message'] : '';
				$message = apply_filters( 'rop_instant_share_message', stripslashes( $message ), $event );
				$account_data = $services_model->find_account( $account_id );
				try {
					$service = $service_factory->build( $account_data['service'] );
					$service->set_credentials( $account_data['credentials'] );
					foreach ( $post as $post_id ) {
						$post_data = $queue->prepare_post_object( $post_id, $account_id );
						$custom_instant_share_message = $message;
						if ( ! empty( $custom_instant_share_message ) ) {
							if ( $pro_format_helper !== false ) {
								if ( method_exists( $pro_format_helper, 'set_post_format' ) ) {
									$pro_format_helper->set_post_format( array() ); // Reset to not get data from previous post.
									if ( ! empty( $account_id ) ) {
										$format_helper = new Rop_Post_Format_Helper();
										$format_helper->set_post_format( $account_id );
										$pro_format_helper->set_post_format( $format_helper->get_post_format() );
									}
								}

								$post_data['content'] = $pro_format_helper->rop_replace_magic_tags( $custom_instant_share_message, $post_id );
							} else {
								$post_data['content'] = $custom_instant_share_message;
							}
						}
						$logger->info( 'Posting', array( 'extra' => $post_data ) );

						$response = $service->share( $post_data, $account_data );

						if ( $response ) {
							$this->update_publish_now_history(
								$post_id,
								array(
									'account'   => $account_id,
									'service'   => $account_data['service'],
									'timestamp' => time(),
									'status'    => 'success',
									'claim'     => $event['claim'],
								)
							);
						} else {
							$this->update_publish_now_history(
								$post_id,
								array(
									'account'   => $account_id,
									'service'   => $account_data['service'],
									'timestamp' => time(),
									'status'    => 'error',
									'claim'     => $event['claim'],
								)
							);
						}
					}
				} catch ( Exception $exception ) {
					$this->record_publish_now_error( $post, $account_id, $event['claim'], $account_data, $exception, $logger );
				}
			}
		}
	}

	/**
	 * Share a post of the sharing queue.
	 *
	 * @param int                      $post                 The post ID.
	 * @param string                   $account              The account ID.
	 * @param array|false              $account_data         The account, as returned by Rop_Services_Model::find_account().
	 * @phpstan-param RopShareArgs|false $account_data
	 * @param Rop_Services_Abstract    $service              The network of the account.
	 * @param Rop_Queue_Model          $queue                The queue.
	 * @param Rop_Posts_Selector_Model $posts_selector_model Knows the posts that were already shared.
	 *
	 * @return array{0: mixed, 1: array<string, mixed>} What the network answered, true when shared; and the post data.
	 */
	private function share_from_queue( $post, $account, $account_data, $service, $queue, $posts_selector_model ) {
		$logger                = new Rop_Logger();
		$revive_network_active = false;

		if ( class_exists( 'Revive_Network_Rop_Post_Helper' ) ) {
			$revive_network_active = true;
		}

		do_action( 'rop_before_prepare_post', $post );
		$post_data = $queue->prepare_post_object( $post, $account );

		if ( $revive_network_active ) {

			if ( Revive_Network_Rop_Post_Helper::revive_network_is_revive_network_share( $post_data['post_id'] ) ) {

				$revive_network_settings = Revive_Network_Rop_Post_Helper::revive_network_get_plugin_settings();
				$delete_post_after_share = $revive_network_settings['delete_rss_item_after_share'];

				// Adjust post data to suit Revive Network
				$post_data = Revive_Network_Rop_Post_Helper::revive_network_prepare_revive_network_share( $post_data );
			}
		}

		$response = false;
		$logger->info( 'Posting', array( 'extra' => $post_data ) );

		/*
		 * Extra check to make sure the post isn't already in the buffer for the given account.
		 * If it is then don't share it again until the buffer is cleared.
		 */
		$duplicate = $posts_selector_model->buffer_has_post_id( $account, $post );

		if ( $duplicate === false ) {
			do_action( 'rop_before_share', $post_data );
			$response = $service->share( $post_data, $account_data );
		} else {
			$logger->info( Rop_I18n::get_labels( 'sharing.post_already_shared' ), array( 'extra' => $post_data ) );
		}

		if ( $revive_network_active ) {

			if ( Revive_Network_Rop_Post_Helper::revive_network_is_revive_network_share( $post_data['post_id'] ) ) {
				// Delete Feed post after it has been shared if the option is checked in RN settings.
				if ( $response === true && ! empty( $delete_post_after_share ) ) {

					Revive_Network_Rop_Post_Helper::revive_network_delete_revive_network_feed_post( $post, $account, $queue );

				}
			}
		}

		return array( $response, $post_data );
	}

	/**
	 * Share a post of the sharing queue to its account now, and take it out of the queue.
	 *
	 * @param int    $post_id    The post ID.
	 * @param string $account_id The account ID.
	 *
	 * @return true|WP_Error The reason as a message when the post was not shared; it then keeps its place in the queue.
	 */
	public function share_now( int $post_id, string $account_id ) {
		$services = new Rop_Services_Model();
		$queue    = new Rop_Queue_Model();
		$selector = new Rop_Posts_Selector_Model();
		$account  = $services->find_account( $account_id );

		if ( ! $account || ! $selector->is_post_eligible( $post_id, $account_id ) || ! $queue->reserve_post( $post_id, $account_id ) ) {
			return new WP_Error( 'rop_not_shareable', Rop_I18n::get_labels( 'queue.not_shareable' ) );
		}

		$shared    = false;
		$post_data = array( 'post_id' => $post_id );
		try {
			$service = Rop_Services_Factory::build( $account['service'] );
			$service->set_credentials( $account['credentials'] );

			list( $shared, $post_data ) = $this->share_from_queue( $post_id, $account_id, $account, $service, $queue, $selector );
		} catch ( Throwable $exception ) {
			( new Rop_Logger() )->alert_error( sprintf( Rop_I18n::get_labels( 'accounts.service_error' ), $account['service'] ) . ' Error: ' . $exception->getMessage() );
		}

		if ( $shared ) {
			$queue->finish_post( $post_id, $account_id, $post_data['post_id'] );
			update_option( 'rop_last_post_shared', $account_id . '_post_id_' . $post_id );
			do_action( 'rop_after_share', $post_data );

			return true;
		}

		$queue->release_post( $post_id, $account_id );
		$connection = $services->test_account( $account_id );
		$refused    = is_wp_error( $connection ) && 'rop_connection_refused' === $connection->get_error_code();

		return new WP_Error( 'rop_not_shared', Rop_I18n::get_labels( $refused ? 'accounts.reconnect_needed' : 'queue.see_logs' ) );
	}

	/**
	 * Used for Cron Job sharing that will run once.
	 *
	 * @since 8.5.0
	 *
	 * @return void
	 */
	public function rop_cron_job_once() {
		$this->rop_cron_job();
	}

	/**
	 * The Cron Job for the plugin.
	 *
	 * @since   8.0.0
	 * @access  public
	 *
	 * @return void
	 */
	public function rop_cron_job() {
		$queue           = new Rop_Queue_Model();
		$queue_stack     = $queue->build_queue();
		$services_model  = new Rop_Services_Model();
		$logger          = new Rop_Logger();
		$service_factory = new Rop_Services_Factory();
		$posts_selector_model = new Rop_Posts_Selector_Model();

		$cron = new Rop_Cron_Helper();
		$cron->create_cron( false );

		foreach ( $queue_stack as $account => $events ) {

			foreach ( $events as $index => $event ) {
				/**
				 * Trigger share if we have an event in the past, and the timestamp of that event is in the last 15mins.
				 */
				if ( $event['time'] <= Rop_Scheduler_Model::get_current_time() ) {
					$posts = $queue->take_event( $event['time'], $account, $event['posts'] );

					if ( ( Rop_Scheduler_Model::get_current_time() - $event['time'] ) < ( 15 * MINUTE_IN_SECONDS ) ) {
						$account_data = $services_model->find_account( $account );
						try {
							$service = $service_factory->build( $account_data['service'] );
							$service->set_credentials( $account_data['credentials'] );

							foreach ( $posts as $post ) {
								$post_shared = $account . '_post_id_' . $post;
								if ( get_option( 'rop_last_post_shared' ) === $post_shared && ROP_DEBUG !== true ) {
									$logger->info( ucfirst( $account_data['service'] ) . ': ' . Rop_I18n::get_labels( 'sharing.post_already_shared' ) );
									// help prevent duplicate posts on some systems
									continue;
								}

								if ( ! $posts_selector_model->is_post_eligible( $post, $account ) ) {
									$logger->info( ucfirst( $account_data['service'] ) . ': ' . Rop_I18n::get_labels( 'sharing.post_not_eligible' ), array( 'extra' => array( 'post_id' => $post ) ) );
									continue;
								}

								list( $response, $post_data ) = $this->share_from_queue( $post, $account, $account_data, $service, $queue, $posts_selector_model );

								$posts_selector_model->update_buffer( $account, $post_data['post_id'], true );

								if ( $response === true ) {
									update_option( 'rop_last_post_shared', $post_shared );
									do_action( 'rop_after_share', $post_data );
								}
							}
						} catch ( Exception $exception ) {
							$error_message = sprintf( Rop_I18n::get_labels( 'accounts.service_error' ), $account_data['service'] );
							$logger->alert_error( $error_message . ' Error: ' . $exception->getMessage() );
						}
					}
				}
			}
		}
		$cron->create_cron( false );
	}

	/**
	 * Linkedin API upgrade notice.
	 *
	 * @since   8.2.3
	 * @access  public
	 *
	 * @return void
	 */
	public function rop_linkedin_api_v2_notice() {

		if ( ! current_user_can( 'install_plugins' ) ) {
			return;
		}

		// This option was introduced the same time we updated Linkedin API to v2.
		// Gets created on plugin activation hook, old installs would not have this option.
		// So we return in case this is a brand new install.
		if ( ! empty( get_option( 'rop_first_install_version' ) ) ) {
			return;
		}

		$user_id = get_current_user_id();

		if ( get_user_meta( $user_id, 'rop-linkedin-api-notice-dismissed' ) ) {
			return;
		}

		$show_notice = false;

		$services_model = new Rop_Services_Model();

		$services = $services_model->get_authenticated_services();

		foreach ( $services as $key => $value ) {

			if ( $value['service'] == 'linkedin' ) {
				$show_notice = true;
				break;
			}
		}

		if ( $show_notice === false ) {
			return;
		}

		?>
		<div class="notice notice-error">
			<?php echo sprintf( __( '%1$s%2$sRevive Social:%3$s The Linkedin API Has been updated. You need to reconnect your LinkedIn account to continue posting to LinkedIn. Please see %4$sthis article for instructions.%5$s%6$s%7$s', 'tweet-old-post' ), '<p>', '<b>', '</b>', '<a href="' . esc_url( Rop_I18n::docs_url( 'general-guides/how-to-move-to-linkedin-api-v2', 'linkedin-api', 'admin-notice' ) ) . '" target="_blank">', '</a>', '<a style="float: right;" href="?rop-linkedin-api-notice-dismissed">Dismiss</a>', '</p>' ); ?>

		</div>
		<?php

	}

	/**
	 * Dismiss Linkedin API upgrade notice.
	 *
	 * @since   8.2.3
	 * @access  public
	 *
	 * @return void
	 */
	public function rop_dismiss_linkedin_api_v2_notice() {
		$user_id = get_current_user_id();
		if ( isset( $_GET['rop-linkedin-api-notice-dismissed'] ) ) {
			add_user_meta( $user_id, 'rop-linkedin-api-notice-dismissed', 'true', true );
		}

	}

	/**
	 * If the option "rop_is_sharing_cron_active" value is off/false/no then the WP Cron Jobs will be cleared.
	 *
	 * @since 8.5.0
	 *
	 * @return void
	 */
	public function check_cron_status() {
		$key             = 'rop_is_sharing_cron_active';
		$should_cron_run = get_option( $key, 'yes' );
		$should_cron_run = filter_var( $should_cron_run, FILTER_VALIDATE_BOOLEAN );
		if ( false === $should_cron_run ) {
			$cron = new Rop_Cron_Helper();
			$cron->clear_scheduled_hook( Rop_Cron_Helper::CRON_NAMESPACE );
			$cron->clear_scheduled_hook( Rop_Cron_Helper::CRON_NAMESPACE_ONCE );
		}
	}

	/**
	 * WordPress Cron disabled notice.
	 *
	 * @since   8.2.5
	 * @access  public
	 *
	 * @return void
	 */
	public function rop_wp_cron_notice() {
		// TODO - we need to rework this as the constant is not saying that cron is not working only that the default scheduling is, the user can still use server cron instead.
		return;
		if ( ! defined( 'DISABLE_WP_CRON' ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$user_id = get_current_user_id();

		if ( get_user_meta( $user_id, 'rop-wp-cron-notice-dismissed' ) ) {
			return;
		}

		if ( DISABLE_WP_CRON && ROP_DEBUG ) {

			?>
			<div class="notice notice-error">
				<?php echo sprintf( __( '%1$s%2$sRevive Social:%3$s The WordPress Cron seems is disabled on your website. This can cause sharing issues with Revive Social. If sharing is not working, then see %4$shere for solutions.%5$s%6$s%7$s', 'tweet-old-post' ), '<p>', '<b>', '</b>', '<a href="' . esc_url( Rop_I18n::docs_url( 'general-guides/fix-revive-old-post-not-posting', 'wp-cron-disabled', 'admin-notice' ) ) . '" target="_blank">', '</a>', '<a style="float: right;" href="?rop-wp-cron-notice-dismissed">Dismiss</a>', '</p>' ); ?>

			</div>
			<?php

		}

	}

	/**
	 * Dismiss WordPress Cron disabled notice.
	 *
	 * @since   8.2.5
	 * @access  public
	 *
	 * @return void
	 */
	public function rop_dismiss_cron_disabled_notice() {

		$user_id = get_current_user_id();
		if ( isset( $_GET['rop-wp-cron-notice-dismissed'] ) ) {
			add_user_meta( $user_id, 'rop-wp-cron-notice-dismissed', 'true', true );
		}

	}

	/**
	 * Migrate the taxonomies from General Settings to Post Format for Pro users.
	 *
	 * @since 8.5.4
	 *
	 * @return void
	 */
	public function migrate_taxonomies_to_post_format() {

		// Fetch the plugin global settings.
		$global_settings = new Rop_Global_Settings();

		// If there is no pro license, cut process early.
		if ( $global_settings->license_type() < 1 ) {
			return;
		}

		// If any type of Pro is installed and active.
		if ( $global_settings->license_type() > 0 && $global_settings->license_type() !== 7 ) {
			// Get the current plugin options.
			$option = get_option( 'rop_data' );

			// Get the custom options.
			// If this option exists, then the migration took place, and it will not happen again.
			// Should return false the first time as it does not exist.
			$update_took_place = get_option( 'rop_data_migrated_tax' );

			// If the update already took place and the general settings array value does not exist, cut process early.
			if ( ! empty( $update_took_place ) && ! isset( $option['general_settings'] ) ) {
				return;
			}

			$general_settings = array();
			// Making sure the option we need, exists.
			if ( empty( $update_took_place ) && isset( $option['general_settings'] ) ) {
				$general_settings = $option['general_settings'];

				$selected_taxonomies = array();
				$exclude_taxonomies  = '';
				if ( isset( $general_settings['selected_taxonomies'] ) ) {
					// Get the selected Taxonomies from General Settings tab.
					$selected_taxonomies = $general_settings['selected_taxonomies'];
				}

				// Making sure to check "Excluded" if the main General Tab ahs it checked.
				if ( isset( $general_settings['exclude_taxonomies'] ) && ! empty( $general_settings['exclude_taxonomies'] ) ) {
					$exclude_taxonomies = $general_settings['exclude_taxonomies'];
				}

				// If there are any taxonomies selected in the general tab.
				if ( ! empty( $selected_taxonomies ) ) {

					if ( isset( $option['post_format'] ) && ! empty( $option['post_format'] ) ) {

						foreach ( $option['post_format'] as &$social_media_account_data ) {
							// If the options exists in Post Format but it's empty or,
							// If the option does not exist at all.
							if (
								! isset( $social_media_account_data['taxonomy_filter'] ) ||
								(
									isset( $social_media_account_data['taxonomy_filter'] ) &&
									empty( $social_media_account_data['taxonomy_filter'] )
								)
							) {
								// Add the taxonomies to all social media accounts.
								$social_media_account_data['taxonomy_filter'] = $selected_taxonomies;

								// If excluded is checked, we also add it to post format.
								$social_media_account_data['exclude_taxonomies'] = $exclude_taxonomies;

							}

							// inform that the update took place.
							$update_took_place = true;
						}
					}
				}

				if ( true === $update_took_place ) {
					// Create the option so that the migrate code will not run again.
					add_option( 'rop_data_migrated_tax', 'yes', '', false );
					// Update the plugin data containing the changes.
					update_option( 'rop_data', $option );
				}
			}
		}
	}

	/**
	 * Checks to see if the cron schedule is firing.
	 *
	 * @since   8.4.3
	 * @access  public
	 *
	 * @return void
	 */
	public function rop_cron_event_status_notice() {

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$user_id = get_current_user_id();

		if ( get_user_meta( $user_id, 'rop-cron-event-status-notice-dismissed' ) ) {
			return;
		}

		$rop_next_task_hit = wp_next_scheduled( 'rop_cron_job' );
		$rop_current_time  = time();

		// if sharing not started cron event will not be present
		if ( ! $rop_next_task_hit ) {
			return;
		}

		$rop_cron_elapsed_time = ( $rop_current_time - $rop_next_task_hit ) / 60;
		$rop_cron_elapsed_time = absint( $rop_cron_elapsed_time );

		// default: 60 minutes
		$rop_cron_event_excess_elapsed_time = apply_filters( 'rop_cron_event_excess_elapsed_time', 60 );

		if ( $rop_cron_elapsed_time >= $rop_cron_event_excess_elapsed_time ) {

			?>
			<div class="notice notice-error">
				<?php echo sprintf( __( '%1$s%2$sRevive Social:%3$s There might be an issue preventing Revive Social from sharing to your connected accounts. If sharing is not working, then see %4$shere for solutions.%5$s%6$s%7$s', 'tweet-old-post' ), '<p>', '<b>', '</b>', '<a href="' . esc_url( Rop_I18n::docs_url( 'general-guides/fix-revive-old-post-not-posting', 'cron-event-status', 'admin-notice' ) ) . '" target="_blank">', '</a>', '<a style="float: right;" href="?rop-cron-event-status-notice-dismissed">Dismiss</a>', '</p>' ); ?>

			</div>
			<?php

		}

	}

	/**
	 * Dismiss rop_cron_job not firing notice.
	 *
	 * @since   8.4.3
	 * @access  public
	 *
	 * @return void
	 */
	public function rop_dismiss_rop_event_not_firing_notice() {

		$user_id = get_current_user_id();
		if ( isset( $_GET['rop-cron-event-status-notice-dismissed'] ) ) {
			add_user_meta( $user_id, 'rop-cron-event-status-notice-dismissed', 'true', true );
		}

	}

	/**
	 * Clears the array of account IDs.
	 *
	 * Delete the db option holding the account IDs used to determine when to send an email
	 * To website admin, letting them know that all posts have been shared; when the share more than once option is unchecked.
	 *
	 * @since   8.3.3
	 * @access  public
	 *
	 * @return void
	 */
	public function rop_clear_one_time_share_accounts() {

		$settings = new Rop_Settings_Model();

		if ( ! $settings->get_more_than_once() ) {
			delete_option( 'rop_one_time_share_accounts' );
		}

	}

	/**
	 * Hides the own app option from the account modal
	 *
	 * This method hides the own app option for installs after v8.6.0 as a way to ease the transition
	 * to only the quick sign on method.
	 *
	 * @since   8.6.0
	 * @access  public
	 *
	 * @return bool
	 */
	private function rop_hide_add_own_app_option() {

		$installed_at_version = get_option( 'rop_first_install_version' );
		if ( empty( $installed_at_version ) ) {
			return false;
		}
		if ( version_compare( $installed_at_version, '8.6.0', '>=' ) ) {
			return true;
		}

		return false;

	}

	/**
	 * Check if WPML is active on the website.
	 *
	 * @since   8.5.8
	 * @access  public
	 * @return bool Whether or not the WPML plugin is active.
	 */
	public function rop_get_wpml_active_status() {

		if ( function_exists( 'icl_object_id' ) || class_exists( 'TRP_Translate_Press' ) ) {
			return true;
		} else {
			return false;
		}

	}

	/**
	 * Check YoastSEO is active on the website.
	 *
	 * @since   9.0.2
	 * @access  public
	 * @return bool Whether or not the YoastSEO plugin is active.
	 */
	public function rop_get_yoast_seo_active_status() {

		if ( function_exists( 'YoastSEO' ) ) {
			return true;
		} else {
			return false;
		}

	}

	/**
	 * Get WPML active languages.
	 *
	 * @since   8.5.8
	 * @access  public
	 * @return list<array{code: string, label: mixed}>|null Returns an array of active lanuages set in the WPML settings. NOTE: Though 'skip_missing' flag is set, WPML still returns all language codes, regardless if there are no posts using that translation on the website.
	 */
	public function rop_get_wpml_languages() {

		if ( $this->rop_get_wpml_active_status() === false ) {
			return null;
		}

		$languages       = $this->get_languages();
		$languages_array = array();

		foreach ( $languages as $key => $value ) {
			$languages_array[] = array( 'code' => $key, 'label' => $value['native_name'] );
		}
		return $languages_array;
	}


	/**
	 * Filter an array accounts by the WPML language set for the account.
	 *
	 * @since   8.5.8
	 * @access  public
	 * @param int                       $post_id The post ID.
	 * @param array<int|string, string> $share_to_accounts The accounts to share to.
	 * @return array<int|string, string>|string Returns an array of the accounts that WPML should share to based on the language user has chosen in Post Format Settings
	 */
	public function rop_wpml_filter_accounts( $post_id, $share_to_accounts ) {

		if ( ! is_array( $share_to_accounts ) ) {
			return '';
		}

		$post_format_model = new Rop_Post_Format_Model();
		$filtered_share_to_accounts = array();

		$post_lang_code = '';
		if ( function_exists( 'icl_object_id' ) ) {
			$post_lang_code = apply_filters( 'wpml_post_language_details', '', $post_id )['language_code'];
		}

		foreach ( $share_to_accounts as $account_id ) {

			$rop_account_post_format = $post_format_model->get_post_format( $account_id );

			if ( empty( $rop_account_post_format['wpml_language'] ) ) {
				continue;
			};

			$rop_account_lang_code = $rop_account_post_format['wpml_language'];
			if ( class_exists( 'TRP_Translate_Press' ) ) {
				$filtered_share_to_accounts[] = $account_id;
			} elseif ( $post_lang_code === $rop_account_lang_code ) {
				$filtered_share_to_accounts[] = $account_id;
			}
		}

		return empty( $filtered_share_to_accounts ) ? $share_to_accounts : $filtered_share_to_accounts;

	}

	/**
	 * Hides the pinterest account button
	 *
	 * Pinterest changed API and has no ETA on when they'll start reviewing developer apps.
	 * Disable this for now
	 *
	 * @since   8.6.0
	 * @access  public
	 *
	 * @return false
	 */
	public function rop_hide_pinterest_network_btn() {

		$installed_at_version = get_option( 'rop_first_install_version' );
		if ( empty( $installed_at_version ) ) {
			return false;
		}
		if ( version_compare( $installed_at_version, '8.6.0', '>=' ) ) {
			echo '<style>
			
			#rop_core .btn.btn-pinterest{
				display: none;
			}
			
			</style>';
		}

		return false;

	}

	/**
	 * Hides the pinterest account button
	 *
	 * Pinterest changed API and has no ETA on when they'll start reviewing developer apps.
	 * Disable this for now
	 *
	 * @since   9.0.1
	 * @access  public
	 *
	 * @return bool
	 */
	public function rop_is_edit_post_screen() {

		// Can't use get_current_screen here because it wouldn't be populated with all the data needed
		if ( ! empty( $_GET['action'] ) && $_GET['action'] === 'edit' ) {
			return apply_filters( 'rop_is_edit_post_screen', true, get_the_ID() );
		}

		return false;

	}



	/**
	 * Check the post sharing limit before sharing the post.
	 *
	 * @param string $sharing_type Post sharing type.
	 * @return bool
	 */
	public static function rop_check_reached_sharing_limit( $sharing_type = 'tw' ) {
		$license_key = '';
		$plan_id     = 0;
		if ( 'valid' === apply_filters( 'product_rop_license_status', 'invalid' ) ) {
			$license_key = apply_filters( 'product_rop_license_key', '' );
			$plan_id     = apply_filters( 'product_rop_license_plan', 0 );
		}
		// Send API request.
		$response = wp_remote_post(
			ROP_POST_SHARING_CONTROL_API,
			apply_filters(
				'rop_post_sharing_limit_api_args',
				array(
					'timeout' => 100,
					'body'    => array_merge(
						array(
							'sharing_type' => $sharing_type,
							'license'      => $license_key,
							'plan_id'      => $plan_id,
							'site_url'     => get_site_url(),
						)
					),
				)
			)
		);

		if ( ! is_wp_error( $response ) ) {
			$body          = json_decode( wp_remote_retrieve_body( $response ) );
			$response_code = wp_remote_retrieve_response_code( $response );
			if ( 200 === $response_code ) {
				return $body;
			}
		}
		return false;
	}

	/**
	 * Get the data used for the survey.
	 *
	 * @return array{environmentId: non-empty-string, attributes: array{license_status: mixed, free_version: string, install_days_number: int, plan?: string, license_key?: mixed, pro_version?: mixed}} The survey metadata.
	 */
	public function get_survey_metadata() {
		$license_status = apply_filters( 'product_rop_license_status', 'invalid' );
		$license_plan   = apply_filters( 'product_rop_license_plan', false );
		$license_key    = apply_filters( 'product_rop_license_key', false );

		$install_days_number = intval( ( time() - get_option( 'rop_first_install_date', time() ) ) / DAY_IN_SECONDS );

		$data = array(
			'environmentId' => 'clwgcs7ia03df11mgz7gh15od',
			'attributes'    => array(
				'license_status'      => $license_status,
				'free_version'        => $this->version,
				'install_days_number' => $install_days_number,
			),
		);

		if ( ! empty( $license_plan ) ) {
			$data['attributes']['plan'] = strval( $license_plan );
		}

		if ( ! empty( $license_key ) ) {
			$data['attributes']['license_key'] = apply_filters( 'themeisle_sdk_secret_masking', $license_key );
		}

		if ( defined( 'ROP_PRO_VERSION' ) ) {
			$data['attributes']['pro_version'] = ROP_PRO_VERSION;
		}

		return $data;
	}

	/**
	 * Add upgrade to pro plugin action link.
	 *
	 * @param array<int|string, string> $actions Plugin actions.
	 * @param string                    $plugin_file Path to the plugin file relative to the plugins directory.
	 *
	 * @return array<int|string, string>
	 */
	public function rop_upgrade_to_pro_plugin_action( $actions, $plugin_file ) {

		$is_black_friday = apply_filters( 'themeisle_sdk_is_black_friday_sale', false );
		if ( $is_black_friday ) {
			return $actions;
		}

		$global_settings     = new \Rop_Global_Settings();
		$actions['settings'] = '<a href="' . admin_url( 'admin.php?page=TweetOldPost' ) . '">' . __( 'Settings', 'tweet-old-post' ) . '</a>';
		if ( $global_settings->license_type() < 1 ) {
			return array_merge(
				array(
					'upgrade_link' => '<a href="' . add_query_arg(
						array(
							'utm_source'   => 'wpadmin',
							'utm_medium'   => 'plugins',
							'utm_campaign' => 'rowaction',
						),
						Rop_I18n::UPSELL_LINK
					) . '" title="' . __( 'More Features', 'tweet-old-post' ) . '"  target="_blank" rel="noopener noreferrer" style="color: #009E29; font-weight: 700;" onmouseover="this.style.color=\'#008a20\';" onmouseout="this.style.color=\'#009528\';" >' . __( 'Get Revive Social Pro', 'tweet-old-post' ) . '</a>',
				),
				$actions
			);
		}

		return $actions;
	}

	/**
	 * Get available languages.
	 *
	 * @return array<string, array<string, mixed>>|null
	 */
	public function get_languages() {
		// Get TranslatePress publish plugin languages.
		if ( class_exists( 'TRP_Translate_Press' ) ) {
			$trp_settings = TRP_Translate_Press::get_trp_instance()->get_component( 'settings' )->get_settings();
			if ( $trp_settings ) {
				$trp_languages     = TRP_Translate_Press::get_trp_instance()->get_component( 'languages' );
				$publish_languages = ! empty( $trp_settings['publish-languages'] ) ? $trp_settings['publish-languages'] : array();
				$publish_languages = $trp_languages->get_language_names( $publish_languages, 'native_name' );
				$languages         = array();
				foreach ( $publish_languages as $key => $publish_language ) {
					$languages[ $key ] = array(
						'native_name' => $publish_language,
					);
				}
				return $languages;
			}
		}
		return apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 1 ) );
	}

	/**
	 * Add the Black Friday configuration.
	 *
	 * @param array<string, mixed> $configs Notice configurations by product slug, with the SDK's under `default`.
	 *
	 * @return array<string, mixed> The configurations, with Revive's added when `default` is an array.
	 */
	public static function add_black_friday_data( $configs ) {
		// Another callback on this filter can drop the SDK's default notice. Revive's
		// config extends it, so without it leave the configurations to the SDK.
		if ( ! isset( $configs['default'] ) || ! is_array( $configs['default'] ) ) {
			return $configs;
		}

		$config = $configs['default'];

		$message = __( 'Custom schedules, multiple accounts, analytics. Automate your social sharing properly. Exclusively for existing Revive Social users.', 'tweet-old-post' );
		$cta_label = __( 'Get Revive Social Pro', 'tweet-old-post' );

		$plan    = apply_filters( 'product_rop_license_plan', 0 );
		$license = apply_filters( 'product_rop_license_key', false );
		$status  = apply_filters( 'product_rop_license_status', false );
		$is_pro  = 'valid' === $status;
		$is_expired = in_array( $status, array( 'expired', 'active_expired', 'active-expired' ), true );

		$pro_product_slug = defined( 'ROP_PRO_BASEFILE' ) ? basename( dirname( ROP_PRO_BASEFILE ) ) : '';

		if ( $is_pro || $is_expired ) {
			$config['plugin_meta_targets'] = array( $pro_product_slug );
		}

		if ( $is_pro ) {
			// translators: %s is the discount percentage.
			$config['plugin_meta_message'] = sprintf( __( 'Black Friday Sale - up to %s off', 'tweet-old-post' ), '30%' );
			// translators: %1$s - discount, %2$s - discount.
			$message = sprintf( __( 'Upgrade your Revive Social Pro plan: %1$s off this week. Already on the plan you need? Renew early and save up to %2$s.', 'tweet-old-post' ), '30%', '20%' );
			$cta_label = __( 'See your options', 'tweet-old-post' );
		} elseif ( $is_expired ) {
			// translators: %s is the discount percentage.
			$config['plugin_meta_message'] = sprintf( __( 'Black Friday Sale - %s off', 'tweet-old-post' ), '50%' );
			// translators: %s - discount.
			$config['upgrade_menu_text'] = sprintf( __( 'BF Sale - %s off', 'tweet-old-post' ), '50%' );
			$message = __( 'Your Revive Social Pro features are still here, just locked. Renew at a reduced rate this week.', 'tweet-old-post' );
			$cta_label = __( 'Reactivate now', 'tweet-old-post' );
		} else {
			// translators: %s is the discount percentage.
			$config['plugin_meta_message'] = sprintf( __( 'Black Friday Sale - %s off', 'tweet-old-post' ), '60%' );
			// translators: %s - discount.
			$config['title'] = sprintf( __( 'Revive Social Pro: %s off this week', 'tweet-old-post' ), '60%' );
			// translators: %s - discount.
			$config['upgrade_menu_text'] = sprintf( __( 'BF Sale - %s off', 'tweet-old-post' ), '60%' );
		}

		$url_params    = array(
			'utm_term' => $is_pro ? 'plan-' . $plan : 'free',
			'lkey'     => ! empty( $license ) ? $license : false,
			'expired'  => $is_expired ? '1' : false,
		);

		$config['message']  = $message;
		$config['cta_label'] = $cta_label;
		$config['sale_url'] = add_query_arg(
			$url_params,
			tsdk_translate_link( tsdk_utmify( 'https://themeisle.link/rs-bf', 'bfcm', 'revive' ) )
		);

		$configs[ ROP_PRODUCT_SLUG ] = $config;

		return $configs;
	}

	/**
	 * Register meta for the plugin.
	 *
	 * @return void
	 */
	public function register_meta() {
		$auth_can_edit_posts = function () {
			return current_user_can( 'edit_posts' );
		};

		// Only share requests and the cron write these; a REST request has them removed.
		$auth_server_owned = '__return_false';

		// A published post's selection is set by share requests, or by the REST request that publishes it.
		$auth_share_selection = static function ( $allowed, $meta_key, $post_id ): bool {
			return current_user_can( 'edit_posts' ) && ( 'publish' !== get_post_status( $post_id ) || isset( self::$rest_selection[ $post_id ] ) );
		};

		// JSON-encoded automatically by WP.
		$sanitize_passthrough = function ( $value ) {
			return $value;
		};
		$sanitize_share_messages = function ( $messages ) {
			if ( ! is_array( $messages ) ) {
				return array();
			}

			$sanitized = array();
			foreach ( $messages as $message ) {
				if ( ! is_array( $message ) || ! isset( $message['rop_custom_description'] ) || ! is_scalar( $message['rop_custom_description'] ) ) {
					continue;
				}

				// Strip tags but keep the text as typed: every "&" is encoded first, so the decode
				// reverses only the encoding added here. A "<" that cannot open a tag, or has no
				// closing ">", is encoded so strip_tags() keeps it; edge whitespace is not trimmed.
				// Repeat until nothing is stripped, because a decoded lone "<" can join the text after a removed tag.
				$description = wp_check_invalid_utf8( (string) $message['rop_custom_description'] );
				do {
					$previous    = $description;
					$description = preg_replace( '/<(?![a-zA-Z!?]|\/[a-zA-Z])/', '&lt;', str_replace( '&', '&amp;', $description ) );
					$description = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', wp_pre_kses_less_than( $description ) );
					$description = html_entity_decode( strip_tags( $description ), ENT_QUOTES, 'UTF-8' );
				} while ( $description !== $previous );

				$sanitized[] = array(
					'rop_custom_description' => $description,
				);
			}

			return $sanitized;
		};

		register_post_meta(
			'',
			'rop_custom_images_group',
			array(
				'single'            => true,
				'type'              => 'object',
				'sanitize_callback' => $sanitize_passthrough,
				'auth_callback'     => $auth_can_edit_posts,
				'show_in_rest'      => array(
					'schema' => array(
						'type'       => 'object',
						'properties' => array(), // Leave blank to allow dynamic keys, or define expected keys
						'additionalProperties' => array(
							'type'       => 'object',
							'properties' => array(
								'rop_custom_image' => array(
									'type' => 'integer',
								),
							),
						),
					),
				),
			)
		);

		register_post_meta(
			'',
			'rop_custom_messages_group',
			array(
				'single'            => true,
				'type'              => 'array',
				'sanitize_callback' => $sanitize_share_messages,
				'auth_callback'     => $auth_can_edit_posts,
				'show_in_rest'      => array(
					'schema' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'rop_custom_description' => array(
									'type' => 'string',
								),
							),
						),
					),
				),
			)
		);

		register_post_meta(
			'',
			'rop_publish_now',
			array(
				'single'            => true,
				'type'              => 'string',
				'default'           => 'initial', // Weird Gutenberg behavior that sends the default before sending the actual value, so we send a default that does not conflict with the actual values.
				'sanitize_callback' => 'sanitize_text_field',
				'auth_callback'     => $auth_share_selection,
				'show_in_rest'      => true,
			)
		);

		$services = new Rop_Services_Model();
		$active   = array_keys( $services->get_active_accounts() );
		$accounts = array_fill_keys( $active, '' );

		register_post_meta(
			'',
			'rop_publish_now_accounts',
			array(
				'single'            => true,
				'type'              => 'object',
				'default'           => $accounts,
				'sanitize_callback' => $sanitize_passthrough,
				'auth_callback'     => $auth_share_selection,
				'show_in_rest'      => array(
					'schema' => array(
						'type'                 => 'object',
						'additionalProperties' => array(
							'type' => 'string',
						),
					),
				),
			)
		);

		register_post_meta(
			'',
			'rop_publish_now_history',
			array(
				'single'            => true,
				'type'              => 'array',
				'default'           => array(),
				'sanitize_callback' => $sanitize_passthrough,
				'auth_callback'     => $auth_server_owned,
				'show_in_rest' => array(
					'schema' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'account'   => array( 'type' => 'string' ),
								'service'   => array( 'type' => 'string' ),
								'timestamp' => array( 'type' => 'integer' ),
								'status'    => array( 'type' => 'string' ),
							),
							'required' => array( 'account', 'service', 'timestamp', 'status' ),
						),
					),
				),
			)
		);

		register_post_meta(
			'',
			'rop_publish_now_status',
			array(
				'single'            => true,
				'type'              => 'string',
				'default'           => 'pending',
				'sanitize_callback' => 'sanitize_text_field',
				'auth_callback'     => $auth_server_owned,
				'show_in_rest'      => true,
			)
		);
	}
}
