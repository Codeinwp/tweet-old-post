<?php

/**
 * The class responsible for all ROP's notices.
 *
 * NOTE: Not all notices has been migrated to this class.
 *
 * @link       https://revive.social/
 * @since      8.7.0
 *
 * @package    Rop
 * @subpackage Rop/admin
 */
class Rop_Admin_Notices {

	/**
	 * Displays an upsell for Revive Network plugin
	 *
	 * @since    8.7.0
	 * @return void
	 */
	public function rop_revive_network_nag_delayed() {

		$notice_id = 'rop_revive_network_nag';
		$user_id = wp_get_current_user()->ID;

		 $days_since_installed = Rop_Admin_Notices_Helpers::rop_get_days_since_installed();
		 $should_show_notice = Rop_Admin_Notices_Helpers::rop_should_show_notice( $user_id, $notice_id );
		 $revive_network_active = class_exists( 'Revive_Network_Admin' );

		if ( $days_since_installed >= 3 && $should_show_notice && $revive_network_active === false ) {

			$plugin_image_path = ROP_LITE_URL . 'assets/img/revive-network-logo.png';
			$upsell_title = Rop_I18n::get_labels( 'notices.revive_network_upsell_notice_title' );
			$upsell_body = Rop_I18n::get_labels( 'notices.revive_network_upsell_notice_body' );
			$learn_more = Rop_I18n::get_labels( 'misc.learn_more' );
			$dismiss = Rop_I18n::get_labels( 'notices.dismiss_permanently' );
			$nonce = wp_create_nonce( 'rop_notice_nonce_value' );

			$dismiss_url = admin_url( 'admin-ajax.php?action=rop_notice_dismissed&rop_notice_id=' . $notice_id . '&rop_notice_nonce=' . $nonce );
			$upsell_link = tsdk_utmify( Rop_Admin::RN_LINK, 'rn', 'admin_notice' );
			$markup = <<<UPSELLHTML
				
				<div class="update-nag rop-revive-network-admin-notice">
				<div class="rop-revive-network-notice-logo"></div> 
				<p class="rop-revive-network-notice-title">$upsell_title </p> 
				<p class="rop-revive-network-notice-body">$upsell_body </p>
				<br>
				<ul class="rop-revive-network-notice-body rop-revive-network-red">
				<li><span class="dashicons dashicons-share-alt2"></span><a target="_blank" href="$upsell_link" style="color: #2b4fa3">$learn_more</a></li>
				<li><span class="dashicons dashicons-dismiss"></span><a href="$dismiss_url" style="color: #2b4fa3">$dismiss</a></li>
				</ul>
				
				</div>
UPSELLHTML;
			echo $markup;
		}

	}

	/**
	 * The ID of the notice about X and OAuth 1.0a.
	 *
	 * A new ID from the first day of the month X stops it, so the notice comes back once. In a network each site has
	 * its own ID, because dismissing is stored for the user and not for the site.
	 *
	 * @return non-falsy-string
	 */
	private function x_oauth1_notice_id() {
		$last_month = gmdate( 'Y-m', Rop_Twitter_Service::oauth1_end() );

		$notice_id  = gmdate( 'Y-m' ) < $last_month ? 'rop-x-oauth1-notice-dismissed' : 'rop-x-oauth1-last-notice-dismissed';

		return is_multisite() ? $notice_id . '-' . get_current_blog_id() : $notice_id;
	}

	/**
	 * Ask to reconnect the X accounts that use OAuth 1.0a.
	 *
	 * @return void
	 */
	public function x_oauth1_notice() {
		$notice_id = $this->x_oauth1_notice_id();
		// The same right as the dashboard, where the account is reconnected.
		if ( ! current_user_can( 'manage_options' ) || get_user_meta( get_current_user_id(), $notice_id ) ) {
			return;
		}

		$messages = array();
		$date     = date_i18n( get_option( 'date_format' ), Rop_Twitter_Service::oauth1_end() );
		foreach ( ( new Rop_Services_Model() )->get_authenticated_services( 'twitter' ) as $service ) {
			if ( empty( $service['available_accounts'] ) || ! Rop_Twitter_Service::is_oauth1( $service['credentials'] ) ) {
				continue;
			}
			$message = Rop_Twitter_Service::has_oauth1_ended()
				/* translators: 1: the name of an X account, 2: a date. */
				? __( 'Your X account %1$s uses a sign-in that X turned off on %2$s. Reconnect it to keep sharing.', 'tweet-old-post' )
				/* translators: 1: the name of an X account, 2: a date. */
				: __( 'Your X account %1$s uses a sign-in that X turns off on %2$s. Reconnect it to keep sharing.', 'tweet-old-post' );
			foreach ( $service['available_accounts'] as $account ) {
				$messages[] = sprintf( $message, $account['user'], $date );
			}
		}

		if ( ! $messages ) {
			return;
		}
		$dismiss_url = wp_nonce_url( admin_url( 'admin-ajax.php?action=rop_notice_dismissed&rop_notice_id=' . $notice_id ), 'rop_notice_nonce_value', 'rop_notice_nonce' );
		?>
		<div class="notice notice-warning">
			<?php foreach ( $messages as $message ) : ?>
				<p><b>Revive Social:</b> <?php echo esc_html( $message ); ?></p>
			<?php endforeach; ?>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=TweetOldPost' ) ); ?>"><?php esc_html_e( 'Reconnect X', 'tweet-old-post' ); ?></a>
				<a class="button" href="<?php echo esc_url( $dismiss_url ); ?>"><?php esc_html_e( 'Dismiss', 'tweet-old-post' ); ?></a>
			</p>
		</div>
		<?php
	}
}
