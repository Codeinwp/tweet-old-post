<?php

/**
 * The plugin pointers class.
 *
 * This is used to help users get familiar with the plugin's options
 *
 * @since      8.1.4
 * @package    Rop
 * @subpackage Rop/includes
 * @author     ThemeIsle <friends@revive.social>
 */
class Rop_Pointers {

	/**
	 * Pointer support script and CSS.
	 *
	 * @since   8.1.4
	 * @access  public
	 * @return void
	 */
	public function rop_setup_pointer_support() {
		wp_enqueue_style( 'wp-pointer' );
		wp_enqueue_script( 'wp-pointer' );
	}

	/**
	 * Fix dismiss button orientation.
	 *
	 * @since   8.1.4
	 * @access  public
	 * @return void
	 */
	public function rop_pointer_button_css() {
		$side = is_rtl() ? 'right' : 'left';

		echo "
    <style>
    html{
      scroll-behavior: smooth;
    }
    .rop-pointer-buttons .close {
      float: $side;
      margin: 4px 20px;
    }
    body:has(#rop_core .modal.active) .rop-pointer{
      visibility: hidden;
    }
    </style>
    ";
	}

	/**
	 * The dashboard tour of the current user: connect an account, choose how often to share, start sharing.
	 *
	 * A new site starts it. It then continues after an account is connected, until the user closes it.
	 *
	 * @return array{interval_tab: string, interval_seen: bool, dismiss: string, next: string, steps: array<string, array{title: string, text: string}>}|null Null when there is no tour to show.
	 */
	public function get_dashboard_tour() {
		$user_id   = get_current_user_id();
		$dismissed = explode( ',', (string) get_user_meta( $user_id, 'dismissed_wp_pointers', true ) );

		// The option is set on sites that saw the long tour of earlier versions.
		if ( get_option( 'rop_dashboard_pointers_queued' ) || in_array( 'rop-tour', $dismissed, true ) ) {
			return null;
		}

		if ( ! get_user_meta( $user_id, 'rop_tour_started', true ) ) {
			if ( ! empty( get_option( 'rop_data' ) ) ) {
				return null;
			}
			update_user_meta( $user_id, 'rop_tour_started', 1 );
		}

		$license      = ( new Rop_Global_Settings() )->license_type();
		$per_account  = $license > 1 && 7 !== $license; // Starter has the plan number 7.
		$min_interval = ( new Rop_Settings_Model() )->get_min_interval();

		return array(
			'interval_tab'  => $per_account ? 'schedule' : 'settings',
			'interval_seen' => in_array( 'rop-tour-interval', $dismissed, true ),
			'dismiss'       => __( 'Dismiss', 'tweet-old-post' ),
			'next'          => __( 'Next', 'tweet-old-post' ),
			'steps'         => array(
				'connect'  => array(
					'title' => __( 'Connect your first account', 'tweet-old-post' ),
					'text'  => __( 'Choose a network to connect. Facebook needs a Page; X needs your own API keys.', 'tweet-old-post' ),
				),
				'interval' => array(
					'title' => __( 'Choose how often to share', 'tweet-old-post' ),
					'text'  => $per_account
						? __( 'Set how often each account shares.', 'tweet-old-post' )
						/* translators: %s: a length of time, such as "12 hours". */
						: sprintf( __( 'How often should we share? The shortest time between two shares is %s.', 'tweet-old-post' ), human_time_diff( 0, (int) ( $min_interval * HOUR_IN_SECONDS ) ) ),
				),
				'start'    => array(
					'title' => __( 'Start sharing', 'tweet-old-post' ),
					'text'  => __( 'Your posts go out on the schedule you chose. You can stop at any time.', 'tweet-old-post' ),
				),
			),
		);
	}

	/**
	 * Shows the "Get Started" pointer on the Plugins screen.
	 *
	 * @since   8.1.4
	 * @access  public
	 * @return void
	 */
	public function rop_enqueue_pointers() {

		$screen = get_current_screen();

		if ( empty( $screen ) || 'plugins' !== $screen->id || get_option( 'rop_menu_pointer_queued' ) || ! empty( get_option( 'rop_data' ) ) ) {
			return;
		}

		update_option( 'rop_menu_pointer_queued', 1 );
		?>
		<script type="text/javascript">
			jQuery(function ($) {
				setTimeout(function () {
					$('#toplevel_page_TweetOldPost').pointer({
						pointerClass: 'wp-pointer rop-pointer',
						content: <?php echo wp_json_encode( '<h3>' . esc_html__( 'Get Started', 'tweet-old-post' ) . '</h3><p>' . esc_html__( 'Click here to get started with Revive Social.', 'tweet-old-post' ) . '</p>' ); ?>,
						position: {edge: 'left', align: 'left'},
						buttons: function (event, t) {
							return $('<div class="rop-pointer-buttons" />').append(
								$('<a class="close" href="#" />').text(<?php echo wp_json_encode( __( 'Dismiss', 'tweet-old-post' ) ); ?>).on('click', function (e) {
									e.preventDefault();
									t.element.pointer('destroy');
								}),
								$('<a class="button button-primary next" />').attr('href', <?php echo wp_json_encode( admin_url( 'admin.php?page=TweetOldPost' ) ); ?>).text(<?php echo wp_json_encode( __( 'Next', 'tweet-old-post' ) ); ?>)
							);
						}
					}).pointer('open');
				}, 800);
			});
		</script>
		<?php
	}

}
