<?php
/**
 * Order helpers: Pakistani phone normalisation, order values for voice variables and SMS placeholders.
 *
 * @package RoboCallWooCommerce
 */

defined( 'ABSPATH' ) || exit;

class RCWC_Orders {

	/**
	 * Normalise a Pakistani mobile number to 923XXXXXXXXX. Returns '' when it is not a valid mobile number.
	 * Accepts 03001234567, 3001234567, +92 300 1234567, 0092-300-1234567, 923001234567.
	 */
	public static function normalize_phone( $raw ) {
		$d = preg_replace( '/\D+/', '', (string) $raw );
		if ( '' === $d ) {
			return '';
		}
		if ( 0 === strpos( $d, '0092' ) ) {
			$d = substr( $d, 2 );
		}
		if ( 12 === strlen( $d ) && 0 === strpos( $d, '92' ) ) {
			$local = substr( $d, 2 );
		} elseif ( 11 === strlen( $d ) && 0 === strpos( $d, '0' ) ) {
			$local = substr( $d, 1 );
		} elseif ( 10 === strlen( $d ) ) {
			$local = $d;
		} else {
			return '';
		}
		return preg_match( '/^3[0-9]{9}$/', $local ) ? '92' . $local : '';
	}

	/** 923001234567 → 0300 1234567 for display. */
	public static function display_phone( $p ) {
		return ( 12 === strlen( (string) $p ) ) ? '0' . substr( $p, 2, 3 ) . ' ' . substr( $p, 5 ) : (string) $p;
	}

	/** Best phone on the order: billing, then shipping. */
	public static function order_phone( WC_Order $order ) {
		$p = self::normalize_phone( $order->get_billing_phone() );
		if ( '' === $p && method_exists( $order, 'get_shipping_phone' ) ) {
			$p = self::normalize_phone( $order->get_shipping_phone() );
		}
		return $p;
	}

	public static function is_cod( WC_Order $order ) {
		return 'cod' === $order->get_payment_method();
	}

	/** Sources a variable or placeholder can be filled from. */
	public static function sources() {
		return array(
			'order_number'   => __( 'Order number', 'robo-call-pakistan' ),
			'order_total'    => __( 'Order total (amount)', 'robo-call-pakistan' ),
			'first_name'     => __( 'Customer first name', 'robo-call-pakistan' ),
			'full_name'      => __( 'Customer full name', 'robo-call-pakistan' ),
			'store_name'     => __( 'Store name', 'robo-call-pakistan' ),
			'city'           => __( 'City', 'robo-call-pakistan' ),
			'address'        => __( 'Delivery address', 'robo-call-pakistan' ),
			'items_count'    => __( 'Number of items', 'robo-call-pakistan' ),
			'first_item'     => __( 'First product name', 'robo-call-pakistan' ),
			'payment_method' => __( 'Payment method', 'robo-call-pakistan' ),
			'status'         => __( 'Order status', 'robo-call-pakistan' ),
			'tracking'       => __( 'Tracking number (courier)', 'robo-call-pakistan' ),
			'tracking_url'   => __( 'Tracking link (courier)', 'robo-call-pakistan' ),
			'courier'        => __( 'Courier name', 'robo-call-pakistan' ),
			'shipment_status'=> __( 'Shipment status (courier)', 'robo-call-pakistan' ),
			'order_date'     => __( 'Order date', 'robo-call-pakistan' ),
			'phone'          => __( 'Customer phone', 'robo-call-pakistan' ),
			'text'           => __( 'Fixed text…', 'robo-call-pakistan' ),
			'meta'           => __( 'Order meta field…', 'robo-call-pakistan' ),
		);
	}

	/** Placeholders customers can use in SMS text: {{name}} → source. */
	public static function placeholders() {
		return array(
			'name'           => 'first_name',
			'first_name'     => 'first_name',
			'full_name'      => 'full_name',
			'customer_name'  => 'full_name',
			'order_id'       => 'order_number',
			'order_number'   => 'order_number',
			'order_no'       => 'order_number',
			'amount'         => 'order_total',
			'total'          => 'order_total',
			'order_total'    => 'order_total',
			'store_name'     => 'store_name',
			'store'          => 'store_name',
			'brand'          => 'store_name',
			'city'           => 'city',
			'address'        => 'address',
			'items'          => 'items_count',
			'items_count'    => 'items_count',
			'product'        => 'first_item',
			'payment_method' => 'payment_method',
			'status'         => 'status',
			'tracking'       => 'tracking',
			'tracking_id'    => 'tracking',
			'tracking_number'=> 'tracking',
			'cn'             => 'tracking',
			'tracking_url'   => 'tracking_url',
			'tracking_link'  => 'tracking_url',
			'courier'        => 'courier',
			'courier_name'   => 'courier',
			'shipment_status'=> 'shipment_status',
			'order_date'     => 'order_date',
			'date'           => 'order_date',
			'phone'          => 'phone',
		);
	}

	/** Guess the source for a voice variable or placeholder from its name/slot. */
	public static function guess_source( $name, $slot = '' ) {
		$n = strtolower( preg_replace( '/[^a-z0-9_]/i', '_', (string) $name ) );
		$map = self::placeholders();
		if ( isset( $map[ $n ] ) ) {
			return $map[ $n ];
		}
		if ( false !== strpos( $n, 'amount' ) || false !== strpos( $n, 'total' ) || false !== strpos( $n, 'price' ) || 'amount' === $slot ) {
			return 'order_total';
		}
		if ( false !== strpos( $n, 'order' ) ) {
			return 'order_number';
		}
		if ( false !== strpos( $n, 'store' ) || false !== strpos( $n, 'brand' ) || false !== strpos( $n, 'shop' ) || 'text1' === $slot ) {
			return 'store_name';
		}
		if ( false !== strpos( $n, 'name' ) ) {
			return 'first_name';
		}
		if ( false !== strpos( $n, 'city' ) ) {
			return 'city';
		}
		if ( false !== strpos( $n, 'track' ) && ( false !== strpos( $n, 'url' ) || false !== strpos( $n, 'link' ) ) ) {
			return 'tracking_url';
		}
		if ( false !== strpos( $n, 'track' ) ) {
			return 'tracking';
		}
		if ( false !== strpos( $n, 'courier' ) ) {
			return 'courier';
		}
		if ( 'text2' === $slot ) {
			return 'order_number';
		}
		return '';
	}

	public static function store_name() {
		$s = RCWC_Settings::get();
		$n = trim( (string) ( isset( $s['store_name'] ) ? $s['store_name'] : '' ) );
		return '' !== $n ? $n : wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	}

	/**
	 * Value of a source for an order.
	 *
	 * @param array|string $spec Either 'order_total' or array( 'source' => 'meta', 'value' => '_tracking' ).
	 */
	public static function value( WC_Order $order, $spec ) {
		$source = is_array( $spec ) ? ( isset( $spec['source'] ) ? $spec['source'] : '' ) : (string) $spec;
		$extra  = is_array( $spec ) && isset( $spec['value'] ) ? (string) $spec['value'] : '';
		switch ( $source ) {
			case 'order_number':
				return (string) $order->get_order_number();
			case 'order_total':
				// voice systems read whole rupees; keep decimals only when they exist
				$t = (float) $order->get_total();
				return ( floor( $t ) == $t ) ? (string) (int) $t : number_format( $t, 2, '.', '' ); // phpcs:ignore Universal.Operators.StrictComparisons
			case 'first_name':
				$n = $order->get_billing_first_name() ? $order->get_billing_first_name() : $order->get_shipping_first_name();
				return self::clip( $n );
			case 'full_name':
				return self::clip( trim( $order->get_formatted_billing_full_name() ) ? $order->get_formatted_billing_full_name() : $order->get_formatted_shipping_full_name() );
			case 'store_name':
				return self::clip( self::store_name() );
			case 'city':
				return self::clip( $order->get_shipping_city() ? $order->get_shipping_city() : $order->get_billing_city() );
			case 'address':
				return self::clip( self::address_line( $order ), 100 );
			case 'items_count':
				return (string) $order->get_item_count();
			case 'first_item':
				foreach ( $order->get_items() as $item ) {
					return self::clip( $item->get_name(), 60 );
				}
				return '';
			case 'payment_method':
				return self::clip( $order->get_payment_method_title() );
			case 'status':
				return self::clip( wc_get_order_status_name( $order->get_status() ) );
			case 'tracking':
				return self::clip( RCWC_Tracking::data( $order )['number'], 60 );
			case 'tracking_url':
				return self::clip( RCWC_Tracking::data( $order )['url'], 200 );
			case 'courier':
				return self::clip( RCWC_Tracking::data( $order )['courier'], 60 );
			case 'shipment_status':
				return self::clip( RCWC_Tracking::data( $order )['status'], 60 );
			case 'order_date':
				$d = $order->get_date_created();
				return $d ? $d->date_i18n( 'j M Y' ) : '';
			case 'phone':
				return self::display_phone( self::order_phone( $order ) );
			case 'text':
				return self::clip( $extra );
			case 'meta':
				$v = '' !== $extra ? $order->get_meta( $extra ) : '';
				return is_scalar( $v ) ? self::clip( $v ) : '';
		}
		return '';
	}

	public static function address_line( WC_Order $order ) {
		$use_shipping = (bool) $order->get_shipping_address_1();
		$parts        = $use_shipping
			? array( $order->get_shipping_address_1(), $order->get_shipping_address_2() )
			: array( $order->get_billing_address_1(), $order->get_billing_address_2() );
		return trim( implode( ', ', array_filter( array_map( 'trim', $parts ) ) ) );
	}

	/** Fill {{placeholders}} in a text from an order. Unknown placeholders are left empty. */
	public static function render( $text, WC_Order $order ) {
		$map = self::placeholders();
		return preg_replace_callback(
			'/{{\s*([a-zA-Z0-9_.]+)\s*}}/',
			function ( $m ) use ( $order, $map ) {
				$k = strtolower( $m[1] );
				if ( 0 === strpos( $k, 'meta.' ) ) {
					return self::value( $order, array( 'source' => 'meta', 'value' => substr( $m[1], 5 ) ) );
				}
				return isset( $map[ $k ] ) ? self::value( $order, $map[ $k ] ) : '';
			},
			(string) $text
		);
	}

	/** Placeholders that need courier tracking on the order. */
	public static function tracking_placeholders() {
		return array( 'tracking', 'tracking_id', 'tracking_number', 'cn', 'tracking_url', 'tracking_link' );
	}

	/** Does this text use a tracking number or link? */
	public static function uses_tracking( $text ) {
		preg_match_all( '/{{\s*([a-zA-Z0-9_]+)\s*}}/', (string) $text, $m );
		return (bool) array_intersect( array_map( 'strtolower', $m[1] ), self::tracking_placeholders() );
	}

	/** Values for every placeholder in a text (sent to the platform with an approved template). */
	public static function placeholder_values( $text, WC_Order $order ) {
		preg_match_all( '/{{\s*([a-zA-Z0-9_.]+)\s*}}/', (string) $text, $m );
		$out = array();
		foreach ( array_unique( $m[1] ) as $name ) {
			$out[ $name ] = self::render( '{{' . $name . '}}', $order );
		}
		return $out;
	}

	private static function clip( $v, $len = 100 ) {
		$v = trim( wp_strip_all_tags( (string) $v ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $v, 0, $len ) : substr( $v, 0, $len );
	}

	/** Order statuses including custom ones, without the wc- prefix: array( 'processing' => 'Processing', … ). */
	public static function statuses() {
		$out = array();
		foreach ( wc_get_order_statuses() as $k => $label ) {
			$out[ 0 === strpos( $k, 'wc-' ) ? substr( $k, 3 ) : $k ] = $label;
		}
		return $out;
	}

	/** Order edit link that works with HPOS and posts storage. */
	public static function edit_url( $order_id ) {
		$order = wc_get_order( $order_id );
		return $order ? $order->get_edit_order_url() : '';
	}
}
