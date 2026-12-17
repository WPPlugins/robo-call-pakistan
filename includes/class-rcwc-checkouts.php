<?php
/**
 * Incomplete checkouts: when enabled, the checkout page saves the phone/email a shopper typed (with the cart),
 * marks it abandoned if no order follows, and lets the store call or SMS them to finish the order.
 * Off by default; rows are deleted after 30 days.
 *
 * @package RoboCallWooCommerce
 */

defined( 'ABSPATH' ) || exit;

class RCWC_Checkouts {

	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_ajax_rcwc_capture', array( __CLASS__, 'capture' ) );
		add_action( 'wp_ajax_nopriv_rcwc_capture', array( __CLASS__, 'capture' ) );
		add_action( 'rcwc_checkouts_sweep', array( __CLASS__, 'sweep' ) );
		add_action( 'admin_post_rcwc_recover', array( __CLASS__, 'admin_recover' ) );
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'rcwc_checkouts';
	}

	private static function cfg() {
		$s = RCWC_Settings::get();
		return array_merge(
			array(
				'enabled'         => false,
				'abandon_minutes' => 30,
				'auto_recover'    => false,
				'channel'         => 'sms',
				'voice_id'        => 0,
				'mask'            => '',
				'body'            => '',
			),
			(array) $s['checkouts']
		);
	}

	public static function enqueue() {
		$c = self::cfg();
		if ( empty( $c['enabled'] ) || ! function_exists( 'is_checkout' ) || ! is_checkout() || is_order_received_page() ) {
			return;
		}
		wp_enqueue_script( 'rcwc-checkout', RCWC_URL . 'assets/checkout.js', array(), RCWC_VERSION, true );
		wp_localize_script(
			'rcwc-checkout',
			'RCWC_CHECKOUT',
			array(
				'ajax'  => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'rcwc_capture' ),
			)
		);
	}

	public static function capture() {
		$c = self::cfg();
		if ( empty( $c['enabled'] ) || ! check_ajax_referer( 'rcwc_capture', 'nonce', false ) ) {
			wp_send_json_error( null, 403 );
		}
		$ip   = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$rate = 'rcwc_cap_' . md5( $ip );
		$n    = (int) get_transient( $rate );
		if ( $n > 40 ) {
			wp_send_json_error( null, 429 );
		}
		set_transient( $rate, $n + 1, 10 * MINUTE_IN_SECONDS );
		if ( ! function_exists( 'WC' ) || ! WC()->session || ! WC()->cart || WC()->cart->is_empty() ) {
			wp_send_json_success( array( 'skipped' => 'empty_cart' ) );
		}
		$phone = RCWC_Orders::normalize_phone( isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '' );
		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		if ( '' === $phone && ! is_email( $email ) ) {
			wp_send_json_success( array( 'skipped' => 'no_contact' ) );
		}
		if ( ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}
		$key   = substr( (string) WC()->session->get_customer_id(), 0, 64 );
		$items = array();
		foreach ( WC()->cart->get_cart() as $line ) {
			if ( isset( $line['data'] ) && is_object( $line['data'] ) ) {
				$items[] = array(
					'name' => mb_substr( $line['data']->get_name(), 0, 80 ),
					'qty'  => (int) $line['quantity'],
				);
			}
		}
		global $wpdb;
		$now = current_time( 'mysql', true );
		$row = array(
			'session_key' => $key,
			'phone'       => $phone ? $phone : null,
			'email'       => is_email( $email ) ? $email : null,
			'name'        => mb_substr( isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '', 0, 120 ),
			'city'        => mb_substr( isset( $_POST['city'] ) ? sanitize_text_field( wp_unslash( $_POST['city'] ) ) : '', 0, 80 ),
			'cart_total'  => (float) WC()->cart->get_total( 'edit' ),
			'items'       => wp_json_encode( array_slice( $items, 0, 20 ) ),
			'updated_at'  => $now,
		);
		$existing = $wpdb->get_row( $wpdb->prepare( 'SELECT id, status FROM ' . self::table() . ' WHERE session_key = %s', $key ), ARRAY_A ); // phpcs:ignore
		if ( $existing ) {
			if ( in_array( $existing['status'], array( 'converted' ), true ) ) {
				$row['status']       = 'open'; // a new cart after an order in the same session
				$row['order_id']     = null;
				$row['contacted_at'] = null;
				$row['created_at']   = $now;
			} elseif ( 'abandoned' === $existing['status'] || 'contacted' === $existing['status'] ) {
				// came back and is typing again: keep the row, it is still not an order
			}
			$wpdb->update( self::table(), $row, array( 'id' => $existing['id'] ) ); // phpcs:ignore
		} else {
			$row['status']     = 'open';
			$row['created_at'] = $now;
			$wpdb->insert( self::table(), $row ); // phpcs:ignore
		}
		wp_send_json_success( array( 'ok' => true ) );
	}

	/** An order was placed: close the matching checkout rows (same phone or email, last 7 days). */
	public static function mark_converted( WC_Order $order ) {
		global $wpdb;
		$phone = RCWC_Orders::order_phone( $order );
		$email = $order->get_billing_email();
		if ( '' === $phone && '' === $email ) {
			return;
		}
		$since = gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS );
		$wpdb->query( // phpcs:ignore
			$wpdb->prepare(
				'UPDATE ' . self::table() . " SET status = 'converted', order_id = %d, updated_at = %s WHERE status IN ('open','abandoned','contacted') AND created_at > %s AND ( (phone IS NOT NULL AND phone = %s) OR (email IS NOT NULL AND email = %s) )", // phpcs:ignore
				$order->get_id(),
				current_time( 'mysql', true ),
				$since,
				$phone ? $phone : '-',
				$email ? $email : '-'
			)
		);
	}

	/** Every 10 minutes: mark old open rows abandoned, optionally contact them once, delete rows older than 30 days. */
	public static function sweep() {
		global $wpdb;
		$c      = self::cfg();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 10, (int) $c['abandon_minutes'] ) * MINUTE_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET status = 'abandoned' WHERE status = 'open' AND updated_at < %s", $cutoff ) ); // phpcs:ignore
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE created_at < %s', gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) ); // phpcs:ignore
		if ( ! empty( $c['enabled'] ) && ! empty( $c['auto_recover'] ) && RCWC_Settings::is_connected() ) {
			$day  = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE status = 'abandoned' AND contacted_at IS NULL AND phone IS NOT NULL AND updated_at > %s ORDER BY id ASC LIMIT 20", $day ), ARRAY_A ); // phpcs:ignore
			foreach ( $rows as $row ) {
				self::recover( $row );
			}
		}
	}

	/** Values an unfinished checkout can provide, keyed by order source. */
	private static function fillable( array $vals ) {
		return array(
			'order_total' => $vals['amount'],
			'store_name'  => $vals['store_name'],
			'first_name'  => $vals['first_name'],
			'city'        => $vals['city'],
		);
	}

	/**
	 * Required voice variables a checkout can't fill (e.g. order number, tracking). Empty = the voice fits.
	 *
	 * @param array $voice Voice from the platform bootstrap.
	 * @return string[] Labels of the missing variables.
	 */
	public static function voice_gap( array $voice ) {
		$ok   = array( 'order_total', 'store_name', 'first_name', 'city' );
		$miss = array();
		foreach ( (array) ( isset( $voice['variables'] ) ? $voice['variables'] : array() ) as $v ) {
			if ( empty( $v['required'] ) ) {
				continue;
			}
			$src = RCWC_Orders::guess_source( $v['name'] . ' ' . ( isset( $v['label'] ) ? $v['label'] : '' ), isset( $v['slot'] ) ? $v['slot'] : '' );
			if ( ! in_array( $src, $ok, true ) ) {
				$miss[] = ! empty( $v['label'] ) ? $v['label'] : $v['name'];
			}
		}
		return $miss;
	}

	/**
	 * Contact one abandoned checkout with the configured call or SMS.
	 *
	 * @return array{ok:bool,error:string}
	 */
	public static function recover( array $row ) {
		global $wpdb;
		$c = self::cfg();
		if ( empty( $row['phone'] ) ) {
			return array( 'ok' => false, 'error' => __( 'No phone number.', 'robo-call-pakistan' ) );
		}
		$amount = (float) $row['cart_total'];
		$vals   = array(
			'name'       => (string) $row['name'],
			'first_name' => (string) strtok( (string) $row['name'], ' ' ),
			'amount'     => floor( $amount ) == $amount ? (string) (int) $amount : number_format( $amount, 2, '.', '' ), // phpcs:ignore Universal.Operators.StrictComparisons
			'total'      => (string) (int) $amount,
			'store_name' => RCWC_Orders::store_name(),
			'store'      => RCWC_Orders::store_name(),
			'city'       => (string) $row['city'],
			'checkout'   => wc_get_checkout_url(),
			'link'       => wc_get_checkout_url(),
		);
		$idem = 'wc:' . substr( md5( home_url() ), 0, 10 ) . ':checkout:' . $row['id'] . ':' . md5( (string) $row['created_at'] );
		if ( 'call' === $c['channel'] ) {
			if ( empty( $c['voice_id'] ) ) {
				return array( 'ok' => false, 'error' => __( 'Choose a voice for checkout reminders in Settings.', 'robo-call-pakistan' ) );
			}
			$voice = RCWC_Automations::voice( (int) $c['voice_id'] );
			if ( ! $voice ) {
				return array( 'ok' => false, 'error' => __( 'The checkout reminder voice is no longer available. Choose another one in Settings.', 'robo-call-pakistan' ) );
			}
			$gap = self::voice_gap( $voice );
			if ( $gap ) {
				/* translators: %s: variable labels, e.g. "Order number" */
				return array( 'ok' => false, 'error' => sprintf( __( 'This voice needs %s, which an unfinished checkout does not have. Choose a reminder voice without it in Settings.', 'robo-call-pakistan' ), implode( ', ', $gap ) ) );
			}
			$vars = array(
				'amount'     => $vals['amount'],
				'store_name' => $vals['store_name'],
				'name'       => $vals['first_name'],
			);
			$fill = self::fillable( $vals );
			foreach ( (array) $voice['variables'] as $v ) { // fill the voice's own variable names (e.g. "store", "customer_name")
				$src = RCWC_Orders::guess_source( $v['name'] . ' ' . ( isset( $v['label'] ) ? $v['label'] : '' ), isset( $v['slot'] ) ? $v['slot'] : '' );
				if ( isset( $fill[ $src ] ) && '' !== $fill[ $src ] ) {
					$vars[ $v['name'] ] = $fill[ $src ];
				}
			}
			$r = RCWC_API::post(
				'/calls',
				array(
					'voice_id'  => (int) $c['voice_id'],
					'number'    => $row['phone'],
					'reference' => 'checkout-' . $row['id'],
					'variables' => $vars,
				),
				$idem
			);
			$pid = $r['ok'] ? ( isset( $r['data']['call_id'] ) ? $r['data']['call_id'] : ( isset( $r['data']['id'] ) ? $r['data']['id'] : '' ) ) : '';
		} else {
			if ( empty( $c['mask'] ) || '' === trim( (string) $c['body'] ) ) {
				return array( 'ok' => false, 'error' => __( 'Choose a sender and write the reminder text in Settings.', 'robo-call-pakistan' ) );
			}
			$body = preg_replace_callback(
				'/{{\s*([a-zA-Z0-9_]+)\s*}}/',
				function ( $m ) use ( $vals ) {
					$k = strtolower( $m[1] );
					return isset( $vals[ $k ] ) ? $vals[ $k ] : '';
				},
				(string) $c['body']
			);
			$r   = RCWC_API::post(
				'/sms/marketing',
				array(
					'phone'              => $row['phone'],
					'mask'               => $c['mask'],
					'body'               => $body,
					'external_reference' => 'checkout-' . $row['id'],
				),
				$idem
			);
			$pid = $r['ok'] && isset( $r['data']['id'] ) ? $r['data']['id'] : '';
		}
		$channel = 'call' === $c['channel'] ? 'call' : 'sms';
		if ( ! $r['ok'] ) {
			RCWC_Log::add(
				array(
					'channel' => $channel,
					'source'  => 'checkout',
					'phone'   => $row['phone'],
					'status'  => 'failed',
					'error'   => mb_substr( (string) $r['error'], 0, 250 ),
				)
			);
			return array( 'ok' => false, 'error' => (string) $r['error'] );
		}
		if ( ! $pid || ! RCWC_Log::by_platform_id( $pid ) ) {
			RCWC_Log::add(
				array(
					'channel'     => $channel,
					'source'      => 'checkout',
					'phone'       => $row['phone'],
					'platform_id' => $pid ? $pid : null,
					'status'      => isset( $r['data']['status'] ) ? sanitize_key( $r['data']['status'] ) : 'queued',
				)
			);
		}
		$wpdb->update( self::table(), array( 'status' => 'contacted', 'contacted_at' => current_time( 'mysql', true ) ), array( 'id' => $row['id'] ) ); // phpcs:ignore
		return array( 'ok' => true, 'error' => '' );
	}

	public static function admin_recover() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'robo-call-pakistan' ) );
		}
		check_admin_referer( 'rcwc_recover' );
		global $wpdb;
		$id  = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore
		$res = $row ? self::recover( $row ) : array( 'ok' => false, 'error' => __( 'Not found.', 'robo-call-pakistan' ) );
		RCWC_Connect::flash( $res['ok'] ? 'success' : 'error', $res['ok'] ? __( 'Reminder sent.', 'robo-call-pakistan' ) : $res['error'] );
		wp_safe_redirect( admin_url( 'admin.php?page=robocall-checkouts' ) );
		exit;
	}

	public static function rows( $status = '', $limit = 50, $offset = 0 ) {
		global $wpdb;
		$where = $status ? $wpdb->prepare( ' WHERE status = %s', $status ) : '';
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . $where . ' ORDER BY updated_at DESC LIMIT %d OFFSET %d', $limit, $offset ), ARRAY_A ); // phpcs:ignore
	}

	public static function counts() {
		global $wpdb;
		$out = array( 'open' => 0, 'abandoned' => 0, 'contacted' => 0, 'converted' => 0 );
		foreach ( (array) $wpdb->get_results( 'SELECT status, COUNT(*) n FROM ' . self::table() . ' GROUP BY status', ARRAY_A ) as $r ) { // phpcs:ignore
			$out[ $r['status'] ] = (int) $r['n'];
		}
		return $out;
	}
}
