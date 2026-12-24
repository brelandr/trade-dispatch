<?php
/**
 * Portal account linking (user ID on customer row, inbox-verified invites).
 *
 * @package Trade_Dispatch
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Links trdsp_customers.wp_user_id to a WordPress account without trusting profile email alone.
 */
class TRDSP_Portal_Link {

	const TRANSIENT_PREFIX = 'trdsp_portal_invite_';

	/**
	 * Hooks.
	 */
	public static function hooks() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_handle_claim_query' ) );
		add_action( 'admin_post_trdsp_portal_claim', array( __CLASS__, 'handle_claim_post' ) );
		add_action( 'admin_post_nopriv_trdsp_portal_claim', array( __CLASS__, 'handle_claim_post' ) );
	}

	/**
	 * Linked customer for portal access (never matches by account email alone).
	 *
	 * @param int $user_id WordPress user ID.
	 * @return array<string,mixed>|null
	 */
	public static function customer_for_user( $user_id = 0 ) {
		$user_id = $user_id > 0 ? absint( $user_id ) : get_current_user_id();
		if ( $user_id < 1 ) {
			return null;
		}
		return TRDSP_Customers::get_by_user_id( $user_id );
	}

	/**
	 * Email a signed link after booking confirm when no new account can be created.
	 *
	 * @param int    $customer_id Customer row ID.
	 * @param string $email       Customer email on file.
	 * @return bool Whether wp_mail was attempted.
	 */
	public static function send_invite( $customer_id, $email ) {
		$customer_id = absint( $customer_id );
		$email       = sanitize_email( $email );
		if ( $customer_id < 1 || ! is_email( $email ) ) {
			return false;
		}
		$customer = TRDSP_Customers::get( $customer_id );
		if ( ! $customer || (int) ( $customer['wp_user_id'] ?? 0 ) > 0 ) {
			return false;
		}
		$token = wp_generate_password( 32, false, false );
		set_transient(
			self::TRANSIENT_PREFIX . $token,
			array(
				'customer_id' => $customer_id,
				'email'       => $email,
			),
			7 * DAY_IN_SECONDS
		);
		$portal = class_exists( 'TRDSP_Portal' ) ? TRDSP_Portal::url_if_set() : '';
		if ( '' === $portal ) {
			$portal = home_url( '/' );
		}
		$claim_url = add_query_arg( 'trdsp_portal_claim', rawurlencode( $token ), $portal );
		$business  = '';
		if ( class_exists( 'TRDSP_Mail' ) ) {
			$settings = get_option( 'trdsp_settings', array() );
			$business = is_array( $settings ) ? sanitize_text_field( (string) ( $settings['business_name'] ?? '' ) ) : '';
		}
		if ( '' === $business ) {
			$business = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		}
		/* translators: %s: Site or business name. */
		$subject = sprintf( __( 'Open your %s customer portal', 'trade-dispatch' ), $business );
		$body    = __( 'To view visits and estimates in the customer portal, open the link below while signed in with this email address (or sign in first), then we will connect your account.', 'trade-dispatch' ) . "\n\n";
		$body   .= $claim_url . "\n\n";
		$body   .= __( 'This link expires in seven days. If you did not request service, you can ignore this message.', 'trade-dispatch' );
		return (bool) wp_mail( $email, $subject, $body );
	}

	/**
	 * Staff-triggered invite using the email stored on the customer record.
	 *
	 * @param int $customer_id Customer row ID.
	 * @return bool
	 */
	public static function send_invite_for_customer( $customer_id ) {
		$customer = TRDSP_Customers::get( absint( $customer_id ) );
		if ( ! $customer ) {
			return false;
		}
		return self::send_invite( (int) $customer['id'], (string) ( $customer['email'] ?? '' ) );
	}

	/**
	 * Claim link on the portal page redirects to admin-post handler when logged in.
	 */
	public static function maybe_handle_claim_query() {
		if ( ! isset( $_GET['trdsp_portal_claim'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Token is the secret.
			return;
		}
		if ( ! is_user_logged_in() ) {
			$token = sanitize_text_field( wp_unslash( $_GET['trdsp_portal_claim'] ) );
			$login = wp_login_url( add_query_arg( 'trdsp_portal_claim', rawurlencode( $token ), class_exists( 'TRDSP_Portal' ) ? TRDSP_Portal::url() : home_url( '/' ) ) );
			wp_safe_redirect( esc_url_raw( $login ) );
			exit;
		}
		$token = sanitize_text_field( wp_unslash( $_GET['trdsp_portal_claim'] ) );
		$url   = add_query_arg(
			array(
				'action'              => 'trdsp_portal_claim',
				'trdsp_portal_claim'  => rawurlencode( $token ),
				'_wpnonce'            => wp_create_nonce( 'trdsp_portal_claim_' . $token ),
			),
			admin_url( 'admin-post.php' )
		);
		wp_safe_redirect( esc_url_raw( $url ) );
		exit;
	}

	/**
	 * Complete invite after login; requires token + matching account email.
	 */
	public static function handle_claim_post() {
		$token = isset( $_REQUEST['trdsp_portal_claim'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['trdsp_portal_claim'] ) ) : '';
		if ( '' === $token || ! wp_verify_nonce( isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '', 'trdsp_portal_claim_' . $token ) ) {
			wp_die( esc_html__( 'This portal link is invalid or has expired.', 'trade-dispatch' ) );
		}
		if ( ! is_user_logged_in() || ! current_user_can( 'trdsp_portal' ) ) {
			wp_die( esc_html__( 'Sign in with a customer portal account to continue.', 'trade-dispatch' ) );
		}
		$payload = get_transient( self::TRANSIENT_PREFIX . $token );
		if ( ! is_array( $payload ) || empty( $payload['customer_id'] ) || empty( $payload['email'] ) ) {
			wp_die( esc_html__( 'This portal link is invalid or has expired.', 'trade-dispatch' ) );
		}
		$user = wp_get_current_user();
		if ( ! $user instanceof WP_User || 0 !== strcasecmp( (string) $user->user_email, (string) $payload['email'] ) ) {
			wp_die( esc_html__( 'Sign in with the same email address that received this link before opening it.', 'trade-dispatch' ) );
		}
		$linked = TRDSP_Customers::link_wp_user( (int) $payload['customer_id'], (int) $user->ID );
		if ( is_wp_error( $linked ) ) {
			wp_die( esc_html( $linked->get_error_message() ) );
		}
		delete_transient( self::TRANSIENT_PREFIX . $token );
		$redirect = class_exists( 'TRDSP_Portal' ) ? TRDSP_Portal::url() : home_url( '/' );
		wp_safe_redirect( esc_url_raw( add_query_arg( 'trdsp_portal', 'linked', $redirect ) ) );
		exit;
	}

	/**
	 * Changing the account email must not keep a portal link earned under the old address.
	 *
	 * @param int     $user_id      User ID.
	 * @param WP_User $old_user_data Previous user object.
	 */
	public static function maybe_clear_link_on_email_change( $user_id, $old_user_data ) {
		if ( ! $old_user_data instanceof WP_User ) {
			return;
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}
		if ( 0 === strcasecmp( (string) $user->user_email, (string) $old_user_data->user_email ) ) {
			return;
		}
		TRDSP_Customers::clear_wp_user_link( (int) $user_id );
	}
}