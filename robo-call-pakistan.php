<?php
/**
 * Plugin Name:       Robo Call Pakistan for WooCommerce
 * Plugin URI:        https://platform.robocall.pk/docs/integrations
 * Description:       Automated order confirmation calls, SMS and checkout OTP for WooCommerce, connected to your Robo Call Pakistan Platform account. Calls and SMS on any order status (including custom statuses), keypress replies that update the order, bulk calls and SMS from a sheet, and AI order checks: address validation, duplicate orders and incomplete checkouts.
 * Version:           1.5.2
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Robo Call Pakistan
 * Author URI:        https://robocall.pk
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       robo-call-pakistan
 * WC requires at least: 7.0
 * WC tested up to:   11.3
 *
 * @package RoboCallWooCommerce
 */

defined( 'ABSPATH' ) || exit;

define( 'RCWC_VERSION', '1.5.2' );
define( 'RCWC_FILE', __FILE__ );
define( 'RCWC_DIR', plugin_dir_path( __FILE__ ) );
define( 'RCWC_URL', plugin_dir_url( __FILE__ ) );
if ( ! defined( 'RCWC_PLATFORM_URL' ) ) {
	// Override in wp-config.php only for testing against another platform instance.
	define( 'RCWC_PLATFORM_URL', 'https://platform.robocall.pk' );
}

require_once RCWC_DIR . 'includes/class-rcwc-settings.php';
require_once RCWC_DIR . 'includes/class-rcwc-api.php';
require_once RCWC_DIR . 'includes/class-rcwc-log.php';
require_once RCWC_DIR . 'includes/class-rcwc-orders.php';
require_once RCWC_DIR . 'includes/class-rcwc-tracking.php';
require_once RCWC_DIR . 'includes/class-rcwc-statuses.php';
require_once RCWC_DIR . 'includes/class-rcwc-connect.php';
require_once RCWC_DIR . 'includes/class-rcwc-automations.php';
require_once RCWC_DIR . 'includes/class-rcwc-webhook.php';
require_once RCWC_DIR . 'includes/class-rcwc-intel.php';
require_once RCWC_DIR . 'includes/class-rcwc-checkouts.php';
require_once RCWC_DIR . 'includes/class-rcwc-admin.php';
require_once RCWC_DIR . 'includes/class-rcwc-admin-rules.php';
require_once RCWC_DIR . 'includes/class-rcwc-bulk.php';
require_once RCWC_DIR . 'includes/class-rcwc-otp.php';
require_once RCWC_DIR . 'includes/class-rcwc-plugin.php';

register_activation_hook( __FILE__, array( 'RCWC_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'RCWC_Plugin', 'deactivate' ) );

// Declare compatibility with WooCommerce High-Performance Order Storage and the block checkout.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', RCWC_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', RCWC_FILE, true );
		}
	}
);

add_action( 'plugins_loaded', array( 'RCWC_Plugin', 'instance' ) );
