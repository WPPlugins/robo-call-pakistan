<?php
/**
 * Order statuses for call results. Built in: Robo Confirmed, Robo Cancelled, Robo Pending (not reached),
 * Robo No Action (answered, no key) and Callback Needed, using the wc-rcpk-* slugs of the older Robo Call plugin so
 * stores moving from it keep their orders. Store owners can add their own statuses (wc-rc-*) from the plugin.
 *
 * @package RoboCallWooCommerce
 */

defined( 'ABSPATH' ) || exit;

class RCWC_Statuses {

	const OPTION = 'rcwc_custom_statuses';

	public static function builtin() {
		return array(
			'wc-rcpk-confirmed' => _x( 'Robo Confirmed', 'Order status', 'robo-call-pakistan' ),
			'wc-rcpk-cancelled' => _x( 'Robo Cancelled', 'Order status', 'robo-call-pakistan' ),
			'wc-rcpk-pending'   => _x( 'Robo Pending', 'Order status', 'robo-call-pakistan' ),
			'wc-rcpk-noaction'  => _x( 'Robo No Action', 'Order status', 'robo-call-pakistan' ),
			'wc-rcpk-callback'  => _x( 'Callback Needed', 'Order status', 'robo-call-pakistan' ),
		);
	}

	public static function custom() {
		$c = get_option( self::OPTION, array() );
		return is_array( $c ) ? $c : array();
	}

	public static function statuses() {
		return array_merge( self::builtin(), self::custom() );
	}

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ), 99 );
		add_filter( 'wc_order_statuses', array( __CLASS__, 'add' ), 99 );
		add_action( 'wp_ajax_rcwc_create_status', array( __CLASS__, 'ajax_create' ) );
		add_action( 'admin_post_rcwc_delete_status', array( __CLASS__, 'delete' ) );
	}

	public static function register() {
		foreach ( self::statuses() as $slug => $label ) {
			if ( get_post_status_object( $slug ) ) {
				continue; // already registered (e.g. by the older Robo Call plugin)
			}
			register_post_status(
				$slug,
				array(
					'label'                     => $label,
					'public'                    => false,
					'exclude_from_search'       => false,
					'show_in_admin_all_list'    => true,
					'show_in_admin_status_list' => true,
					'label_count'               => self::label_count( $label ),
				)
			);
		}
	}

	/**
	 * The "Status (count)" label for the order list. The status name is already translated (built-in statuses) or
	 * typed by the store owner (custom statuses), so it is not passed through gettext again; this builds the same
	 * structure _n_noop() returns, with no text domain.
	 */
	public static function label_count( $label ) {
		$format = esc_html( $label ) . ' <span class="count">(%s)</span>';
		return array(
			0          => $format,
			1          => $format,
			'singular' => $format,
			'plural'   => $format,
			'context'  => null,
			'domain'   => null,
		);
	}

	public static function add( $statuses ) {
		foreach ( self::statuses() as $slug => $label ) {
			if ( ! isset( $statuses[ $slug ] ) ) {
				$statuses[ $slug ] = $label;
			}
		}
		return $statuses;
	}

	/** Create a store status; returns its slug without "wc-" (e.g. rc-call-later) or a WP_Error. */
	public static function create( $label ) {
		$label = trim( wp_strip_all_tags( (string) $label ) );
		if ( '' === $label || mb_strlen( $label ) > 40 ) {
			return new WP_Error( 'invalid', __( 'Give the status a name of up to 40 characters.', 'robo-call-pakistan' ) );
		}
		foreach ( wc_get_order_statuses() as $slug => $name ) {
			if ( 0 === strcasecmp( $name, $label ) ) {
				return substr( $slug, 3 ); // already exists: reuse it
			}
		}
		$base = substr( trim( sanitize_title( $label ), '-' ), 0, 14 );
		$base = '' === $base ? 'status' : rtrim( $base, '-' );
		$slug = 'wc-rc-' . $base;
		$i    = 2;
		while ( isset( wc_get_order_statuses()[ $slug ] ) || get_post_status_object( $slug ) ) {
			$slug = 'wc-rc-' . substr( $base, 0, 12 ) . $i++;
		}
		$c          = self::custom();
		$c[ $slug ] = $label;
		update_option( self::OPTION, $c, false );
		return substr( $slug, 3 );
	}

	public static function ajax_create() {
		check_ajax_referer( 'rcwc_ajax', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'robo-call-pakistan' ) ), 403 );
		}
		$slug = self::create( isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : '' );
		if ( is_wp_error( $slug ) ) {
			wp_send_json_error( array( 'message' => $slug->get_error_message() ), 422 );
		}
		$all = self::statuses() + wc_get_order_statuses();
		wp_send_json_success( array( 'slug' => $slug, 'label' => isset( $all[ 'wc-' . $slug ] ) ? $all[ 'wc-' . $slug ] : $slug ) );
	}

	/** Remove a store-created status (only when no order uses it). */
	public static function delete() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die();
		}
		check_admin_referer( 'rcwc_delete_status' );
		$slug = isset( $_GET['slug'] ) ? sanitize_key( wp_unslash( $_GET['slug'] ) ) : '';
		$c    = self::custom();
		if ( isset( $c[ $slug ] ) ) {
			if ( wc_get_orders( array( 'status' => array( substr( $slug, 3 ) ), 'limit' => 1, 'return' => 'ids' ) ) ) {
				RCWC_Connect::flash( 'error', __( 'Orders still use this status. Move them first.', 'robo-call-pakistan' ) );
			} else {
				unset( $c[ $slug ] );
				update_option( self::OPTION, $c, false );
				RCWC_Connect::flash( 'success', __( 'Status removed.', 'robo-call-pakistan' ) );
			}
		}
		wp_safe_redirect( admin_url( 'admin.php?page=robocall-settings#statuses' ) );
		exit;
	}
}
