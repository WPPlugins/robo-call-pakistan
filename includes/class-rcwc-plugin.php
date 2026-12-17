<?php
/**
 * Bootstrap: wires the modules, schedules background work and keeps the platform informed (heartbeat).
 *
 * @package RoboCallWooCommerce
 */

defined( 'ABSPATH' ) || exit;

class RCWC_Plugin {

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'missing_wc' ) );
			return;
		}
		if ( get_option( 'rcwc_db_version' ) !== RCWC_VERSION ) {
			RCWC_Log::install();
			update_option( 'rcwc_db_version', RCWC_VERSION, false );
			update_option( 'rcwc_post_update', 1, false );
		}
		if ( get_option( 'rcwc_post_update' ) ) {
			add_action( 'admin_init', array( __CLASS__, 'post_update' ) ); // new version: re-read platform setup, report version
		}
		RCWC_Statuses::init();
		RCWC_Connect::init();
		RCWC_Automations::init();
		RCWC_Tracking::init();
		RCWC_Webhook::init();
		RCWC_Intel::init();
		RCWC_Checkouts::init();
		RCWC_Otp::init();
		if ( is_admin() ) {
			RCWC_Admin::init();
		}
		add_action( 'rcwc_heartbeat', array( __CLASS__, 'heartbeat' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( RCWC_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function missing_wc() {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Robo Call Pakistan for WooCommerce needs WooCommerce to be installed and active.', 'robo-call-pakistan' ) . '</p></div>';
	}

	public static function activate() {
		RCWC_Log::install();
		update_option( 'rcwc_db_version', RCWC_VERSION, false );
		if ( ! RCWC_Settings::is_connected() ) {
			set_transient( 'rcwc_activation_redirect', 1, 60 );
		}
	}

	public static function deactivate() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			foreach ( array( 'rcwc_poll', 'rcwc_heartbeat', 'rcwc_checkouts_sweep' ) as $hook ) {
				as_unschedule_all_actions( $hook, array(), 'robocall' );
			}
		}
	}

	/** Recurring background work (Action Scheduler, shipped with WooCommerce). */
	public static function schedule() {
		if ( ! function_exists( 'as_has_scheduled_action' ) || get_transient( 'rcwc_scheduled' ) ) {
			return;
		}
		$jobs = array(
			'rcwc_poll'            => 5 * MINUTE_IN_SECONDS,
			'rcwc_checkouts_sweep' => 10 * MINUTE_IN_SECONDS,
			'rcwc_heartbeat'       => 12 * HOUR_IN_SECONDS,
		);
		foreach ( $jobs as $hook => $every ) {
			if ( ! as_has_scheduled_action( $hook, array(), 'robocall' ) ) {
				as_schedule_recurring_action( time() + 60, $every, $hook, array(), 'robocall' );
			}
		}
		set_transient( 'rcwc_scheduled', 1, HOUR_IN_SECONDS );
	}

	/** Versions and 30-day totals, so the platform can show this store's health. */
	public static function heartbeat() {
		if ( ! RCWC_Settings::is_connected() ) {
			return;
		}
		$s = RCWC_Log::stats( 30 );
		$r = RCWC_API::post(
			'/integration/heartbeat',
			array(
				'plugin_version'   => RCWC_VERSION,
				'platform_version' => 'WP ' . get_bloginfo( 'version' ) . ' / WC ' . ( defined( 'WC_VERSION' ) ? WC_VERSION : '?' ),
				'site_name'        => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				'stats'            => array(
					'calls_30d'     => (int) $s['calls'],
					'answered_30d'  => (int) $s['answered'],
					'sms_30d'       => (int) $s['sms'],
					'confirmed_30d' => (int) $s['confirmed'],
					'cancelled_30d' => (int) $s['cancelled'],
					'rules_active'  => count( array_filter( RCWC_Settings::rules(), function ( $r ) {
						return ! empty( $r['enabled'] );
					} ) ),
				),
			)
		);
		if ( $r['ok'] && ! empty( $r['data']['latest_plugin'] ) ) {
			update_option( 'rcwc_latest_version', sanitize_text_field( $r['data']['latest_plugin'] ), false );
		}
	}

	public static function action_links( $links ) {
		$url = admin_url( 'admin.php?page=' . ( RCWC_Settings::is_connected() ? 'robocall' : 'robocall-setup' ) );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html( RCWC_Settings::is_connected() ? __( 'Dashboard', 'robo-call-pakistan' ) : __( 'Connect', 'robo-call-pakistan' ) ) . '</a>' );
		return $links;
	}

	/** First admin page load after a new version: re-read the platform setup and report the version. */
	public static function post_update() {
		delete_option( 'rcwc_post_update' );
		do_action( 'rcwc_post_update' );
		if ( RCWC_Settings::is_connected() ) {
			RCWC_API::bootstrap( true );
			self::heartbeat();
		}
	}
}
