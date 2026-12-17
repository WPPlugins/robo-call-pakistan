<?php
/**
 * Checkout phone verification (OTP). The platform creates the code, sends it from the store's own OTP short code with
 * an operator-approved message and checks it (OTP Verify API). The store never sees or stores the code.
 *
 * Modes: off | cod (cash-on-delivery orders only, default when turned on) | all. Works with the classic and the block
 * checkout. If the OTP service can't send (platform unreachable, no balance, no approved message) the order is NOT
 * blocked: it goes through with an order note so the store never loses sales to an outage.
 *
 * @package RoboCallWooCommerce
 */

defined( 'ABSPATH' ) || exit;

class RCWC_Otp {

	const VERIFIED_FOR = 30 * MINUTE_IN_SECONDS; // a verified number stays valid for this session for 30 minutes
	const IP_PER_HOUR  = 8;

	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		foreach ( array( 'rcwc_otp_send', 'rcwc_otp_verify' ) as $a ) {
			add_action( 'wp_ajax_' . $a, array( __CLASS__, str_replace( 'rcwc_otp_', 'ajax_', $a ) ) );
			add_action( 'wp_ajax_nopriv_' . $a, array( __CLASS__, str_replace( 'rcwc_otp_', 'ajax_', $a ) ) );
		}
		add_action( 'woocommerce_after_checkout_billing_form', array( __CLASS__, 'classic_box' ) );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'classic_validate' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'blocks_validate' ), 10, 2 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'mark_order_id' ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'mark_order' ), 10, 1 );
	}

	public static function cfg() {
		$s = RCWC_Settings::get();
		return array_merge(
			array(
				'mode'        => 'off',
				'sender'      => '',
				'template_id' => 0,
				'length'      => 6,
				'expires'     => 5,
			),
			isset( $s['otp'] ) ? (array) $s['otp'] : array()
		);
	}

	/**
	 * On, connected and set to a short code + approved message (checked when settings are saved). The storefront never
	 * calls the platform just to decide this; a message withdrawn later makes /otp/send fail, which lets orders through.
	 */
	public static function active() {
		$c = self::cfg();
		return 'off' !== $c['mode'] && RCWC_Settings::is_connected() && '' !== $c['sender'] && (int) $c['template_id'] > 0;
	}

	/** OTP short codes and approved messages from the platform setup. */
	public static function senders() {
		$b = RCWC_API::bootstrap();
		return $b && ! empty( $b['otp'] ) ? (array) $b['otp'] : array();
	}

	public static function template( $sender, $id ) {
		foreach ( self::senders() as $s ) {
			if ( $s['sender'] === $sender ) {
				foreach ( (array) $s['templates'] as $t ) {
					if ( ( ! $id && ! self::needs( $t ) ) || (int) $t['id'] === (int) $id ) {
						return $t;
					}
				}
			}
		}
		return null;
	}

	/** Values a message needs that neither the platform nor the checkout can fill (empty = usable). */
	public static function needs( array $t ) {
		$labels = array(
			'name'          => __( 'customer name', 'robo-call-pakistan' ),
			'order'         => __( 'order number', 'robo-call-pakistan' ),
			'url'           => __( 'verification link', 'robo-call-pakistan' ),
			'support_phone' => __( 'support number in your business profile', 'robo-call-pakistan' ),
			'website'       => __( 'website in your business profile', 'robo-call-pakistan' ),
		);
		$out = array();
		foreach ( isset( $t['needs'] ) ? (array) $t['needs'] : array() as $n ) {
			if ( 'app' !== $n && 'code' !== $n ) {
				$out[] = isset( $labels[ $n ] ) ? $labels[ $n ] : $n;
			}
		}
		return $out;
	}

	public static function required_for( $payment_method ) {
		if ( ! self::active() ) {
			return false;
		}
		$c = self::cfg();
		return 'all' === $c['mode'] || ( 'cod' === $c['mode'] && 'cod' === $payment_method );
	}

	// ------------------------------------------------------------------ storefront

	public static function enqueue() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_order_received_page() || ! self::active() ) {
			return;
		}
		$c = self::cfg();
		wp_enqueue_style( 'rcwc-otp', RCWC_URL . 'assets/otp.css', array(), RCWC_VERSION );
		wp_enqueue_script( 'rcwc-otp', RCWC_URL . 'assets/otp.js', array(), RCWC_VERSION, true );
		wp_localize_script(
			'rcwc-otp',
			'RCWC_OTP',
			array(
				'ajax'     => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'rcwc_otp' ),
				'mode'     => $c['mode'],
				'length'   => (int) $c['length'],
				'verified' => self::session_verified_phone(),
				'i18n'     => array(
					'title'     => __( 'Verify your mobile number', 'robo-call-pakistan' ),
					'hint'      => 'cod' === $c['mode'] ? __( 'Cash on delivery orders need a quick SMS code check.', 'robo-call-pakistan' ) : __( 'We send a code by SMS to confirm your number.', 'robo-call-pakistan' ),
					'send'      => __( 'Send code', 'robo-call-pakistan' ),
					'resend'    => __( 'Send a new code', 'robo-call-pakistan' ),
					/* translators: %s: seconds until a new code can be requested */
					'wait'      => __( 'New code in %ss', 'robo-call-pakistan' ),
					'code'      => __( 'Code from SMS', 'robo-call-pakistan' ),
					'verify'    => __( 'Verify', 'robo-call-pakistan' ),
					'sending'   => __( 'Sending…', 'robo-call-pakistan' ),
					'checking'  => __( 'Checking…', 'robo-call-pakistan' ),
					/* translators: %s: the customer's mobile number */
					'sent'      => __( 'Code sent to %s. It is valid for a few minutes.', 'robo-call-pakistan' ),
					'ok'        => __( 'Number verified', 'robo-call-pakistan' ),
					'nophone'   => __( 'Enter your mobile number first.', 'robo-call-pakistan' ),
					'error'     => __( 'Something went wrong. Please try again.', 'robo-call-pakistan' ),
				),
			)
		);
	}

	public static function classic_box() {
		if ( self::active() ) {
			echo '<div id="rcwc-otp-slot"></div>';
		}
	}

	private static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	private static function session() {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return null;
		}
		if ( ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}
		return WC()->session;
	}

	public static function session_verified_phone() {
		$s = function_exists( 'WC' ) && WC()->session ? WC()->session->get( 'rcwc_otp' ) : null;
		return is_array( $s ) && ! empty( $s['verified_phone'] ) && (int) $s['verified_at'] > time() - self::VERIFIED_FOR ? $s['verified_phone'] : '';
	}

	/** This store's domain as an OTP {{website}} value (public domains only; staging and local sites use the business website). */
	private static function website() {
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$host = preg_replace( '/^www\./', '', $host );
		return ( preg_match( '/^[a-z0-9-]+(\.[a-z0-9-]+)*\.[a-z]{2,}$/', $host ) && strlen( $host ) <= 40 ) ? $host : '';
	}

	/** Store name as an OTP {{app}} value (letters first, 30 characters); empty lets the platform use the business name. */
	private static function app_name() {
		$n = preg_replace( "/[^A-Za-z0-9 .&'-]/", '', RCWC_Orders::store_name() );
		$n = trim( preg_replace( '/^[^A-Za-z]+/', '', (string) $n ) );
		return mb_substr( $n, 0, 30 );
	}

	public static function ajax_send() {
		if ( ! check_ajax_referer( 'rcwc_otp', 'nonce', false ) || ! self::active() ) {
			wp_send_json_error( array( 'message' => __( 'Please reload the page and try again.', 'robo-call-pakistan' ) ), 403 );
		}
		if ( ! WC()->cart || WC()->cart->is_empty() ) {
			wp_send_json_error( array( 'message' => __( 'Your cart is empty.', 'robo-call-pakistan' ) ), 400 );
		}
		$ip   = self::client_ip();
		$rate = 'rcwc_otp_ip_' . md5( $ip );
		$n    = (int) get_transient( $rate );
		if ( $n >= self::IP_PER_HOUR ) {
			wp_send_json_error( array( 'message' => __( 'Too many codes requested. Please try again later.', 'robo-call-pakistan' ) ), 429 );
		}
		$phone = RCWC_Orders::normalize_phone( isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '' );
		if ( '' === $phone ) {
			wp_send_json_error( array( 'message' => __( 'Enter a valid Pakistani mobile number, e.g. 03001234567.', 'robo-call-pakistan' ) ), 422 );
		}
		set_transient( $rate, $n + 1, HOUR_IN_SECONDS );
		$c      = self::cfg();
		$values = array();
		if ( '' !== self::app_name() ) {
			$values['app'] = self::app_name();
		}
		if ( '' !== self::website() ) {
			$values['website'] = self::website(); // this store's domain, so the SMS names the shop the customer is on
		}
		$r = RCWC_API::post(
			'/otp/send',
			array(
				'phone'           => $phone,
				'sender'          => $c['sender'],
				'otp_template_id' => (int) $c['template_id'],
				'length'          => (int) $c['length'],
				'expires_in'      => (int) $c['expires'] * 60,
				'reference'       => 'wc-checkout',
				'client_ip'       => $ip,
				'values'          => $values,
			)
		);
		$sess = self::session();
		if ( $r['ok'] ) {
			// shown in Call & SMS logs as "Checkout OTP" (the code itself is never stored here or on the platform)
			$log_id = RCWC_Log::add(
				array(
					'channel'      => 'sms',
					'source'       => 'otp',
					'phone'        => $phone,
					'platform_id'  => isset( $r['data']['message_id'] ) ? sanitize_text_field( (string) $r['data']['message_id'] ) : null,
					'status'       => 'submitted',
					'action_taken' => 'otp: sent',
				)
			);
			$sess->set( 'rcwc_otp', array( 'id' => $r['data']['id'], 'phone' => $phone, 'sent_at' => time(), 'log_id' => $log_id ) );
			wp_send_json_success(
				array(
					'phone'        => RCWC_Orders::display_phone( $phone ),
					'resend_after' => isset( $r['data']['resend_after'] ) ? (int) $r['data']['resend_after'] : 60,
				)
			);
		}
		$status = (int) $r['status'];
		if ( 429 === $status ) {
			$wait = is_array( $r['data'] ) && isset( $r['data']['error']['retry_after'] ) ? (int) $r['data']['error']['retry_after'] : 60;
			wp_send_json_error( array( 'message' => $r['error'], 'retry_after' => $wait ), 429 );
		}
		if ( 422 === $status && is_array( $r['data'] ) && isset( $r['data']['errors']['phone'] ) ) {
			wp_send_json_error( array( 'message' => __( 'We could not send a code to this number. Please check it.', 'robo-call-pakistan' ) ), 422 );
		}
		// platform down, no balance, approved message withdrawn…: never block the sale, tell the store
		$log_id = RCWC_Log::add(
			array(
				'channel'      => 'sms',
				'source'       => 'otp',
				'phone'        => $phone,
				'status'       => 'failed',
				'error'        => mb_substr( (string) $r['error'], 0, 250 ),
				'action_taken' => 'otp: not available, order allowed',
			)
		);
		$sess->set( 'rcwc_otp', array( 'unavailable_phone' => $phone, 'at' => time(), 'log_id' => $log_id ) );
		update_option(
			'rcwc_otp_issue',
			array(
				'at'    => time(),
				'error' => mb_substr( (string) $r['error'], 0, 200 ),
				'code'  => (string) $r['code'],
			),
			false
		);
		wp_send_json_success(
			array(
				'unavailable' => true,
				'message'     => __( 'Verification is not available right now. You can place your order.', 'robo-call-pakistan' ),
			)
		);
	}

	public static function ajax_verify() {
		if ( ! check_ajax_referer( 'rcwc_otp', 'nonce', false ) || ! self::active() ) {
			wp_send_json_error( array( 'message' => __( 'Please reload the page and try again.', 'robo-call-pakistan' ) ), 403 );
		}
		$code = isset( $_POST['code'] ) ? preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['code'] ) ) ) : '';
		$sess = self::session();
		$st   = $sess ? $sess->get( 'rcwc_otp' ) : null;
		if ( ! is_array( $st ) || empty( $st['id'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Ask for a code first.', 'robo-call-pakistan' ) ), 400 );
		}
		if ( strlen( $code ) < 4 ) {
			wp_send_json_error( array( 'message' => __( 'Enter the code from the SMS.', 'robo-call-pakistan' ) ), 422 );
		}
		$r = RCWC_API::post( '/otp/verify', array( 'id' => $st['id'], 'code' => $code ) );
		if ( $r['ok'] && ! empty( $r['data']['verified'] ) ) {
			if ( ! empty( $st['log_id'] ) ) {
				RCWC_Log::update( (int) $st['log_id'], array( 'action_taken' => 'otp: verified' ) );
			}
			$sess->set( 'rcwc_otp', array( 'verified_phone' => $st['phone'], 'verified_at' => time(), 'id' => $st['id'], 'log_id' => isset( $st['log_id'] ) ? (int) $st['log_id'] : 0 ) );
			wp_send_json_success( array( 'phone' => RCWC_Orders::display_phone( $st['phone'] ) ) );
		}
		$left = is_array( $r['data'] ) && isset( $r['data']['error']['attempts_left'] ) ? (int) $r['data']['error']['attempts_left'] : null;
		if ( ! empty( $st['log_id'] ) && in_array( $r['code'], array( 'expired', 'too_many_attempts' ), true ) ) {
			RCWC_Log::update( (int) $st['log_id'], array( 'action_taken' => 'expired' === $r['code'] ? 'otp: code expired' : 'otp: too many wrong codes' ) );
		}
		$msg  = $r['status'] ? $r['error'] : __( 'Could not check the code. Please try again.', 'robo-call-pakistan' );
		if ( 'invalid_code' === $r['code'] && null !== $left ) {
			/* translators: %d: tries left */
			$msg = sprintf( _n( 'That code is not right. %d try left.', 'That code is not right. %d tries left.', $left, 'robo-call-pakistan' ), $left );
		}
		wp_send_json_error(
			array(
				'message'  => $msg,
				'new_code' => in_array( $r['code'], array( 'expired', 'too_many_attempts', 'superseded', 'already_verified' ), true ),
			),
			422
		);
	}

	// ------------------------------------------------------------------ enforcement

	/** @return string '' when fine, else the error to show */
	private static function problem( $payment_method, $billing_phone ) {
		if ( ! self::required_for( $payment_method ) ) {
			return '';
		}
		$phone = RCWC_Orders::normalize_phone( (string) $billing_phone );
		$st    = function_exists( 'WC' ) && WC()->session ? WC()->session->get( 'rcwc_otp' ) : null;
		if ( '' !== $phone && is_array( $st ) ) {
			if ( ! empty( $st['verified_phone'] ) && $st['verified_phone'] === $phone && (int) $st['verified_at'] > time() - self::VERIFIED_FOR ) {
				return '';
			}
			if ( ! empty( $st['unavailable_phone'] ) && $st['unavailable_phone'] === $phone && (int) $st['at'] > time() - self::VERIFIED_FOR ) {
				return ''; // service unavailable: let the order through (noted on the order)
			}
		}
		return __( 'Please verify your mobile number with the SMS code before placing the order.', 'robo-call-pakistan' );
	}

	public static function classic_validate( $data, $errors ) {
		$msg = self::problem( isset( $data['payment_method'] ) ? $data['payment_method'] : '', isset( $data['billing_phone'] ) ? $data['billing_phone'] : '' );
		if ( '' !== $msg ) {
			$errors->add( 'rcwc_otp', $msg );
		}
	}

	/**
	 * Block checkout: runs before the order is placed.
	 *
	 * @param WC_Order        $order   Draft order.
	 * @param WP_REST_Request $request Checkout request.
	 */
	public static function blocks_validate( $order, $request ) {
		$pm    = (string) $request->get_param( 'payment_method' );
		$bill  = (array) $request->get_param( 'billing_address' );
		$phone = isset( $bill['phone'] ) && '' !== $bill['phone'] ? $bill['phone'] : $order->get_billing_phone();
		$msg   = self::problem( $pm, $phone );
		if ( '' !== $msg && class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'rcwc_otp_required', $msg, 400 ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
	}

	public static function mark_order_id( $order_id ) {
		$o = wc_get_order( $order_id );
		if ( $o ) {
			self::mark_order( $o );
		}
	}

	public static function mark_order( $order ) {
		if ( ! self::required_for( $order->get_payment_method() ) ) {
			return;
		}
		$st    = WC()->session ? WC()->session->get( 'rcwc_otp' ) : null;
		$phone = RCWC_Orders::normalize_phone( $order->get_billing_phone() );
		if ( is_array( $st ) && ! empty( $st['log_id'] ) ) {
			RCWC_Log::update( (int) $st['log_id'], array( 'order_id' => $order->get_id() ) );
		}
		if ( is_array( $st ) && ! empty( $st['verified_phone'] ) && $st['verified_phone'] === $phone ) {
			$order->update_meta_data( '_rcwc_otp', 'verified' );
			$order->add_order_note( sprintf( /* translators: %s phone */ __( 'Robo Call: mobile number %s verified by OTP at checkout.', 'robo-call-pakistan' ), RCWC_Orders::display_phone( $phone ) ) );
		} elseif ( is_array( $st ) && ! empty( $st['unavailable_phone'] ) ) {
			$order->update_meta_data( '_rcwc_otp', 'skipped' );
			$order->add_order_note( __( 'Robo Call: OTP verification was not available when this order was placed, so the number is NOT verified.', 'robo-call-pakistan' ) );
		}
		$order->save_meta_data();
	}

	// ------------------------------------------------------------------ settings (admin)

	public static function settings_section( array $s, $b ) {
		$c       = self::cfg();
		$senders = $b && ! empty( $b['otp'] ) ? (array) $b['otp'] : array();
		$issue   = get_option( 'rcwc_otp_issue' );
		?>
		<section class="rcwc-card" id="otp">
			<h3><?php esc_html_e( 'Checkout phone verification (OTP)', 'robo-call-pakistan' ); ?></h3>
			<p class="rcwc-muted"><?php esc_html_e( 'Customers confirm their mobile number with an SMS code before placing the order. Stops fake cash-on-delivery orders. The code is created, sent from your OTP short code and checked by Robo Call Pakistan; each code uses your transactional SMS balance.', 'robo-call-pakistan' ); ?></p>
			<?php if ( ! $senders ) : ?>
				<?php $st = isset( $b['otp_status']['state'] ) ? $b['otp_status']['state'] : 'none'; ?>
				<div class="rcwc-alert rcwc-alert--info">
					<?php
					if ( 'applied' === $st ) {
						esc_html_e( 'Your OTP short code application is in progress. Checkout OTP can be turned on once it is approved.', 'robo-call-pakistan' );
					} elseif ( 'no_messages' === $st ) {
						esc_html_e( 'Your short code is approved. Our team is adding its operator-approved OTP messages; you can turn this on after that.', 'robo-call-pakistan' );
					} elseif ( 'suspended' === $st ) {
						esc_html_e( 'Your OTP short code is suspended (usually an unpaid monthly invoice).', 'robo-call-pakistan' );
					} else {
						esc_html_e( 'OTP codes are sent from your own OTP short code, which must be approved and assigned to your account first.', 'robo-call-pakistan' );
					}
					?>
					<a href="<?php echo esc_url( isset( $b['links']['short_code'] ) ? $b['links']['short_code'] : RCWC_PLATFORM_URL . '/app/sms-masks?apply=short_code' ); ?>" target="_blank" rel="noopener"><?php echo esc_html( in_array( $st, array( 'applied', 'no_messages', 'suspended' ), true ) ? __( 'Open on the platform', 'robo-call-pakistan' ) : __( 'Apply for an OTP short code', 'robo-call-pakistan' ) ); ?> ↗</a>
				</div>
			<?php else : ?>
				<?php if ( is_array( $issue ) && ! empty( $issue['at'] ) && $issue['at'] > time() - DAY_IN_SECONDS && 'off' !== $c['mode'] ) : ?>
					<div class="rcwc-alert rcwc-alert--warning">
						<?php /* translators: 1: time ago 2: error */ echo esc_html( sprintf( __( 'OTP could not be sent %1$s ago (%2$s). Orders were let through without verification.', 'robo-call-pakistan' ), human_time_diff( $issue['at'] ), $issue['error'] ) ); ?>
					</div>
				<?php endif; ?>
				<div class="rcwc-fields rcwc-fields--2">
					<label class="rcwc-field"><span><?php esc_html_e( 'Ask for OTP on', 'robo-call-pakistan' ); ?></span>
						<select name="otp[mode]">
							<option value="off" <?php selected( $c['mode'], 'off' ); ?>><?php esc_html_e( 'Off', 'robo-call-pakistan' ); ?></option>
							<option value="cod" <?php selected( $c['mode'], 'cod' ); ?>><?php esc_html_e( 'Cash on delivery orders (recommended)', 'robo-call-pakistan' ); ?></option>
							<option value="all" <?php selected( $c['mode'], 'all' ); ?>><?php esc_html_e( 'All orders', 'robo-call-pakistan' ); ?></option>
						</select></label>
					<label class="rcwc-field"><span><?php esc_html_e( 'OTP message (approved)', 'robo-call-pakistan' ); ?></span>
						<select name="otp[pick]">
							<?php foreach ( $senders as $sd ) : ?>
								<optgroup label="<?php echo esc_attr( sprintf( /* translators: %s short code */ __( 'Short code %s', 'robo-call-pakistan' ), $sd['sender'] ) ); ?>">
								<?php if ( empty( $sd['templates'] ) ) : ?>
									<option value="" disabled><?php esc_html_e( 'No approved OTP message yet', 'robo-call-pakistan' ); ?></option>
								<?php endif; ?>
								<?php foreach ( (array) $sd['templates'] as $t ) : ?>
									<?php $needs = self::needs( $t ); ?>
									<option value="<?php echo esc_attr( $sd['sender'] . '|' . $t['id'] ); ?>" <?php selected( $c['sender'] . '|' . $c['template_id'], $sd['sender'] . '|' . $t['id'] ); ?> <?php disabled( (bool) $needs ); ?>><?php echo esc_html( mb_strimwidth( $t['body'], 0, 90, '…' ) . ( $needs ? ' — ' . sprintf( /* translators: %s: values */ __( 'needs %s', 'robo-call-pakistan' ), implode( ', ', $needs ) ) : '' ) ); ?></option>
								<?php endforeach; ?>
								</optgroup>
							<?php endforeach; ?>
						</select>
						<small><?php esc_html_e( '{{app}} is your store name and {{website}} this store\'s domain; the support number comes from your business profile on the platform. Messages that need an order number or link can\'t be used at checkout.', 'robo-call-pakistan' ); ?></small></label>
					<label class="rcwc-field"><span><?php esc_html_e( 'Code length', 'robo-call-pakistan' ); ?></span>
						<select name="otp[length]"><?php foreach ( array( 4, 5, 6 ) as $l ) : ?><option value="<?php echo (int) $l; ?>" <?php selected( (int) $c['length'], $l ); ?>><?php echo esc_html( sprintf( /* translators: %d digits */ __( '%d digits', 'robo-call-pakistan' ), $l ) ); ?></option><?php endforeach; ?></select></label>
					<label class="rcwc-field"><span><?php esc_html_e( 'Code valid for', 'robo-call-pakistan' ); ?></span>
						<select name="otp[expires]"><?php foreach ( array( 3, 5, 10 ) as $m ) : ?><option value="<?php echo (int) $m; ?>" <?php selected( (int) $c['expires'], $m ); ?>><?php echo esc_html( sprintf( /* translators: %d minutes */ __( '%d minutes', 'robo-call-pakistan' ), $m ) ); ?></option><?php endforeach; ?></select></label>
				</div>
				<p class="rcwc-muted rcwc-small"><?php esc_html_e( 'Limits: one code per number per minute, 5 per hour; 5 wrong tries end a code. If the OTP service is unavailable, orders are not blocked: they get an "OTP not verified" note.', 'robo-call-pakistan' ); ?></p>
			<?php endif; ?>
		</section>
		<?php
	}

	public static function sanitize_settings( array $in ) {
		$pick = isset( $in['pick'] ) ? (string) $in['pick'] : '';
		list( $sender, $tid ) = false !== strpos( $pick, '|' ) ? explode( '|', $pick, 2 ) : array( '', 0 );
		return array(
			'mode'        => isset( $in['mode'] ) && in_array( $in['mode'], array( 'off', 'cod', 'all' ), true ) ? $in['mode'] : 'off',
			'sender'      => mb_substr( preg_replace( '/\D/', '', $sender ), 0, 8 ),
			'template_id' => absint( $tid ),
			'length'      => isset( $in['length'] ) ? max( 4, min( 6, (int) $in['length'] ) ) : 6,
			'expires'     => isset( $in['expires'] ) && in_array( (int) $in['expires'], array( 3, 5, 10 ), true ) ? (int) $in['expires'] : 5,
		);
	}
}
