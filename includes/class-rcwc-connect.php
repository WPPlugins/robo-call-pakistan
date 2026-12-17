<?php
/**
 * One-click connection to the Robo Call Pakistan Platform. The store owner approves the connection on the platform;
 * the platform sends back a one-time code (10 minutes) that this site exchanges server-to-server for its own API key,
 * so nobody copies or pastes keys.
 *
 * @package RoboCallWooCommerce
 */

defined( 'ABSPATH' ) || exit;

class RCWC_Connect {

	public static function init() {
		add_action( 'admin_post_rcwc_connect', array( __CLASS__, 'start' ) );
		add_action( 'admin_post_rcwc_disconnect', array( __CLASS__, 'disconnect' ) );
		add_action( 'admin_post_rcwc_refresh', array( __CLASS__, 'refresh' ) );
		add_action( 'admin_post_rcwc_webhook_retry', array( __CLASS__, 'webhook_retry' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_return' ) );
	}

	public static function site_url() {
		return untrailingslashit( home_url() );
	}

	public static function return_url() {
		return admin_url( 'admin.php?page=robocall-setup' );
	}

	/** Step 1: send the store owner to the platform to approve the connection. */
	public static function start() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'robo-call-pakistan' ) );
		}
		check_admin_referer( 'rcwc_connect' );
		$state = wp_generate_password( 40, false, false );
		set_transient( 'rcwc_state_' . get_current_user_id(), $state, 30 * MINUTE_IN_SECONDS );
		$url = add_query_arg(
			array(
				'site_url'   => rawurlencode( self::site_url() ),
				'return_url' => rawurlencode( self::return_url() ),
				'state'      => $state,
				'site_name'  => rawurlencode( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
				'signup'     => empty( $_POST['signup'] ) ? false : '1', // new to the service: open sign-up first, then come back to approve
			),
			rtrim( RCWC_PLATFORM_URL, '/' ) . '/app/integrations/woocommerce/connect'
		);
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect -- the platform is a fixed, trusted host
		exit;
	}

	/** Step 2: the platform redirects back with ?robocall_code=…&state=… */
	public static function handle_return() {
		if ( ! empty( $_GET['robocall_error'] ) && ! empty( $_GET['page'] ) && 'robocall-setup' === $_GET['page'] && current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			self::flash( 'warning', __( 'Connection cancelled. Click Connect when you are ready.', 'robo-call-pakistan' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=robocall-setup' ) );
			exit;
		}
		if ( empty( $_GET['robocall_code'] ) || empty( $_GET['page'] ) || 'robocall-setup' !== $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$code     = sanitize_text_field( wp_unslash( $_GET['robocall_code'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$state    = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$expected = get_transient( 'rcwc_state_' . get_current_user_id() );
		delete_transient( 'rcwc_state_' . get_current_user_id() );
		if ( ! $expected || ! hash_equals( (string) $expected, $state ) ) {
			self::flash( 'error', __( 'The connection link expired or was opened by another user. Please click Connect again.', 'robo-call-pakistan' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=robocall-setup' ) );
			exit;
		}
		$r = RCWC_API::request( 'POST', '/integrations/exchange', array( 'code' => $code, 'site_url' => self::site_url() ), null, '' );
		if ( ! $r['ok'] || empty( $r['data']['api_key'] ) ) {
			/* translators: %s: error from the platform */
			self::flash( 'error', sprintf( __( 'Could not finish connecting: %s', 'robo-call-pakistan' ), $r['error'] ? $r['error'] : __( 'no response', 'robo-call-pakistan' ) ) );
			wp_safe_redirect( admin_url( 'admin.php?page=robocall-setup' ) );
			exit;
		}
		$d = $r['data'];
		RCWC_Settings::clear_connection();
		RCWC_Settings::save_connection(
			array(
				'api_key'        => $d['api_key'],
				'integration_id' => isset( $d['integration_id'] ) ? $d['integration_id'] : '',
				'workspace'      => isset( $d['workspace'] ) ? sanitize_text_field( $d['workspace'] ) : '',
				'dashboard_url'  => isset( $d['dashboard_url'] ) ? esc_url_raw( $d['dashboard_url'] ) : '',
				'connected_at'   => time(),
				'connected_by'   => get_current_user_id(),
			)
		);
		delete_option( 'rcwc_auth_failed' );
		self::register_webhook();
		RCWC_API::bootstrap( true );
		RCWC_Plugin::heartbeat();
		self::flash( 'success', __( 'Your store is connected to Robo Call Pakistan.', 'robo-call-pakistan' ) );
		wp_safe_redirect( admin_url( 'admin.php?page=robocall-setup&step=automation' ) );
		exit;
	}

	/**
	 * Ask the platform to send call/SMS results to this site. Sites the platform can't reach (local, private
	 * networks, firewalls) still work: results are fetched every few minutes instead.
	 */
	public static function register_webhook() {
		$c = RCWC_Settings::connection();
		if ( ! empty( $c['webhook_id'] ) ) {
			RCWC_API::request( 'DELETE', '/webhooks/' . rawurlencode( $c['webhook_id'] ) );
		}
		$r = RCWC_API::post(
			'/webhooks',
			array(
				'url'         => rest_url( 'robocall/v1/webhook' ),
				'events'      => array( 'call.status_changed', 'sms.status_changed' ),
				'description' => 'WooCommerce plugin: ' . wp_parse_url( home_url(), PHP_URL_HOST ),
			)
		);
		if ( $r['ok'] && ! empty( $r['data']['secret'] ) ) {
			RCWC_Settings::save_connection(
				array(
					'webhook_id'     => $r['data']['id'],
					'webhook_secret' => $r['data']['secret'],
					'webhook_error'  => '',
				)
			);
			return true;
		}
		RCWC_Settings::save_connection(
			array(
				'webhook_id'     => '',
				'webhook_secret' => '',
				'webhook_error'  => $r['error'] ? $r['error'] : 'HTTP ' . $r['status'],
			)
		);
		return false;
	}

	public static function webhook_retry() {
		self::guard( 'rcwc_webhook_retry' );
		$ok = self::register_webhook();
		self::flash( $ok ? 'success' : 'warning', $ok ? __( 'Live updates are on: results now arrive instantly.', 'robo-call-pakistan' ) : __( 'The platform could not reach this site, so results are checked every 5 minutes instead.', 'robo-call-pakistan' ) );
		wp_safe_redirect( admin_url( 'admin.php?page=robocall-settings' ) );
		exit;
	}

	public static function refresh() {
		self::guard( 'rcwc_refresh' );
		$b = RCWC_API::bootstrap( true );
		self::flash( $b ? 'success' : 'error', $b ? __( 'Voices, senders and balances refreshed.', 'robo-call-pakistan' ) : __( 'Could not reach the platform. Check the connection.', 'robo-call-pakistan' ) );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=robocall' ) );
		exit;
	}

	/** Disconnect: remove our webhook on the platform and forget the key on this site. */
	public static function disconnect() {
		self::guard( 'rcwc_disconnect' );
		$c = RCWC_Settings::connection();
		if ( ! empty( $c['webhook_id'] ) ) {
			RCWC_API::request( 'DELETE', '/webhooks/' . rawurlencode( $c['webhook_id'] ) );
		}
		RCWC_Settings::clear_connection();
		delete_option( 'rcwc_auth_failed' );
		self::flash( 'success', __( 'Disconnected. To revoke the key completely, remove this store under Integrations on the platform.', 'robo-call-pakistan' ) );
		wp_safe_redirect( admin_url( 'admin.php?page=robocall-settings' ) );
		exit;
	}

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'robo-call-pakistan' ) );
		}
		check_admin_referer( $action );
	}

	public static function flash( $type, $msg ) {
		set_transient( 'rcwc_flash_' . get_current_user_id(), array( 'type' => $type, 'msg' => $msg ), 120 );
	}

	public static function take_flash() {
		$k = 'rcwc_flash_' . get_current_user_id();
		$f = get_transient( $k );
		if ( $f ) {
			delete_transient( $k );
		}
		return $f;
	}
}
