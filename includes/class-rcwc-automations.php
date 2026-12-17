<?php
/**
 * Automations: a call and/or SMS when an order reaches a status (any status, including custom ones) or is placed.
 * Every send runs in the background (Action Scheduler) and carries an Idempotency-Key, so a retry or a double
 * status change never places the same call or SMS twice.
 *
 * Rule shape (option rcwc_rules):
 *   id, name, enabled, trigger ('new_order' | 'status:<slug>' | 'tracking'), payment ('any'|'cod'|'prepaid'), delay (minutes),
 *   call: { enabled, voice_id, vars: { name: {source, value} }, keys: { '1': 'status:processing', … }, retries ('' | 0-3) },
 *   sms:  { enabled, mask, purpose ('transactional'|'marketing'), template_id, body }
 *
 * @package RoboCallWooCommerce
 */

defined( 'ABSPATH' ) || exit;

class RCWC_Automations {

	const GROUP = 'robocall';

	public static function init() {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_changed' ), 20, 4 );
		add_action( 'woocommerce_new_order', array( __CLASS__, 'on_new_order' ), 20, 1 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'on_new_order' ), 20, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'on_store_api_order' ), 20, 1 );
		add_action( 'rcwc_new_order', array( __CLASS__, 'process_new_order' ), 10, 1 );
		add_action( 'rcwc_run_rule', array( __CLASS__, 'run_rule' ), 10, 5 );
	}

	// ------------------------------------------------------------------ triggers

	public static function on_store_api_order( $order ) {
		if ( $order instanceof WC_Order ) {
			self::on_new_order( $order->get_id() );
		}
	}

	public static function on_new_order( $order_id ) {
		$order_id = absint( $order_id );
		if ( ! $order_id || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( 'rcwc_new_order', array( $order_id ), self::GROUP ) ) {
			as_enqueue_async_action( 'rcwc_new_order', array( $order_id ), self::GROUP );
		}
	}

	/** Runs once per real order (drafts are ignored until they become real orders). */
	public static function process_new_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || self::is_draft( $order ) || $order->get_meta( '_rcwc_seen' ) ) {
			return;
		}
		$order->update_meta_data( '_rcwc_seen', time() );
		$order->update_meta_data( '_rcwc_phone', RCWC_Orders::order_phone( $order ) );
		$order->save_meta_data();

		RCWC_Checkouts::mark_converted( $order );
		RCWC_Intel::check_order( $order );

		foreach ( self::rules() as $rule ) {
			if ( ! empty( $rule['enabled'] ) && 'new_order' === $rule['trigger'] ) {
				self::schedule( $order_id, $rule, 'new_order' );
			}
		}
	}

	public static function on_status_changed( $order_id, $from, $to, $order = null ) {
		if ( in_array( $from, array( 'checkout-draft', 'auto-draft', 'draft' ), true ) ) {
			self::on_new_order( $order_id ); // a draft became a real order
		}
		foreach ( self::rules() as $rule ) {
			if ( ! empty( $rule['enabled'] ) && 'status:' . $to === $rule['trigger'] ) {
				self::schedule( $order_id, $rule, 'status:' . $to );
			}
		}
	}

	private static function is_draft( WC_Order $order ) {
		return in_array( $order->get_status(), array( 'checkout-draft', 'auto-draft', 'draft', 'trash' ), true );
	}

	public static function schedule( $order_id, array $rule, $trigger, $manual = 0 ) {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		$args = array( (int) $order_id, (string) $rule['id'], (string) $trigger, (int) $manual );
		if ( as_has_scheduled_action( 'rcwc_run_rule', $args, self::GROUP ) ) {
			return;
		}
		$delay = $manual ? 0 : max( 0, (int) ( isset( $rule['delay'] ) ? $rule['delay'] : 0 ) );
		as_schedule_single_action( time() + $delay * MINUTE_IN_SECONDS, 'rcwc_run_rule', $args, self::GROUP );
	}

	// ------------------------------------------------------------------ run

	/**
	 * @param int    $order_id
	 * @param string $rule_id
	 * @param string $trigger 'new_order' | 'status:<slug>' | 'manual'
	 * @param int    $manual  0 = automatic (once per order and rule); n > 0 = n-th manual send
	 */
	public static function run_rule( $order_id, $rule_id, $trigger, $manual = 0, $only = '' ) {
		$order = wc_get_order( $order_id );
		$rule  = self::rule( $rule_id );
		if ( ! $order || ! $rule || ( ! $manual && empty( $rule['enabled'] ) ) ) {
			return;
		}
		if ( ! RCWC_Settings::is_connected() ) {
			$order->add_order_note( __( 'Robo Call: not sent because the store is not connected to Robo Call Pakistan.', 'robo-call-pakistan' ) );
			return;
		}
		$fired = (array) $order->get_meta( '_rcwc_fired' );
		$fkey  = $rule_id . '|' . $trigger;
		if ( ! $manual ) {
			if ( isset( $fired[ $fkey ] ) ) {
				return; // automatic rules run once per order (status can bounce back and forth)
			}
			// a delayed rule only runs if the order is still in that status
			if ( 0 === strpos( $trigger, 'status:' ) && $order->get_status() !== substr( $trigger, 7 ) ) {
				self::log_skip( $order, $rule, $trigger, __( 'status changed before the delay ended', 'robo-call-pakistan' ) );
				return;
			}
			$pay = isset( $rule['payment'] ) ? $rule['payment'] : 'any';
			if ( ( 'cod' === $pay && ! RCWC_Orders::is_cod( $order ) ) || ( 'prepaid' === $pay && RCWC_Orders::is_cod( $order ) ) ) {
				return;
			}
		}
		$phone = RCWC_Orders::order_phone( $order );
		if ( '' === $phone ) {
			/* translators: %s: rule name */
			$order->add_order_note( sprintf( __( 'Robo Call (%s): no valid Pakistani mobile number on this order, nothing sent.', 'robo-call-pakistan' ), $rule['name'] ) );
			self::log_skip( $order, $rule, $trigger, __( 'no valid mobile number', 'robo-call-pakistan' ) );
			return;
		}
		if ( ! $manual && self::waits_for_tracking( $order, $rule, $trigger ) ) {
			return; // tried again later, or skipped after waiting long enough
		}
		if ( ! $manual ) {
			$fired[ $fkey ] = time();
			$order->update_meta_data( '_rcwc_fired', $fired );
			$order->save_meta_data();
		}
		$n = $manual ? (int) $manual : 0;
		if ( 'sms' !== $only && ! empty( $rule['call']['enabled'] ) && ! empty( $rule['call']['voice_id'] ) ) {
			self::send_call( $order, $rule, $trigger, $phone, $n );
		}
		if ( 'call' !== $only && ! empty( $rule['sms']['enabled'] ) && ! empty( $rule['sms']['mask'] ) ) {
			self::send_sms( $order, $rule, $trigger, $phone, $n );
		}
	}

	private static function idem( WC_Order $order, $rule_id, $trigger, $channel, $n ) {
		return 'wc:' . substr( md5( home_url() ), 0, 10 ) . ':' . $order->get_id() . ':' . $rule_id . ':' . $trigger . ':' . $channel . ':' . (int) $n;
	}

	/** How long a status SMS that uses {{tracking}} waits for the courier number: checks every 15 minutes for 2 hours. */
	const TRACKING_WAIT_TRIES = 8;

	/**
	 * A status SMS that shows the tracking number or link waits until the courier plugin has added it
	 * (couriers usually book a few minutes after the status changes). Returns true when this run must stop.
	 */
	private static function waits_for_tracking( WC_Order $order, array $rule, $trigger ) {
		if ( empty( $rule['sms']['enabled'] ) || ! self::sms_uses_tracking( $rule ) ) {
			return false;
		}
		RCWC_Tracking::forget( $order->get_id() );
		if ( '' !== RCWC_Tracking::data( $order )['number'] ) {
			return false;
		}
		$key   = '_rcwc_trk_wait_' . $rule['id'];
		$tries = (int) $order->get_meta( $key );
		if ( $tries < self::TRACKING_WAIT_TRIES && function_exists( 'as_schedule_single_action' ) ) {
			$order->update_meta_data( $key, $tries + 1 );
			$order->save_meta_data();
			as_schedule_single_action( time() + 15 * MINUTE_IN_SECONDS, 'rcwc_run_rule', array( $order->get_id(), (string) $rule['id'], (string) $trigger, 0 ), self::GROUP );
			return true;
		}
		/* translators: %s: rule name */
		$order->add_order_note( sprintf( __( 'Robo Call (%s): SMS not sent because the order has no courier tracking number after 2 hours. Add tracking in Settings → Courier tracking, or send it from the order screen.', 'robo-call-pakistan' ), $rule['name'] ) );
		self::log_skip( $order, $rule, $trigger, __( 'no courier tracking number on the order', 'robo-call-pakistan' ) );
		return true;
	}

	/** Does the rule's SMS (own text or approved template) use the tracking number or link? */
	public static function sms_uses_tracking( array $rule ) {
		if ( 'marketing' === ( isset( $rule['sms']['purpose'] ) ? $rule['sms']['purpose'] : '' ) ) {
			return RCWC_Orders::uses_tracking( isset( $rule['sms']['body'] ) ? $rule['sms']['body'] : '' );
		}
		$tpl = self::sms_template( isset( $rule['sms']['template_id'] ) ? $rule['sms']['template_id'] : '' );
		return $tpl && RCWC_Orders::uses_tracking( $tpl['body'] );
	}

	/**
	 * Order alerts from the shared pre-approved sender (e.g. INFO SHARE) go to /sms/transactional: the platform sends them
	 * on the shared sender as order alerts, so no marketing consent is needed (DND is still respected) and they show as
	 * "Alert" in history. Your own marketing senders and older platforms keep /sms/marketing.
	 */
	public static function is_shared_alert( array $sms ) {
		if ( 'marketing' !== ( isset( $sms['purpose'] ) ? $sms['purpose'] : '' ) || empty( $sms['mask'] ) ) {
			return false;
		}
		$b = RCWC_API::bootstrap();
		if ( ! $b || empty( $b['features']['shared_alerts'] ) ) {
			return false;
		}
		foreach ( ! empty( $b['senders'] ) ? $b['senders'] : array() as $m ) {
			if ( 'marketing' === $m['purpose'] && ! empty( $m['shared'] ) && 0 === strcasecmp( (string) $m['mask'], (string) $sms['mask'] ) ) {
				return true;
			}
		}
		return false;
	}

	public static function send_call( WC_Order $order, array $rule, $trigger, $phone, $n = 0 ) {
		$c     = $rule['call'];
		$voice = self::voice( (int) $c['voice_id'] );
		$vars  = array();
		$used  = array();
		foreach ( (array) ( isset( $c['vars'] ) ? $c['vars'] : array() ) as $name => $spec ) {
			$val = RCWC_Orders::value( $order, $spec );
			if ( '' !== $val ) {
				$vars[ $name ] = $val;
			}
		}
		if ( $voice ) {
			foreach ( (array) $voice['variables'] as $v ) {
				if ( ! empty( $v['slot'] ) ) {
					$used[ $v['slot'] ] = true;
				}
				// a variable added to the voice after this automation was saved: fill it from the best-matching order field
				if ( ! isset( $vars[ $v['name'] ] ) && ! isset( $c['vars'][ $v['name'] ] ) ) {
					$src = RCWC_Orders::guess_source( $v['name'] . ' ' . ( isset( $v['label'] ) ? $v['label'] : '' ), isset( $v['slot'] ) ? $v['slot'] : '' );
					$val = $src ? RCWC_Orders::value( $order, $src ) : '';
					if ( '' !== $val ) {
						$vars[ $v['name'] ] = $val;
					}
				}
			}
		}
		// order id / amount / store also go along as call data when the voice doesn't use those slots
		$extras = array( 'order_id' => array( 'text2', 'order_number' ), 'store_name' => array( 'text1', 'store_name' ), 'amount' => array( 'amount', 'order_total' ) );
		foreach ( $extras as $alias => $x ) {
			if ( empty( $used[ $x[0] ] ) && ! isset( $vars[ $alias ] ) ) {
				$vars[ $alias ] = RCWC_Orders::value( $order, $x[1] );
			}
		}
		$body = array(
			'voice_id'  => (int) $c['voice_id'],
			'number'    => $phone,
			'reference' => (string) $order->get_order_number(),
			'variables' => $vars,
		);
		if ( isset( $c['retries'] ) && '' !== $c['retries'] ) {
			$body['retries'] = max( 0, min( 3, (int) $c['retries'] ) );
		}
		$r     = RCWC_API::post( '/calls', $body, self::idem( $order, $rule['id'], $trigger, 'call', $n ) );
		$label = $voice ? $voice['name'] : '#' . $c['voice_id'];
		if ( $r['ok'] ) {
			$d   = $r['data'];
			$pid = isset( $d['call_id'] ) ? $d['call_id'] : ( isset( $d['id'] ) ? $d['id'] : '' );
			$st  = isset( $d['status'] ) ? $d['status'] : 'queued';
			$dup = $pid ? RCWC_Log::by_platform_id( $pid ) : null;
			if ( $dup ) {
				return (int) $dup['id']; // same request sent again (retry / double click): already logged and noted
			}
			$id  = self::log_row( $order, $rule, $trigger, 'call', $phone, $pid, $st, $n );
			if ( $id && $order->get_id() ) {
				foreach ( array( 5, 10, 30, 60 ) as $m ) { // results also arrive by webhook; these catch anything missed, incl. retries
					RCWC_Webhook::schedule_check( $id, $m );
				}
			}
			$when = ! empty( $d['held_until'] ) ? ' ' . __( '(held until your calling hours)', 'robo-call-pakistan' ) : '';
			/* translators: 1: voice name 2: phone 3: rule name */
			$order->add_order_note( sprintf( __( 'Robo Call: call queued with "%1$s" to %2$s (%3$s).', 'robo-call-pakistan' ), $label, RCWC_Orders::display_phone( $phone ), $rule['name'] ) . $when );
			return $id;
		}
		return self::failed( $order, $rule, $trigger, 'call', $phone, $r, $n );
	}

	public static function send_sms( WC_Order $order, array $rule, $trigger, $phone, $n = 0 ) {
		$s       = $rule['sms'];
		$purpose = ( isset( $s['purpose'] ) && 'marketing' === $s['purpose'] ) ? 'marketing' : 'transactional';
		$body    = array(
			'phone'              => $phone,
			'mask'               => $s['mask'],
			'external_reference' => (string) $order->get_order_number(),
		);
		if ( 'transactional' === $purpose ) {
			$tpl = self::sms_template( isset( $s['template_id'] ) ? $s['template_id'] : '' );
			if ( ! $tpl ) {
				$r = array( 'ok' => false, 'status' => 0, 'error' => __( 'Choose an approved SMS template for this automation.', 'robo-call-pakistan' ), 'code' => 'template_missing' );
				return self::failed( $order, $rule, $trigger, 'sms', $phone, $r, $n );
			}
			$body['template_id'] = $tpl['id'];
			$body['variables']   = RCWC_Orders::placeholder_values( $tpl['body'], $order );
		} else {
			$body['body'] = RCWC_Orders::render( isset( $s['body'] ) ? $s['body'] : '', $order );
		}
		$route = ( 'marketing' === $purpose && self::is_shared_alert( $s ) ) ? 'transactional' : $purpose;
		$r     = RCWC_API::post( '/sms/' . $route, $body, self::idem( $order, $rule['id'], $trigger, 'sms', $n ) );
		if ( $r['ok'] ) {
			$d   = $r['data'];
			$dup = ! empty( $d['id'] ) ? RCWC_Log::by_platform_id( $d['id'] ) : null;
			if ( $dup ) {
				return (int) $dup['id']; // same request sent again: already logged and noted
			}
			$id = self::log_row( $order, $rule, $trigger, 'sms', $phone, isset( $d['id'] ) ? $d['id'] : '', isset( $d['status'] ) ? $d['status'] : 'queued', $n, isset( $d['segments'] ) ? (int) $d['segments'] : null );
			/* translators: 1: sender 2: phone 3: rule name */
			$order->add_order_note( sprintf( __( 'Robo Call: SMS from %1$s queued to %2$s (%3$s).', 'robo-call-pakistan' ), $s['mask'], RCWC_Orders::display_phone( $phone ), $rule['name'] ) . ( 'transactional' === $route && 'marketing' === $purpose ? ' ' . __( '(order alert on the shared sender)', 'robo-call-pakistan' ) : '' ) );
			return $id;
		}
		return self::failed( $order, $rule, $trigger, 'sms', $phone, $r, $n );
	}

	private static function failed( WC_Order $order, array $rule, $trigger, $channel, $phone, array $r, $n ) {
		$msg = $r['error'] ? $r['error'] : __( 'unknown error', 'robo-call-pakistan' );
		if ( 'insufficient_balance' === $r['code'] || 402 === (int) $r['status'] ) {
			update_option( 'rcwc_low_balance', array( 'channel' => $channel, 'at' => time() ), false );
			$msg = __( 'not enough balance. Top up on the platform.', 'robo-call-pakistan' );
		}
		$retryable = in_array( (int) $r['status'], array( 0, 429, 500, 502, 503, 504 ), true );
		if ( $retryable && ! $n ) {
			$attempt = (int) $order->get_meta( '_rcwc_retry_' . $rule['id'] . '_' . $channel );
			if ( $attempt < 3 && function_exists( 'as_schedule_single_action' ) ) {
				$order->update_meta_data( '_rcwc_retry_' . $rule['id'] . '_' . $channel, $attempt + 1 );
				$fired = (array) $order->get_meta( '_rcwc_fired' );
				unset( $fired[ $rule['id'] . '|' . $trigger ] ); // let the retry run (same Idempotency-Key, so never double)
				$order->update_meta_data( '_rcwc_fired', $fired );
				$order->save_meta_data();
				as_schedule_single_action( time() + ( 2 + 3 * $attempt ) * MINUTE_IN_SECONDS, 'rcwc_run_rule', array( $order->get_id(), (string) $rule['id'], (string) $trigger, 0 ), self::GROUP );
				/* translators: 1: channel 2: error */
				$order->add_order_note( sprintf( __( 'Robo Call: %1$s could not reach the platform (%2$s). Trying again in a few minutes.', 'robo-call-pakistan' ), 'call' === $channel ? __( 'call', 'robo-call-pakistan' ) : 'SMS', $msg ) );
				return 0;
			}
		}
		$id = RCWC_Log::add(
			array(
				'order_id'       => $order->get_id(),
				'channel'        => $channel,
				'source'         => ! $order->get_id() ? 'test' : ( $n ? 'manual' : 'automation' ),
				'rule_id'        => $rule['id'],
				'trigger_status' => $trigger,
				'phone'          => $phone,
				'status'         => 'failed',
				'error'          => mb_substr( $msg, 0, 250 ),
			)
		);
		/* translators: 1: channel 2: rule 3: error */
		$order->add_order_note( sprintf( __( 'Robo Call: %1$s not sent (%2$s): %3$s', 'robo-call-pakistan' ), 'call' === $channel ? __( 'call', 'robo-call-pakistan' ) : 'SMS', $rule['name'], $msg ) );
		return $id;
	}

	private static function log_row( WC_Order $order, array $rule, $trigger, $channel, $phone, $pid, $status, $n, $units = null ) {
		$existing = $pid ? RCWC_Log::by_platform_id( $pid ) : null;
		if ( $existing ) {
			return (int) $existing['id']; // duplicate (idempotent replay): already logged
		}
		return RCWC_Log::add(
			array(
				'order_id'       => $order->get_id(),
				'channel'        => $channel,
				'source'         => ! $order->get_id() ? 'test' : ( $n ? 'manual' : 'automation' ),
				'rule_id'        => $rule['id'],
				'trigger_status' => $trigger,
				'phone'          => $phone,
				'platform_id'    => $pid ? $pid : null,
				'status'         => $status,
				'units'          => $units,
				'order_status'   => $order->get_id() ? $order->get_status() : null,
			)
		);
	}

	private static function log_skip( WC_Order $order, array $rule, $trigger, $why ) {
		RCWC_Log::add(
			array(
				'order_id'       => $order->get_id(),
				'channel'        => ! empty( $rule['call']['enabled'] ) ? 'call' : 'sms',
				'source'         => 'automation',
				'rule_id'        => $rule['id'],
				'trigger_status' => $trigger,
				'status'         => 'skipped',
				'error'          => $why,
			)
		);
	}

	// ------------------------------------------------------------------ manual

	/** Send a rule now for one order (order screen button, orders-list bulk action). */
	public static function run_manual( $order_id, $rule_id, $now = false, $only = '' ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$n = (int) $order->get_meta( '_rcwc_manual_n' ) + 1;
		$order->update_meta_data( '_rcwc_manual_n', $n );
		$order->save_meta_data();
		if ( $now ) {
			self::run_rule( $order_id, $rule_id, 'manual', $n, $only );
			return;
		}
		self::schedule( $order_id, array( 'id' => $rule_id ), 'manual', $n );
	}

	// ------------------------------------------------------------------ data

	public static function rules() {
		return RCWC_Settings::rules();
	}

	public static function rule( $id ) {
		foreach ( self::rules() as $r ) {
			if ( (string) $r['id'] === (string) $id ) {
				return $r;
			}
		}
		return null;
	}

	public static function voice( $id ) {
		$b = RCWC_API::bootstrap();
		foreach ( ( $b && ! empty( $b['voices'] ) ) ? $b['voices'] : array() as $v ) {
			if ( (int) $v['id'] === (int) $id ) {
				return $v;
			}
		}
		return null;
	}

	public static function sms_template( $id ) {
		$b = RCWC_API::bootstrap();
		foreach ( ( $b && ! empty( $b['sms_templates'] ) ) ? $b['sms_templates'] : array() as $t ) {
			if ( (string) $t['id'] === (string) $id ) {
				return $t;
			}
		}
		return null;
	}

	/** Clean a rule submitted from the editor. */
	public static function sanitize_rule( array $in ) {
		$statuses = RCWC_Orders::statuses();
		$trigger  = isset( $in['trigger'] ) ? sanitize_text_field( $in['trigger'] ) : 'new_order';
		if ( 'new_order' !== $trigger && 'tracking' !== $trigger && ! ( 0 === strpos( $trigger, 'status:' ) && isset( $statuses[ substr( $trigger, 7 ) ] ) ) ) {
			$trigger = 'new_order';
		}
		$vars = array();
		if ( ! empty( $in['call']['vars'] ) && is_array( $in['call']['vars'] ) ) {
			foreach ( $in['call']['vars'] as $name => $spec ) {
				$src = isset( $spec['source'] ) ? sanitize_key( $spec['source'] ) : '';
				if ( '' === $src || ! array_key_exists( $src, RCWC_Orders::sources() ) ) {
					continue;
				}
				$vars[ sanitize_text_field( $name ) ] = array( 'source' => $src, 'value' => isset( $spec['value'] ) ? sanitize_text_field( $spec['value'] ) : '' );
			}
		}
		$keys = array();
		if ( ! empty( $in['call']['keys'] ) && is_array( $in['call']['keys'] ) ) {
			foreach ( $in['call']['keys'] as $k => $action ) {
				$action = sanitize_text_field( $action );
				if ( preg_match( '/^[0-9*#]$/', (string) $k ) && ( '' === $action || 'note' === $action || ( 0 === strpos( $action, 'status:' ) && isset( $statuses[ substr( $action, 7 ) ] ) ) ) ) {
					$keys[ (string) $k ] = $action;
				}
			}
		}
		$outcomes = array();
		foreach ( array( 'no_input', 'not_reached' ) as $o ) {
			$a = isset( $in['call']['outcomes'][ $o ] ) ? sanitize_text_field( $in['call']['outcomes'][ $o ] ) : '';
			$outcomes[ $o ] = ( '' === $a || 'note' === $a || ( 0 === strpos( $a, 'status:' ) && isset( $statuses[ substr( $a, 7 ) ] ) ) ) ? $a : '';
		}
		$retries = isset( $in['call']['retries'] ) ? (string) $in['call']['retries'] : '';
		return array(
			'id'      => ! empty( $in['id'] ) ? sanitize_key( $in['id'] ) : 'r' . strtolower( wp_generate_password( 8, false, false ) ),
			'name'    => ! empty( $in['name'] ) ? mb_substr( sanitize_text_field( $in['name'] ), 0, 80 ) : __( 'Untitled automation', 'robo-call-pakistan' ),
			'enabled' => ! empty( $in['enabled'] ),
			'trigger' => $trigger,
			'payment' => isset( $in['payment'] ) && in_array( $in['payment'], array( 'any', 'cod', 'prepaid' ), true ) ? $in['payment'] : 'any',
			'delay'   => isset( $in['delay'] ) ? max( 0, min( 10080, (int) $in['delay'] ) ) : 0,
			'call'    => array(
				'enabled'  => ! empty( $in['call']['enabled'] ),
				'voice_id' => isset( $in['call']['voice_id'] ) ? absint( $in['call']['voice_id'] ) : 0,
				'vars'     => $vars,
				'keys'     => $keys,
				'outcomes' => $outcomes,
				'retries'  => '' === $retries ? '' : max( 0, min( 3, (int) $retries ) ),
			),
			'sms'     => array(
				'enabled'     => ! empty( $in['sms']['enabled'] ),
				'mask'        => isset( $in['sms']['mask'] ) ? mb_substr( sanitize_text_field( $in['sms']['mask'] ), 0, 20 ) : '',
				'purpose'     => isset( $in['sms']['purpose'] ) && 'marketing' === $in['sms']['purpose'] ? 'marketing' : 'transactional',
				'template_id' => isset( $in['sms']['template_id'] ) ? sanitize_text_field( $in['sms']['template_id'] ) : '',
				'body'        => isset( $in['sms']['body'] ) ? mb_substr( sanitize_textarea_field( $in['sms']['body'] ), 0, 1000 ) : '',
			),
		);
	}

	/** What a rule will do, in one line, for the list. */
	public static function describe( array $rule ) {
		$parts = array();
		if ( ! empty( $rule['call']['enabled'] ) ) {
			$v       = self::voice( (int) $rule['call']['voice_id'] );
			$parts[] = sprintf( /* translators: %s voice */ __( 'Call with "%s"', 'robo-call-pakistan' ), $v ? $v['name'] : '#' . $rule['call']['voice_id'] );
		}
		if ( ! empty( $rule['sms']['enabled'] ) ) {
			$parts[] = sprintf( /* translators: %s sender */ __( 'SMS from %s', 'robo-call-pakistan' ), $rule['sms']['mask'] );
		}
		return $parts ? implode( ' + ', $parts ) : __( 'Nothing to send yet', 'robo-call-pakistan' );
	}

	public static function trigger_label( $trigger ) {
		if ( 'new_order' === $trigger ) {
			return __( 'New order placed', 'robo-call-pakistan' );
		}
		if ( 'tracking' === $trigger ) {
			return __( 'Courier tracking number added', 'robo-call-pakistan' );
		}
		if ( 'manual' === $trigger ) {
			return __( 'Sent manually', 'robo-call-pakistan' );
		}
		$s = RCWC_Orders::statuses();
		$k = substr( (string) $trigger, 7 );
		/* translators: %s status */
		return sprintf( __( 'Status → %s', 'robo-call-pakistan' ), isset( $s[ $k ] ) ? $s[ $k ] : $k );
	}
}
