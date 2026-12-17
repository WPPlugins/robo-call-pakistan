<?php
/**
 * Order checks for cash-on-delivery stores: address quality (rules + optional AI), duplicate orders, the customer's
 * past cancellations and high-value COD. Produces a risk score (0–100) shown on the order and in the orders list.
 * Only the address, city and total go to the AI check; never the name, phone or email.
 *
 * @package RoboCallWooCommerce
 */

defined( 'ABSPATH' ) || exit;

class RCWC_Intel {

	const BAD_ORDER_STATUSES = array( 'cancelled', 'failed', 'refunded' );

	public static function init() {
		add_action( 'admin_post_rcwc_recheck', array( __CLASS__, 'recheck' ) );
	}

	public static function flag_labels() {
		return array(
			'invalid_phone'      => __( 'Phone is not a valid Pakistani mobile number', 'robo-call-pakistan' ),
			'short_address'      => __( 'Address is very short', 'robo-call-pakistan' ),
			'no_house_number'    => __( 'No house / street number in the address', 'robo-call-pakistan' ),
			'test_text'          => __( 'Address or name looks like test or fake text', 'robo-call-pakistan' ),
			'no_city'            => __( 'City is missing', 'robo-call-pakistan' ),
			'duplicate'          => __( 'Same phone placed another order recently', 'robo-call-pakistan' ),
			'past_cancellations' => __( 'This customer cancelled or refused orders before', 'robo-call-pakistan' ),
			'high_value_cod'     => __( 'High-value cash on delivery order', 'robo-call-pakistan' ),
			'ai_incomplete'      => __( 'AI: address looks incomplete for delivery', 'robo-call-pakistan' ),
			'ai_review'          => __( 'AI: address needs a review', 'robo-call-pakistan' ),
		);
	}

	/**
	 * Score an order and save the result on it.
	 *
	 * @param WC_Order $order
	 * @param bool     $force Re-run even when checks are off (manual "Check again").
	 */
	public static function check_order( WC_Order $order, $force = false ) {
		$cfg = RCWC_Settings::get();
		$cfg = $cfg['intel'];
		if ( empty( $cfg['enabled'] ) && ! $force ) {
			return null;
		}
		$flags = array();
		$score = 0;
		$add   = function ( $code, $points ) use ( &$flags, &$score ) {
			$flags[] = $code;
			$score  += $points;
		};

		$phone = RCWC_Orders::order_phone( $order );
		if ( '' === $phone ) {
			$add( 'invalid_phone', 30 );
		}
		$address = RCWC_Orders::address_line( $order );
		$city    = $order->get_shipping_city() ? $order->get_shipping_city() : $order->get_billing_city();
		$name    = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		$plain   = function_exists( 'mb_strlen' ) ? mb_strlen( $address ) : strlen( $address );
		$address_flagged = false;
		if ( $plain < 12 ) {
			$add( 'short_address', 20 );
			$address_flagged = true;
		}
		if ( ! preg_match( '/\d/', $address ) && ! preg_match( '/\b(house|plot|flat|street|st\.?|road|block|sector|phase|mohallah|gali|apartment|near)\b/i', $address ) ) {
			$add( 'no_house_number', 10 );
			$address_flagged = true;
		}
		if ( preg_match( '/\b(test|testing|fake|asdf+|qwerty|abc|xyz|dummy|sample|n\/a)\b/i', $address . ' ' . $name ) || preg_match( '/(.)\1{4,}/u', $address ) ) {
			$add( 'test_text', 30 );
			$address_flagged = true;
		}
		if ( '' === trim( (string) $city ) ) {
			$add( 'no_city', 15 );
			$address_flagged = true;
		}

		// duplicates and history by phone
		$dups    = array();
		$history = array( 'bad' => 0, 'good' => 0 );
		if ( '' !== $phone ) {
			$ids   = self::orders_by_phone( $phone, $order->get_id() );
			$since = time() - max( 1, (int) $cfg['duplicate_hours'] ) * HOUR_IN_SECONDS;
			foreach ( $ids as $id ) {
				$o = wc_get_order( $id );
				if ( ! $o ) {
					continue;
				}
				$created = $o->get_date_created() ? $o->get_date_created()->getTimestamp() : 0;
				if ( $created >= $since && ! in_array( $o->get_status(), array_merge( self::BAD_ORDER_STATUSES, array( 'trash', 'checkout-draft' ) ), true ) ) {
					$dups[] = $id;
				}
				if ( in_array( $o->get_status(), self::BAD_ORDER_STATUSES, true ) ) {
					++$history['bad'];
				} elseif ( 'completed' === $o->get_status() ) {
					++$history['good'];
				}
			}
			if ( $dups ) {
				$add( 'duplicate', 25 );
			}
			if ( ! empty( $cfg['history_check'] ) && $history['bad'] > 0 ) {
				$add( 'past_cancellations', min( 30, 15 * $history['bad'] ) );
			}
			if ( $history['good'] > 0 ) {
				$score -= min( 20, 10 * $history['good'] ); // returning customers who accepted deliveries
			}
		}
		if ( RCWC_Orders::is_cod( $order ) && (float) $cfg['cod_high_value'] > 0 && (float) $order->get_total() >= (float) $cfg['cod_high_value'] ) {
			$add( 'high_value_cod', 15 );
		}

		// AI address check (off | only when the rules flagged the address | every order)
		$ai   = null;
		$mode = isset( $cfg['ai_mode'] ) ? $cfg['ai_mode'] : 'flagged';
		if ( '' !== $address && RCWC_Settings::is_connected() && ( 'all' === $mode || ( 'flagged' === $mode && $address_flagged ) || ( $force && 'off' !== $mode ) ) ) {
			$ai = self::ai_check( $order, $address, $city );
			if ( $ai && empty( $ai['error'] ) ) {
				if ( 'incomplete' === $ai['verdict'] ) {
					$add( 'ai_incomplete', 25 );
				} elseif ( 'review' === $ai['verdict'] ) {
					$add( 'ai_review', 10 );
				} elseif ( 'ok' === $ai['verdict'] && $address_flagged ) {
					$score -= 10; // the AI is satisfied with an address the simple rules were unsure about
				}
			}
		}

		$score  = max( 0, min( 100, $score ) );
		$level  = $score >= 50 ? 'high' : ( $score >= 25 ? 'medium' : 'low' );
		$result = array(
			'score'      => $score,
			'level'      => $level,
			'flags'      => array_values( array_unique( $flags ) ),
			'duplicates' => array_slice( $dups, 0, 10 ),
			'history'    => $history,
			'ai'         => $ai,
			'checked_at' => time(),
		);
		$order->update_meta_data( '_rcwc_intel', $result );
		$order->update_meta_data( '_rcwc_risk', $level );
		if ( '' !== $phone ) {
			$order->update_meta_data( '_rcwc_phone', $phone );
		}
		$order->save_meta_data();

		if ( 'low' !== $level ) {
			$labels = self::flag_labels();
			$why    = array();
			foreach ( $result['flags'] as $f ) {
				$why[] = isset( $labels[ $f ] ) ? $labels[ $f ] : $f;
			}
			/* translators: 1: level 2: score 3: reasons */
			$order->add_order_note( sprintf( __( 'Robo Call order check: %1$s risk (%2$d/100). %3$s', 'robo-call-pakistan' ), ucfirst( $level ), $score, implode( '; ', $why ) . '.' ) );
		}
		if ( 'high' === $level && ! empty( $cfg['hold_high_risk'] ) && ! $force && in_array( $order->get_status(), array( 'processing', 'pending' ), true ) ) {
			$order->update_status( 'on-hold', __( 'Robo Call: put on hold for review because the order check found a high risk.', 'robo-call-pakistan' ) );
		}
		return $result;
	}

	/** Earlier orders with the same phone (any format), newest first. */
	private static function orders_by_phone( $phone, $exclude ) {
		$local   = '0' . substr( $phone, 2 );
		$formats = array( $phone, $local, '+' . $phone, substr( $local, 0, 4 ) . '-' . substr( $local, 4 ), substr( $local, 0, 4 ) . ' ' . substr( $local, 4 ) );
		$ids     = wc_get_orders(
			array(
				'limit'      => 31,
				'return'     => 'ids',
				'meta_key'   => '_rcwc_phone', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => $phone, // phpcs:ignore WordPress.DB.SlowDBQuery
				'orderby'    => 'date',
				'order'      => 'DESC',
				'status'     => array_keys( wc_get_order_statuses() ),
			)
		);
		foreach ( $formats as $f ) {
			$ids = array_merge(
				$ids,
				wc_get_orders(
					array(
						'limit'         => 31,
						'return'        => 'ids',
						'billing_phone' => $f,
						'status'        => array_keys( wc_get_order_statuses() ),
					)
				)
			);
		}
		$ids = array_values( array_diff( array_unique( array_map( 'intval', $ids ) ), array( (int) $exclude ) ) ); // the order being checked is not its own history
		rsort( $ids );
		return array_slice( $ids, 0, 40 );
	}

	private static function ai_check( WC_Order $order, $address, $city ) {
		$b = RCWC_API::bootstrap();
		if ( $b && isset( $b['ai']['order_check'] ) && ! $b['ai']['order_check'] ) {
			return array( 'error' => __( 'AI order check is not enabled on the platform yet.', 'robo-call-pakistan' ) );
		}
		$r = RCWC_API::post(
			'/ai/order-check',
			array(
				'address'  => mb_substr( $address, 0, 300 ),
				'city'     => mb_substr( (string) $city, 0, 80 ),
				'state'    => mb_substr( (string) ( $order->get_shipping_state() ? $order->get_shipping_state() : $order->get_billing_state() ), 0, 80 ),
				'postcode' => mb_substr( (string) ( $order->get_shipping_postcode() ? $order->get_shipping_postcode() : $order->get_billing_postcode() ), 0, 20 ),
				'total'    => (float) $order->get_total(),
			)
		);
		if ( ! $r['ok'] ) {
			return array( 'error' => $r['error'] ? $r['error'] : 'HTTP ' . $r['status'] );
		}
		$d = $r['data'];
		return array(
			'score'          => isset( $d['score'] ) ? (int) $d['score'] : null,
			'verdict'        => isset( $d['verdict'] ) ? sanitize_key( $d['verdict'] ) : 'review',
			'issues'         => array_map( 'sanitize_text_field', array_slice( (array) ( isset( $d['issues'] ) ? $d['issues'] : array() ), 0, 5 ) ),
			'suggested_city' => isset( $d['suggested_city'] ) ? sanitize_text_field( (string) $d['suggested_city'] ) : '',
			'normalized'     => isset( $d['normalized'] ) ? sanitize_text_field( (string) $d['normalized'] ) : '',
		);
	}

	public static function result( WC_Order $order ) {
		$r = $order->get_meta( '_rcwc_intel' );
		return is_array( $r ) ? $r : null;
	}

	public static function recheck() {
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'robo-call-pakistan' ) );
		}
		check_admin_referer( 'rcwc_recheck' );
		$order = wc_get_order( isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0 );
		if ( $order ) {
			self::check_order( $order, true );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/** Flagged orders (medium/high) for the Order checks page. */
	public static function flagged( $limit = 50, $level = '' ) {
		return wc_get_orders(
			array(
				'limit'        => $limit,
				'orderby'      => 'date',
				'order'        => 'DESC',
				'meta_key'     => '_rcwc_risk', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'   => $level ? array( $level ) : array( 'medium', 'high' ), // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_compare' => 'IN',
				'status'       => array_keys( wc_get_order_statuses() ),
			)
		);
	}
}
