<?php
/**
 * Courier tracking details for an order: number, link, courier and shipment status.
 *
 * Read from (first value found wins, per field):
 *   1. the meta keys set in Settings → Courier tracking,
 *   2. WooCommerce Shipment Tracking (and compatible plugins) items,
 *   3. meta keys used by common Pakistani courier plugins (PostEx, DVS courier, AfterShip, YITH…),
 *   4. order notes such as "Booked at PostEx with tracking # 12345".
 * Same sources and order as the Robo SMS Pakistan plugin, so stores moving over keep their variables.
 *
 * Also fires the "Tracking number added" trigger once per order when tracking first appears.
 *
 * @package RoboCallWooCommerce
 */

defined( 'ABSPATH' ) || exit;

class RCWC_Tracking {

	const SEEN = '_rcwc_tracking_seen';

	/** Per-request cache: order id => data. */
	private static $cache = array();

	const NUMBER_KEYS  = array( '_tracking_number', 'tracking_number', '_dvs_courier_tracking', 'dvs_courier_tracking', '_postex_tracking_number', 'postex_tracking_number', '_postex_cn', 'postex_cn', '_consignment_number', 'consignment_number', '_awb_number', 'awb_number', '_aftership_tracking_number', '_ywot_tracking_code', '_wc_shipment_tracking_number', '_cn_number', 'cn_number', '_tracking_id' );
	const URL_KEYS     = array( '_tracking_url', 'tracking_url', '_tracking_link', 'tracking_link', '_postex_tracking_url', 'postex_tracking_url', '_aftership_tracking_url' );
	const COURIER_KEYS = array( '_courier', 'courier', '_courier_name', 'courier_name', '_dvs_courier_list', 'dvs_courier_list', '_tracking_provider', 'tracking_provider', '_postex_courier', 'postex_courier', '_ywot_carrier_name' );
	const STATUS_KEYS  = array( '_dvs_courier_check', 'dvs_courier_check', '_shipment_status', 'shipment_status', '_tracking_status', 'tracking_status', '_postex_status', 'postex_status' );

	/** Built-in tracking pages by courier name. */
	const PATTERNS = array(
		'postex' => 'https://postex.pk/tracking?cn=%TRACKING_NUMBER%',
	);

	public static function init() {
		add_action( 'woocommerce_order_note_added', array( __CLASS__, 'on_note' ), 20, 2 );
		add_action( 'woocommerce_update_order', array( __CLASS__, 'on_order_saved' ), 20, 1 );
		add_action( 'added_post_meta', array( __CLASS__, 'on_post_meta' ), 20, 3 );
		add_action( 'updated_post_meta', array( __CLASS__, 'on_post_meta' ), 20, 3 );
		add_action( 'rcwc_tracking_check', array( __CLASS__, 'check' ), 10, 1 );
	}

	/** Store settings (Settings → Courier tracking). */
	public static function settings() {
		$s = RCWC_Settings::get();
		$t = isset( $s['tracking'] ) && is_array( $s['tracking'] ) ? $s['tracking'] : array();
		return array(
			'number_meta_key'  => isset( $t['number_meta_key'] ) ? trim( (string) $t['number_meta_key'] ) : '',
			'url_meta_key'     => isset( $t['url_meta_key'] ) ? trim( (string) $t['url_meta_key'] ) : '',
			'courier_meta_key' => isset( $t['courier_meta_key'] ) ? trim( (string) $t['courier_meta_key'] ) : '',
			'url_pattern'      => isset( $t['url_pattern'] ) ? trim( (string) $t['url_pattern'] ) : '',
		);
	}

	/** array( number, url, courier, status ), each '' when not found. */
	public static function data( WC_Order $order ) {
		$id = (int) $order->get_id();
		if ( $id && isset( self::$cache[ $id ] ) ) {
			return self::$cache[ $id ];
		}
		$d = array( 'number' => '', 'url' => '', 'courier' => '', 'status' => '' );
		$d = self::merge( $d, self::from_settings( $order ) );
		$d = self::merge( $d, self::from_shipment_tracking( $order ) );
		$d = self::merge( $d, self::from_meta( $order ) );
		if ( '' === $d['number'] && $id ) {
			$d = self::merge( $d, self::from_notes( $order ) );
		}
		if ( '' === $d['url'] && '' !== $d['number'] ) {
			$d['url'] = self::build_url( $d['number'], $d['courier'] );
		}
		$d = array_map(
			function ( $v ) {
				return trim( wp_strip_all_tags( (string) $v ) );
			},
			$d
		);
		if ( '' !== $d['url'] && ! wp_http_validate_url( $d['url'] ) ) {
			$d['url'] = '';
		}
		if ( $id ) {
			self::$cache[ $id ] = $d;
		}
		return $d;
	}

	public static function forget( $order_id ) {
		unset( self::$cache[ (int) $order_id ] );
	}

	/** Where the number came from, for the settings preview. */
	public static function describe_source( WC_Order $order ) {
		$s = self::settings();
		if ( '' !== $s['number_meta_key'] && '' !== self::meta( $order, $s['number_meta_key'] ) ) {
			return sprintf( /* translators: %s: meta key */ __( 'your field %s', 'robo-call-pakistan' ), $s['number_meta_key'] );
		}
		if ( '' !== ( self::from_shipment_tracking( $order )['number'] ?? '' ) ) {
			return __( 'Shipment Tracking', 'robo-call-pakistan' );
		}
		foreach ( self::NUMBER_KEYS as $k ) {
			if ( '' !== self::meta( $order, $k ) ) {
				return sprintf( /* translators: %s: meta key */ __( 'order field %s', 'robo-call-pakistan' ), $k );
			}
		}
		return '' !== ( self::from_notes( $order )['number'] ?? '' ) ? __( 'order note', 'robo-call-pakistan' ) : '';
	}

	// ------------------------------------------------------------------ sources

	private static function from_settings( WC_Order $order ) {
		$s = self::settings();
		return array(
			'number'  => self::meta( $order, $s['number_meta_key'] ),
			'url'     => self::meta( $order, $s['url_meta_key'] ),
			'courier' => self::meta( $order, $s['courier_meta_key'] ),
		);
	}

	private static function from_shipment_tracking( WC_Order $order ) {
		$items = $order->get_meta( '_wc_shipment_tracking_items' );
		if ( empty( $items ) || ! is_array( $items ) ) {
			return array();
		}
		$item = end( $items );
		if ( ! is_array( $item ) ) {
			return array();
		}
		return array(
			'number'  => self::first( $item, array( 'tracking_number', 'tracking_id' ) ),
			'url'     => self::first( $item, array( 'custom_tracking_link', 'tracking_link', 'formatted_tracking_link' ) ),
			'courier' => self::first( $item, array( 'tracking_provider', 'custom_tracking_provider', 'provider_name' ) ),
			'status'  => self::first( $item, array( 'status', 'shipment_status', 'tracking_status' ) ),
		);
	}

	private static function from_meta( WC_Order $order ) {
		$courier = '';
		foreach ( array( '_postex_tracking_number', 'postex_tracking_number', '_postex_cn', 'postex_cn' ) as $k ) {
			if ( '' !== self::meta( $order, $k ) ) {
				$courier = 'PostEx'; // the field itself says which courier booked it
				break;
			}
		}
		$named = self::first_meta( $order, self::COURIER_KEYS );
		return array(
			'number'  => self::first_meta( $order, self::NUMBER_KEYS ),
			'courier' => '' !== $named ? $named : $courier,
			'url'     => self::first_meta( $order, self::URL_KEYS ),
			'status'  => self::first_meta( $order, self::STATUS_KEYS ),
		);
	}

	private static function from_notes( WC_Order $order ) {
		if ( ! function_exists( 'wc_get_order_notes' ) || ! $order->get_id() ) {
			return array();
		}
		$notes = wc_get_order_notes(
			array(
				'order_id' => $order->get_id(),
				'limit'    => 20,
				'orderby'  => 'date_created',
				'order'    => 'DESC',
			)
		);
		foreach ( (array) $notes as $note ) {
			$c = isset( $note->content ) ? wp_strip_all_tags( (string) $note->content ) : '';
			$m = self::parse_note( $c );
			if ( $m ) {
				return $m;
			}
		}
		return array();
	}

	/** Tracking from a note's text, or null. Ignores this plugin's own notes. */
	public static function parse_note( $text ) {
		$text = (string) $text;
		if ( '' === $text || 0 === strpos( $text, 'Robo Call' ) ) {
			return null;
		}
		if ( preg_match( '/booked\s+at\s+postex\s+with\s+tracking\s*#\s*([A-Za-z0-9\-]+)/i', $text, $m ) ) {
			return array( 'number' => $m[1], 'courier' => 'PostEx', 'status' => 'Booked' );
		}
		if ( preg_match( '/tracking\s*#\s*([A-Za-z0-9\-]{4,})/i', $text, $m ) ) {
			return array( 'number' => $m[1] );
		}
		return null;
	}

	private static function build_url( $number, $courier ) {
		$s = self::settings();
		if ( '' !== $s['url_pattern'] ) {
			return self::fill_url( $s['url_pattern'], $number, $courier );
		}
		$ck = sanitize_key( $courier );
		foreach ( self::PATTERNS as $needle => $pattern ) {
			if ( '' !== $ck && false !== strpos( $ck, $needle ) ) {
				return self::fill_url( $pattern, $number, $courier );
			}
		}
		return '';
	}

	private static function fill_url( $pattern, $number, $courier ) {
		return str_replace(
			array( '%TRACKING%', '%TRACKING_NUMBER%', '%COURIER%', '{{tracking}}', '{{tracking_number}}' ),
			array( rawurlencode( (string) $number ), rawurlencode( (string) $number ), rawurlencode( (string) $courier ), rawurlencode( (string) $number ), rawurlencode( (string) $number ) ),
			(string) $pattern
		);
	}

	private static function merge( array $base, array $next ) {
		foreach ( array( 'number', 'url', 'courier', 'status' ) as $k ) {
			if ( '' === (string) $base[ $k ] && ! empty( $next[ $k ] ) && is_scalar( $next[ $k ] ) ) {
				$base[ $k ] = (string) $next[ $k ];
			}
		}
		return $base;
	}

	private static function first_meta( WC_Order $order, array $keys ) {
		foreach ( $keys as $k ) {
			$v = self::meta( $order, $k );
			if ( '' !== $v ) {
				return $v;
			}
		}
		return '';
	}

	private static function meta( WC_Order $order, $key ) {
		if ( '' === (string) $key ) {
			return '';
		}
		$v = $order->get_meta( $key, true );
		return ( is_scalar( $v ) ) ? trim( (string) $v ) : '';
	}

	private static function first( array $item, array $keys ) {
		foreach ( $keys as $k ) {
			if ( ! empty( $item[ $k ] ) && is_scalar( $item[ $k ] ) ) {
				return trim( (string) $item[ $k ] );
			}
		}
		return '';
	}

	// ------------------------------------------------------------------ "Tracking number added" trigger

	/** Any enabled automation listening for tracking? (keeps the hooks free when nobody uses it) */
	public static function has_rules() {
		foreach ( RCWC_Settings::rules() as $r ) {
			if ( ! empty( $r['enabled'] ) && 'tracking' === $r['trigger'] ) {
				return true;
			}
		}
		return false;
	}

	public static function on_note( $note_id, $order ) {
		if ( ! $order instanceof WC_Order || ! self::has_rules() ) {
			return;
		}
		$c = get_comment( $note_id );
		if ( $c && self::parse_note( wp_strip_all_tags( (string) $c->comment_content ) ) ) {
			self::queue( $order->get_id() );
		}
	}

	public static function on_order_saved( $order_id ) {
		if ( self::has_rules() ) {
			self::queue( $order_id );
		}
	}

	public static function on_post_meta( $meta_id, $object_id, $meta_key ) {
		$keys = array_merge( self::NUMBER_KEYS, array( '_wc_shipment_tracking_items' ) );
		$s    = self::settings();
		if ( '' !== $s['number_meta_key'] ) {
			$keys[] = $s['number_meta_key'];
		}
		if ( in_array( $meta_key, $keys, true ) && 'shop_order' === get_post_type( $object_id ) && self::has_rules() ) {
			self::queue( $object_id );
		}
	}

	private static function queue( $order_id ) {
		$order_id = absint( $order_id );
		if ( ! $order_id || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->get_meta( self::SEEN ) ) {
			return; // already handled for this order
		}
		if ( ! as_has_scheduled_action( 'rcwc_tracking_check', array( $order_id ), RCWC_Automations::GROUP ) ) {
			as_enqueue_async_action( 'rcwc_tracking_check', array( $order_id ), RCWC_Automations::GROUP );
		}
	}

	/** Background: if tracking appeared for the first time, start the "Tracking number added" automations (once per order). */
	public static function check( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || in_array( $order->get_status(), array( 'checkout-draft', 'auto-draft', 'draft', 'trash', 'cancelled', 'refunded', 'failed' ), true ) ) {
			return;
		}
		self::forget( $order_id );
		$d = self::data( $order );
		if ( '' === $d['number'] || $order->get_meta( self::SEEN ) ) {
			return;
		}
		$order->update_meta_data( self::SEEN, $d['number'] );
		$order->save_meta_data();
		foreach ( RCWC_Settings::rules() as $rule ) {
			if ( ! empty( $rule['enabled'] ) && 'tracking' === $rule['trigger'] ) {
				RCWC_Automations::schedule( $order->get_id(), $rule, 'tracking' );
			}
		}
	}
}
