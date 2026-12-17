<?php
/**
 * Results from the platform: signed webhooks (instant) with a polling fallback every 5 minutes for sites the
 * platform cannot reach. Keypress replies (DTMF) update the order status as configured on the automation.
 *
 * @package RoboCallWooCommerce
 */

defined( 'ABSPATH' ) || exit;

class RCWC_Webhook {

	const PENDING = array( 'pending', 'queued', 'processing', 'submitting', 'submitted', 'ringing', 'retrying' );


	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'rcwc_poll', array( __CLASS__, 'poll' ) );
		add_action( 'rcwc_check_call', array( __CLASS__, 'check_call' ), 10, 2 );
		add_action( 'rcwc_check_call_force', array( __CLASS__, 'check_call' ), 10, 3 );
	}

	public static function routes() {
		register_rest_route(
			'robocall/v1',
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'receive' ),
				'permission_callback' => '__return_true', // authenticated by the HMAC signature below
			)
		);
	}

	public static function receive( WP_REST_Request $request ) {
		$secret = RCWC_Settings::webhook_secret();
		$body   = $request->get_body();
		$sig    = (string) $request->get_header( 'x_robosuite_signature' );
		if ( '' === $secret || ! self::verify( $secret, $body, $sig ) ) {
			return new WP_REST_Response( array( 'error' => 'invalid_signature' ), 401 );
		}
		$event = json_decode( $body, true );
		if ( ! is_array( $event ) || empty( $event['id'] ) ) {
			return new WP_REST_Response( array( 'error' => 'invalid_payload' ), 400 );
		}
		$seen_key = 'rcwc_evt_' . md5( $event['id'] );
		if ( get_transient( $seen_key ) ) {
			return new WP_REST_Response( array( 'ok' => true, 'duplicate' => true ), 200 );
		}
		set_transient( $seen_key, 1, DAY_IN_SECONDS );
		if ( ! empty( $event['data']['communication'] ) && is_array( $event['data']['communication'] ) ) {
			self::apply( $event['data']['communication'] );
		}
		update_option( 'rcwc_last_webhook', time(), false );
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	public static function verify( $secret, $body, $header ) {
		if ( ! preg_match( '/^t=(\d+),v1=([a-f0-9]{64})$/', $header, $m ) ) {
			return false;
		}
		if ( abs( time() - (int) $m[1] ) > 300 ) {
			return false;
		}
		return hash_equals( hash_hmac( 'sha256', $m[1] . '.' . $body, $secret ), $m[2] );
	}

	/**
	 * Apply a communication result (webhook payload or API read) to the local log and the order.
	 *
	 * @param array $c The platform's public communication view.
	 */
	public static function apply( array $c, $quiet = false ) {
		$channel = isset( $c['channel'] ) ? $c['channel'] : '';
		$pid     = 'call' === $channel && ! empty( $c['call_id'] ) ? $c['call_id'] : ( isset( $c['id'] ) ? $c['id'] : '' );
		if ( '' === $pid ) {
			return;
		}
		$row = RCWC_Log::by_platform_id( $pid );
		if ( ! $row ) {
			return; // not sent by this store
		}
		$attempt = isset( $c['attempt'] ) ? (int) $c['attempt'] : 1;
		if ( $row['attempt'] && $attempt < (int) $row['attempt'] ) {
			return; // an older attempt's update arrived late
		}
		$status = isset( $c['status'] ) ? sanitize_key( $c['status'] ) : $row['status'];
		if ( ! empty( $c['next_retry_at'] ) && in_array( $status, array( 'no_answer', 'busy', 'failed' ), true ) ) {
			$status = 'retrying';
		}
		$update = array(
			'status'  => $status,
			'attempt' => $attempt,
		);
		if ( isset( $c['units_charged'] ) && null !== $c['units_charged'] ) {
			$update['units'] = (int) $c['units_charged'];
		} elseif ( isset( $c['segments'] ) && 'sms' === $channel ) {
			$update['units'] = (int) $c['segments'];
		}
		if ( ! empty( $c['error']['message'] ) ) {
			$update['error'] = mb_substr( sanitize_text_field( $c['error']['message'] ), 0, 250 );
		} elseif ( ! empty( $c['provider_reason'] ) && 'answered' !== $status ) {
			$update['error'] = mb_substr( sanitize_text_field( $c['provider_reason'] ), 0, 250 );
		}
		if ( 'failed' === $status && ! empty( $c['error']['category'] ) && empty( $row['action_taken'] ) && 'call' === $channel ) {
			// the call could not be placed at all (setup/provider error): no "not reached" outcome, the order stays as is
			$update['action_taken'] = 'not placed';
		}
		$dtmf = isset( $c['dtmf'] ) && '' !== (string) $c['dtmf'] ? substr( preg_replace( '/[^0-9*#]/', '', (string) $c['dtmf'] ), 0, 4 ) : '';
		if ( '' !== $dtmf ) {
			$update['dtmf'] = $dtmf;
		}
		RCWC_Log::update( $row['id'], $update );

		$order = $row['order_id'] ? wc_get_order( $row['order_id'] ) : null;
		if ( $row['status'] !== $status && in_array( $status, array( 'answered', 'no_answer', 'busy', 'failed', 'delivered', 'cancelled' ), true ) && $order ) {
			$labels = array(
				'answered'  => __( 'answered', 'robo-call-pakistan' ),
				'no_answer' => __( 'not answered', 'robo-call-pakistan' ),
				'busy'      => __( 'busy', 'robo-call-pakistan' ),
				'failed'    => __( 'failed', 'robo-call-pakistan' ),
				'delivered' => __( 'delivered', 'robo-call-pakistan' ),
				'cancelled' => __( 'cancelled', 'robo-call-pakistan' ),
			);
			if ( 'sms' !== $row['channel'] || 'delivered' !== $status ) { // keep order notes short: no note for every delivered SMS
				$extra = ! empty( $update['error'] ) && 'answered' !== $status ? ' (' . $update['error'] . ')' : '';
				/* translators: 1: channel 2: status */
				$order->add_order_note( sprintf( __( 'Robo Call: %1$s %2$s.', 'robo-call-pakistan' ), 'call' === $row['channel'] ? __( 'call', 'robo-call-pakistan' ) : 'SMS', $labels[ $status ] ) . $extra );
			}
		}
		$open = empty( $row['action_taken'] ) || 0 === strpos( (string) $row['action_taken'], 'outcome:' ); // a later keypress overrides a "no key" outcome
		if ( '' !== $dtmf && 'call' === $row['channel'] && $open && $order ) {
			self::keypress( $order, RCWC_Log::by_id( $row['id'] ), $dtmf );
		} elseif ( '' !== $dtmf && 'call' === $row['channel'] && empty( $row['dtmf_label'] ) && 0 === strpos( (string) $row['trigger_status'], 'bulk:voice:' ) ) {
			$voice = RCWC_Automations::voice( (int) substr( $row['trigger_status'], 11 ) );
			foreach ( $voice ? (array) $voice['keypresses'] : array() as $k ) {
				if ( (string) $k['key'] === $dtmf ) {
					RCWC_Log::update( $row['id'], array( 'dtmf_label' => mb_substr( (string) $k['label'], 0, 80 ) ) );
				}
			}
		} elseif ( '' === $dtmf && 'call' === $row['channel'] && $order && empty( $row['action_taken'] ) && self::is_final( $status ) ) {
			// answered without a key, or not reached after the last retry: confirm with a fresh read in 2 minutes
			// (a keypress can still arrive with the final status), then apply the automation's outcome
			self::schedule_check( (int) $row['id'], 2 );
		}
	}

	/** Terminal and no retry pending. */
	public static function is_final( $status ) {
		return in_array( $status, array( 'answered', 'no_answer', 'busy', 'failed', 'cancelled', 'unknown' ), true );
	}

	public static function schedule_check( $row_id, $minutes ) {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		$args = array( (int) $row_id, (int) $minutes );
		if ( ! as_has_scheduled_action( 'rcwc_check_call', $args, 'robocall' ) ) {
			as_schedule_single_action( time() + $minutes * MINUTE_IN_SECONDS, 'rcwc_check_call', $args, 'robocall' );
		}
	}

	/**
	 * Re-read one call from the platform (scheduled 5, 10, 30 and 60 minutes after it was placed, and 2 minutes after
	 * a final result) and, once final with no keypress, apply the "answered, no key" or "not reached" outcome.
	 */
	public static function check_call( $row_id, $minutes = 0, $force = false ) {
		$row = RCWC_Log::by_id( (int) $row_id );
		if ( ! $row || ! $row['platform_id'] || ! RCWC_Settings::is_connected() ) {
			return;
		}
		$settled = ! empty( $row['action_taken'] ) && self::is_final( $row['status'] ); // final result already acted on
		if ( $force || ! $settled ) {
			$path = ( 'call' === $row['channel'] ? '/calls/' : '/sms/' ) . rawurlencode( $row['platform_id'] );
			$r    = RCWC_API::get( $path );
			if ( $r['ok'] && is_array( $r['data'] ) ) {
				if ( 'call' === $row['channel'] ) {
					$r['data']['call_id'] = $row['platform_id'];
				}
				self::apply( $r['data'], true );
			}
		}
		self::finalize( (int) $row_id );
	}

	/** Apply the no-keypress outcome once the call is final. */
	public static function finalize( $row_id ) {
		$row = RCWC_Log::by_id( $row_id );
		if ( ! $row || 'call' !== $row['channel'] || ! empty( $row['action_taken'] ) || '' !== (string) $row['dtmf'] || ! self::is_final( $row['status'] ) || ! $row['order_id'] ) {
			return;
		}
		$order = wc_get_order( $row['order_id'] );
		$rule  = $row['rule_id'] ? RCWC_Automations::rule( $row['rule_id'] ) : null;
		if ( ! $order ) {
			return;
		}
		$which  = 'answered' === $row['status'] ? 'no_input' : 'not_reached';
		$action = $rule && isset( $rule['call']['outcomes'][ $which ] ) ? (string) $rule['call']['outcomes'][ $which ] : '';
		$why    = 'no_input' === $which
			? __( 'Robo Call: call answered but no key was pressed.', 'robo-call-pakistan' )
			/* translators: %s: reason */
			: sprintf( __( 'Robo Call: customer not reached after all attempts (%s).', 'robo-call-pakistan' ), $row['error'] ? $row['error'] : str_replace( '_', ' ', $row['status'] ) );
		$label  = 'no_input' === $which ? 'no key pressed' : 'not reached';
		self::act( $order, $row, $action, $why, 'outcome: ' . $label );
	}

	/** Customer pressed a key on the call: label it and run the automation's action (e.g. 1 = confirm, 2 = cancel). */
	private static function keypress( WC_Order $order, array $row, $dtmf ) {
		$rule  = $row['rule_id'] ? RCWC_Automations::rule( $row['rule_id'] ) : null;
		$label = '';
		if ( $rule && ! empty( $rule['call']['voice_id'] ) ) {
			$voice = RCWC_Automations::voice( (int) $rule['call']['voice_id'] );
			foreach ( $voice ? (array) $voice['keypresses'] : array() as $k ) {
				if ( (string) $k['key'] === $dtmf ) {
					$label = (string) $k['label'];
				}
			}
		}
		$action = ( $rule && isset( $rule['call']['keys'][ $dtmf ] ) ) ? $rule['call']['keys'][ $dtmf ] : '';
		$note   = sprintf( /* translators: 1: key 2: label */ __( 'Robo Call: customer pressed %1$s%2$s on the call.', 'robo-call-pakistan' ), $dtmf, $label ? ' (' . $label . ')' : '' );
		$to     = 0 === strpos( $action, 'status:' ) ? substr( $action, 7 ) : '';
		$intent = strtolower( $label . ' ' . $to );
		$kind   = ( false !== strpos( $intent, 'cancel' ) || in_array( $to, array( 'cancelled', 'failed' ), true ) ) ? 'cancelled' : ( ( false !== strpos( $intent, 'confirm' ) || '' !== $to ) ? 'confirmed' : 'pressed ' . $dtmf );
		$order->update_meta_data( '_rcwc_dtmf', array( 'key' => $dtmf, 'label' => $label, 'at' => time() ) );
		$order->save_meta_data();
		RCWC_Log::update( $row['id'], array( 'dtmf_label' => mb_substr( $label, 0, 80 ) ) );
		self::act( $order, $row, $action, $note, $kind );
	}

	/**
	 * Run an action ('' = nothing, 'note', 'status:<slug>') for a call result. The order status only changes if nobody
	 * moved the order since the call was placed (or it is still in the status a previous result of this call set).
	 */
	private static function act( WC_Order $order, array $row, $action, $note, $kind ) {
		$statuses = RCWC_Orders::statuses();
		$current  = $order->get_status();
		$applied  = '';
		if ( 0 === strpos( (string) $action, 'status:' ) ) {
			$to      = substr( $action, 7 );
			$name    = isset( $statuses[ $to ] ) ? $statuses[ $to ] : $to;
			$allowed = empty( $row['order_status'] ) || $current === $row['order_status'] || ( ! empty( $row['applied_status'] ) && $current === $row['applied_status'] );
			if ( ! $allowed ) {
				/* translators: 1: note 2: current status 3: target status */
				$order->add_order_note( sprintf( __( '%1$s Status not changed: the order was moved to %2$s after the call, so it stays there (automation would set %3$s).', 'robo-call-pakistan' ), $note, wc_get_order_status_name( $current ), $name ) );
				$taken = $kind . ': kept ' . wc_get_order_status_name( $current );
			} elseif ( $current !== $to ) {
				/* translators: %s: status */
				$order->update_status( $to, $note . ' ' . sprintf( __( 'Order moved to %s.', 'robo-call-pakistan' ), $name ) );
				$taken   = $kind . ': ' . $name;
				$applied = $to;
			} else {
				$order->add_order_note( $note );
				$taken   = $kind . ': ' . $name;
				$applied = $to;
			}
		} else {
			$order->add_order_note( $note );
			$taken = $kind . ( 'note' === $action ? ': note only' : '' );
		}
		RCWC_Log::update(
			$row['id'],
			array_filter(
				array(
					'action_taken'   => mb_substr( $taken, 0, 120 ),
					'applied_status' => $applied,
				),
				'strlen'
			)
		);
	}

	/** Fallback: re-read pending results (runs every 5 minutes; webhooks normally make this a no-op). */
	public static function poll() {
		if ( ! RCWC_Settings::is_connected() ) {
			return;
		}
		$age = RCWC_Settings::webhook_secret() ? 10 : 2;
		foreach ( RCWC_Log::pending( $age, 40 ) as $row ) {
			$path = ( 'call' === $row['channel'] ? '/calls/' : '/sms/' ) . rawurlencode( $row['platform_id'] );
			$r    = RCWC_API::get( $path );
			if ( $r['ok'] && is_array( $r['data'] ) ) {
				if ( 'call' === $row['channel'] ) {
					$r['data']['call_id'] = $row['platform_id']; // the call view's id is the call id
				}
				self::apply( $r['data'] );
				RCWC_Log::update( $row['id'], array() ); // touch updated_at so it is not re-read every run
			} elseif ( 404 === (int) $r['status'] ) {
				RCWC_Log::update( $row['id'], array( 'status' => 'unknown' ) );
			} elseif ( in_array( (int) $r['status'], array( 401, 429 ), true ) ) {
				return; // bad key, or the account's request limit is reached: stop here and leave the budget for new orders
			}
		}
	}
}
