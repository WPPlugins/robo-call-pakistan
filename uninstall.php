<?php
/**
 * Removes the plugin's options and tables. Orders and their notes are kept.
 *
 * @package RoboCallWooCommerce
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Another copy of this plugin is still installed (e.g. moving between the platform download and the WordPress.org
// copy, which share their settings): keep everything for it.
if ( ! function_exists( 'get_plugins' ) ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
}
foreach ( get_plugins() as $rcwc_file => $rcwc_data ) {
	if ( WP_UNINSTALL_PLUGIN !== $rcwc_file && in_array( $rcwc_data['TextDomain'], array( 'robo-call-pakistan', 'robocall-woocommerce' ), true ) ) {
		return;
	}
}

global $wpdb;
foreach ( array( 'rcwc_connection', 'rcwc_rules', 'rcwc_settings', 'rcwc_db_version', 'rcwc_auth_failed', 'rcwc_low_balance', 'rcwc_last_webhook', 'rcwc_latest_version' ) as $rcwc_opt ) {
	delete_option( $rcwc_opt );
}
// any other setting the plugin stored (all prefixed rcwc_), its cached data and per-user notice choices
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( 'rcwc_' ) . '%', $wpdb->esc_like( '_transient_rcwc_' ) . '%', $wpdb->esc_like( '_transient_timeout_rcwc_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( 'rcwc_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
delete_transient( 'rcwc_bootstrap' );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}rcwc_log" ); // phpcs:ignore
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}rcwc_checkouts" ); // phpcs:ignore
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	foreach ( array( 'rcwc_poll', 'rcwc_heartbeat', 'rcwc_checkouts_sweep', 'rcwc_run_rule', 'rcwc_new_order', 'rcwc_tracking_check' ) as $rcwc_hook ) {
		as_unschedule_all_actions( $rcwc_hook );
	}
}
wp_clear_scheduled_hook( 'rcwc_update_check' );
