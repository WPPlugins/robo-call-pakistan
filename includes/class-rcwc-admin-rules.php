<?php
/**
 * Automations screens: list, editor (call + SMS per order status), starter templates and test sends.
 *
 * @package RoboCallWooCommerce
 */

defined( 'ABSPATH' ) || exit;

class RCWC_Admin_Rules {

	public static function init() {
		add_action( 'admin_post_rcwc_save_rule', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_rcwc_rule_action', array( __CLASS__, 'action' ) );
		add_action( 'admin_post_rcwc_starter', array( __CLASS__, 'save_starter' ) );
		add_action( 'admin_post_rcwc_test', array( __CLASS__, 'test' ) );
		add_action( 'wp_ajax_rcwc_test_status', array( __CLASS__, 'test_status' ) );
	}

	/** Capability check for every action; each action then verifies its own nonce with check_admin_referer(). */
	private static function guard() {
		if ( ! current_user_can( RCWC_Admin::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'robo-call-pakistan' ) );
		}
	}

	// ------------------------------------------------------------------ list

	public static function page() {
		if ( ! RCWC_Settings::is_connected() ) {
			RCWC_Admin::page_setup();
			return;
		}
		$edit = isset( $_GET['edit'] ) ? sanitize_key( $_GET['edit'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( '' !== $edit ) {
			self::editor( 'new' === $edit ? null : RCWC_Automations::rule( $edit ) );
			return;
		}
		$rules = RCWC_Settings::rules();
		add_action(
			'rcwc_page_actions_robocall-automations',
			function () {
				echo '<a class="rcwc-btn rcwc-btn--primary" href="' . esc_url( admin_url( 'admin.php?page=robocall-automations&edit=new' ) ) . '">+ ' . esc_html__( 'New automation', 'robo-call-pakistan' ) . '</a>';
			}
		);
		RCWC_Admin::header( 'robocall-automations', __( 'Automations', 'robo-call-pakistan' ), __( 'Calls and SMS that go out by themselves when an order is placed or changes status.', 'robo-call-pakistan' ) );
		if ( ! $rules ) {
			echo '<div class="rcwc-card rcwc-empty"><div class="rcwc-empty__icon" aria-hidden="true">⚡</div><h3>' . esc_html__( 'No automations yet', 'robo-call-pakistan' ) . '</h3><p>' . esc_html__( 'Start with a COD confirmation call: customers press 1 to confirm or 2 to cancel, and the order updates itself.', 'robo-call-pakistan' ) . '</p><a class="rcwc-btn rcwc-btn--primary" href="' . esc_url( admin_url( 'admin.php?page=robocall-setup&step=automation' ) ) . '">' . esc_html__( 'Use a starter', 'robo-call-pakistan' ) . '</a> <a class="rcwc-btn" href="' . esc_url( admin_url( 'admin.php?page=robocall-automations&edit=new' ) ) . '">' . esc_html__( 'Build from scratch', 'robo-call-pakistan' ) . '</a></div>';
			RCWC_Admin::footer();
			return;
		}
		echo '<div class="rcwc-rules">';
		foreach ( $rules as $r ) {
			$on   = ! empty( $r['enabled'] );
			$base = admin_url( 'admin-post.php?action=rcwc_rule_action&rule=' . rawurlencode( $r['id'] ) );
			echo '<article class="rcwc-card rcwc-rule' . ( $on ? '' : ' is-off' ) . '">';
			echo '<div class="rcwc-rule__main"><div class="rcwc-rule__trigger">' . esc_html( RCWC_Automations::trigger_label( $r['trigger'] ) ) . ( 'any' !== $r['payment'] ? ' · ' . esc_html( 'cod' === $r['payment'] ? __( 'COD only', 'robo-call-pakistan' ) : __( 'Prepaid only', 'robo-call-pakistan' ) ) : '' ) . ( $r['delay'] ? ' · ' . esc_html( sprintf( /* translators: %d minutes */ __( 'after %d min', 'robo-call-pakistan' ), $r['delay'] ) ) : '' ) . '</div>';
			echo '<h3><a href="' . esc_url( admin_url( 'admin.php?page=robocall-automations&edit=' . rawurlencode( $r['id'] ) ) ) . '">' . esc_html( $r['name'] ) . '</a></h3>';
			echo '<div class="rcwc-rule__does">';
			if ( ! empty( $r['call']['enabled'] ) ) {
				$v = RCWC_Automations::voice( (int) $r['call']['voice_id'] );
				echo '<span class="rcwc-chan rcwc-chan--call">' . esc_html__( 'Call', 'robo-call-pakistan' ) . '</span> ' . esc_html( $v ? $v['name'] : __( 'voice not available', 'robo-call-pakistan' ) );
				$keys = array_filter( (array) $r['call']['keys'] );
				if ( $keys ) {
					$st = RCWC_Orders::statuses();
					$k  = array();
					foreach ( $keys as $key => $act ) {
						$k[] = $key . ' → ' . ( 0 === strpos( $act, 'status:' ) ? ( isset( $st[ substr( $act, 7 ) ] ) ? $st[ substr( $act, 7 ) ] : substr( $act, 7 ) ) : __( 'note', 'robo-call-pakistan' ) );
					}
					echo ' <span class="rcwc-muted">(' . esc_html( implode( ', ', $k ) ) . ')</span>';
				}
				if ( ! $v ) {
					echo ' <span class="rcwc-badge rcwc-badge--red">' . esc_html__( 'Fix', 'robo-call-pakistan' ) . '</span>';
				}
				echo '<br>';
			}
			if ( ! empty( $r['sms']['enabled'] ) ) {
				echo '<span class="rcwc-chan rcwc-chan--sms">SMS</span> ' . esc_html( $r['sms']['mask'] ) . ' <span class="rcwc-muted">(' . esc_html( 'marketing' === $r['sms']['purpose'] ? __( 'marketing', 'robo-call-pakistan' ) : __( 'approved template', 'robo-call-pakistan' ) ) . ')</span>';
			}
			echo '</div></div><div class="rcwc-rule__side">';
			echo '<a class="rcwc-toggle' . ( $on ? ' is-on' : '' ) . '" role="switch" aria-checked="' . ( $on ? 'true' : 'false' ) . '" href="' . esc_url( wp_nonce_url( $base . '&do=toggle', 'rcwc_rule_action' ) ) . '"><span class="screen-reader-text">' . esc_html( $on ? __( 'Switch off', 'robo-call-pakistan' ) : __( 'Switch on', 'robo-call-pakistan' ) ) . '</span></a>';
			echo '<div class="rcwc-rule__links"><a href="' . esc_url( admin_url( 'admin.php?page=robocall-automations&edit=' . rawurlencode( $r['id'] ) ) ) . '">' . esc_html__( 'Edit', 'robo-call-pakistan' ) . '</a> · <a href="' . esc_url( wp_nonce_url( $base . '&do=duplicate', 'rcwc_rule_action' ) ) . '">' . esc_html__( 'Duplicate', 'robo-call-pakistan' ) . '</a> · <a class="rcwc-danger" data-confirm="' . esc_attr__( 'Delete this automation?', 'robo-call-pakistan' ) . '" href="' . esc_url( wp_nonce_url( $base . '&do=delete', 'rcwc_rule_action' ) ) . '">' . esc_html__( 'Delete', 'robo-call-pakistan' ) . '</a></div>';
			echo '</div></article>';
		}
		echo '</div>';
		echo '<p class="rcwc-muted rcwc-small">' . esc_html__( 'Each automation runs once per order. Use the order screen or the orders-list bulk actions to send again.', 'robo-call-pakistan' ) . '</p>';
		RCWC_Admin::footer();
	}

	public static function action() {
		self::guard();
		check_admin_referer( 'rcwc_rule_action' );
		$id    = isset( $_GET['rule'] ) ? sanitize_key( $_GET['rule'] ) : '';
		$do    = isset( $_GET['do'] ) ? sanitize_key( $_GET['do'] ) : '';
		$rules = RCWC_Settings::rules();
		foreach ( $rules as $i => $r ) {
			if ( $r['id'] !== $id ) {
				continue;
			}
			if ( 'toggle' === $do ) {
				$rules[ $i ]['enabled'] = empty( $r['enabled'] );
			} elseif ( 'delete' === $do ) {
				unset( $rules[ $i ] );
			} elseif ( 'duplicate' === $do ) {
				$copy            = $r;
				$copy['id']      = 'r' . strtolower( wp_generate_password( 8, false, false ) );
				$copy['name']    = $r['name'] . ' ' . __( '(copy)', 'robo-call-pakistan' );
				$copy['enabled'] = false;
				$rules[]         = $copy;
			}
		}
		RCWC_Settings::save_rules( $rules );
		wp_safe_redirect( admin_url( 'admin.php?page=robocall-automations' ) );
		exit;
	}

	// ------------------------------------------------------------------ editor

	private static function editor( $rule ) {
		$b        = RCWC_API::bootstrap();
		$voices   = $b && ! empty( $b['voices'] ) ? $b['voices'] : array();
		$senders  = $b && ! empty( $b['senders'] ) ? $b['senders'] : array();
		$tpls     = $b && ! empty( $b['sms_templates'] ) ? $b['sms_templates'] : array();
		$statuses = RCWC_Orders::statuses();
		$new      = null === $rule;
		$r        = $rule ? $rule : RCWC_Automations::sanitize_rule(
			array(
				'name'    => '',
				'enabled' => 1,
				'trigger' => 'new_order',
				'call'    => array(
					'enabled'  => 1,
					'outcomes' => array( 'no_input' => 'status:rcpk-noaction', 'not_reached' => 'status:rcpk-pending' ),
				),
			)
		);
		if ( $new ) {
			$r['id'] = '';
			$preset  = isset( $_GET['preset'] ) ? sanitize_key( wp_unslash( $_GET['preset'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
			if ( in_array( $preset, array( 'tracking', 'order_sms' ), true ) ) {
				// guided setup: an SMS-only rule, shared/marketing sender first (free text), else brand sender + template
				$mkt = array_values(
					array_filter(
						$senders,
						function ( $m ) {
							return 'marketing' === $m['purpose'];
						}
					)
				);
				usort(
					$mkt,
					function ( $a, $c ) {
						return (int) ! empty( $c['shared'] ) - (int) ! empty( $a['shared'] );
					}
				);
				$trx = array_values(
					array_filter(
						$senders,
						function ( $m ) {
							return 'transactional' === $m['purpose'];
						}
					)
				);
				$use_trx         = ! $mkt && $trx;
				$r['name']       = 'tracking' === $preset ? __( 'SMS: parcel shipped with tracking', 'robo-call-pakistan' ) : __( 'SMS: order confirmed', 'robo-call-pakistan' );
				$r['trigger']    = 'tracking' === $preset ? 'tracking' : 'status:processing';
				$r['call']['enabled'] = false;
				$r['sms']        = array(
					'enabled'     => true,
					'mask'        => $mkt ? $mkt[0]['mask'] : ( $trx ? $trx[0]['mask'] : '' ),
					'purpose'     => $use_trx ? 'transactional' : 'marketing',
					'template_id' => '',
					'body'        => $use_trx ? '' : ( 'tracking' === $preset ? self::default_tracking_text() : self::default_alert_text() ),
				);
			}
		}
		$settings = RCWC_Settings::get();
		RCWC_Admin::header( 'robocall-automations', $new ? __( 'New automation', 'robo-call-pakistan' ) : $r['name'], __( 'Choose when it runs, then what to send. Calls and SMS use your approved voices and senders.', 'robo-call-pakistan' ) );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="rcwc-form rcwc-editor" data-rule="<?php echo esc_attr( wp_json_encode( $r ) ); ?>">
			<input type="hidden" name="action" value="rcwc_save_rule">
			<input type="hidden" name="rule[id]" value="<?php echo esc_attr( $r['id'] ); ?>">
			<?php wp_nonce_field( 'rcwc_save_rule' ); ?>
			<div class="rcwc-cols">
				<div class="rcwc-col rcwc-col--main">
					<section class="rcwc-card">
						<div class="rcwc-card__head"><h3><span class="rcwc-num">1</span><?php esc_html_e( 'When', 'robo-call-pakistan' ); ?></h3>
							<label class="rcwc-switch"><input type="checkbox" name="rule[enabled]" value="1" <?php checked( ! empty( $r['enabled'] ) ); ?>><span class="rcwc-switch__ui" aria-hidden="true"></span><span><?php esc_html_e( 'On', 'robo-call-pakistan' ); ?></span></label></div>
						<div class="rcwc-fields rcwc-fields--2">
							<label class="rcwc-field rcwc-field--wide"><span><?php esc_html_e( 'Name', 'robo-call-pakistan' ); ?></span>
								<input type="text" name="rule[name]" required maxlength="80" value="<?php echo esc_attr( $r['name'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. COD confirmation call', 'robo-call-pakistan' ); ?>"></label>
							<label class="rcwc-field"><span><?php esc_html_e( 'Trigger', 'robo-call-pakistan' ); ?></span>
								<select name="rule[trigger]">
									<option value="new_order" <?php selected( $r['trigger'], 'new_order' ); ?>><?php esc_html_e( 'A new order is placed', 'robo-call-pakistan' ); ?></option>
									<option value="tracking" <?php selected( $r['trigger'], 'tracking' ); ?>><?php esc_html_e( 'Courier tracking number is added', 'robo-call-pakistan' ); ?></option>
									<optgroup label="<?php esc_attr_e( 'Order status changes to…', 'robo-call-pakistan' ); ?>">
										<?php foreach ( $statuses as $slug => $label ) : ?>
											<option value="<?php echo esc_attr( 'status:' . $slug ); ?>" <?php selected( $r['trigger'], 'status:' . $slug ); ?>><?php echo esc_html( $label ); ?></option>
										<?php endforeach; ?>
									</optgroup>
								</select>
								<small><?php esc_html_e( 'Includes custom statuses added by other plugins. Tracking comes from your courier plugin (PostEx, Shipment Tracking…), see Settings → Courier tracking.', 'robo-call-pakistan' ); ?></small></label>
							<label class="rcwc-field"><span><?php esc_html_e( 'Orders', 'robo-call-pakistan' ); ?></span>
								<select name="rule[payment]">
									<option value="any" <?php selected( $r['payment'], 'any' ); ?>><?php esc_html_e( 'All payment methods', 'robo-call-pakistan' ); ?></option>
									<option value="cod" <?php selected( $r['payment'], 'cod' ); ?>><?php esc_html_e( 'Cash on delivery only', 'robo-call-pakistan' ); ?></option>
									<option value="prepaid" <?php selected( $r['payment'], 'prepaid' ); ?>><?php esc_html_e( 'Prepaid only (not COD)', 'robo-call-pakistan' ); ?></option>
								</select></label>
							<label class="rcwc-field"><span><?php esc_html_e( 'Wait before sending (minutes)', 'robo-call-pakistan' ); ?></span>
								<input type="number" name="rule[delay]" min="0" max="10080" value="<?php echo esc_attr( $r['delay'] ); ?>">
								<small><?php esc_html_e( '0 = right away. Skipped if the status changes while waiting.', 'robo-call-pakistan' ); ?></small></label>
						</div>
					</section>

					<section class="rcwc-card rcwc-channel" data-channel="call">
						<div class="rcwc-card__head"><h3><span class="rcwc-num">2</span><span class="rcwc-chan rcwc-chan--call"><?php esc_html_e( 'Call', 'robo-call-pakistan' ); ?></span> <?php esc_html_e( 'Automated voice call', 'robo-call-pakistan' ); ?></h3>
							<label class="rcwc-switch"><input type="checkbox" name="rule[call][enabled]" value="1" data-rcwc-section="call" <?php checked( ! empty( $r['call']['enabled'] ) ); ?>><span class="rcwc-switch__ui" aria-hidden="true"></span><span><?php esc_html_e( 'Send a call', 'robo-call-pakistan' ); ?></span></label></div>
						<div class="rcwc-channel__body" data-section="call">
							<?php if ( ! $voices ) : ?>
								<div class="rcwc-alert rcwc-alert--warning"><?php esc_html_e( 'Your account has no approved voice message yet. Upload a recording or create one with AI voice on the platform (approval takes 24–48 hours).', 'robo-call-pakistan' ); ?> <a href="<?php echo esc_url( isset( $b['links']['voices'] ) ? $b['links']['voices'] : RCWC_PLATFORM_URL . '/app/voice-templates' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Voice templates', 'robo-call-pakistan' ); ?> ↗</a></div>
							<?php endif; ?>
							<div class="rcwc-fields rcwc-fields--2">
								<label class="rcwc-field"><span><?php esc_html_e( 'Voice message', 'robo-call-pakistan' ); ?></span>
									<select name="rule[call][voice_id]" data-rcwc-voice>
										<option value=""><?php esc_html_e( 'Choose a voice…', 'robo-call-pakistan' ); ?></option>
										<?php foreach ( array( 'transactional' => __( 'Order & service calls', 'robo-call-pakistan' ), 'marketing' => __( 'Marketing calls', 'robo-call-pakistan' ) ) as $p => $plabel ) : ?>
											<optgroup label="<?php echo esc_attr( $plabel ); ?>">
											<?php foreach ( $voices as $v ) : ?>
												<?php if ( $v['purpose'] === $p ) : ?>
													<option value="<?php echo (int) $v['id']; ?>" <?php selected( (int) $r['call']['voice_id'], (int) $v['id'] ); ?>><?php echo esc_html( $v['name'] ); ?></option>
												<?php endif; ?>
											<?php endforeach; ?>
											</optgroup>
										<?php endforeach; ?>
									</select></label>
								<label class="rcwc-field"><span><?php esc_html_e( 'Retries if not answered', 'robo-call-pakistan' ); ?></span>
									<select name="rule[call][retries]">
										<option value="" <?php selected( (string) $r['call']['retries'], '' ); ?>><?php esc_html_e( 'Account default', 'robo-call-pakistan' ); ?><?php echo isset( $b['call_settings']['retries'] ) ? ' (' . (int) $b['call_settings']['retries'] . ')' : ''; ?></option>
										<?php for ( $i = 0; $i <= 3; $i++ ) : ?>
											<option value="<?php echo (int) $i; ?>" <?php selected( (string) $r['call']['retries'], (string) $i ); ?>><?php echo 0 === $i ? esc_html__( 'No retries', 'robo-call-pakistan' ) : esc_html( $i ); ?></option>
										<?php endfor; ?>
									</select>
									<small><?php esc_html_e( 'Retries are part of the same call. You pay only for answered calls.', 'robo-call-pakistan' ); ?></small></label>
							</div>
							<div class="rcwc-voiceinfo" data-rcwc-voiceinfo hidden></div>
							<h4 class="rcwc-h4"><?php esc_html_e( 'Fill the message with order details', 'robo-call-pakistan' ); ?></h4>
							<div data-rcwc-vars class="rcwc-maprows"></div>
							<h4 class="rcwc-h4"><?php esc_html_e( 'When the customer presses a key', 'robo-call-pakistan' ); ?></h4>
							<div data-rcwc-keys class="rcwc-maprows"></div>
							<h4 class="rcwc-h4"><?php esc_html_e( 'When no key is pressed', 'robo-call-pakistan' ); ?></h4>
							<div class="rcwc-maprows">
								<?php
								$outs = array(
									'no_input'    => array( __( 'Answered, no key pressed', 'robo-call-pakistan' ), __( 'checked when the call ends', 'robo-call-pakistan' ) ),
									'not_reached' => array( __( 'Not reached', 'robo-call-pakistan' ), __( 'no answer, busy or hung up, after the last retry', 'robo-call-pakistan' ) ),
								);
								foreach ( $outs as $ok => $ol ) :
									$cur = isset( $r['call']['outcomes'][ $ok ] ) ? $r['call']['outcomes'][ $ok ] : '';
									?>
									<div class="rcwc-maprow"><div class="rcwc-maprow__label"><?php echo esc_html( $ol[0] ); ?><small><?php echo esc_html( $ol[1] ); ?></small></div>
										<select name="rule[call][outcomes][<?php echo esc_attr( $ok ); ?>]" data-rcwc-action aria-label="<?php echo esc_attr( $ol[0] ); ?>"><?php self::action_options( $cur ); ?></select><span></span></div>
								<?php endforeach; ?>
							</div>
							<p class="rcwc-muted rcwc-small"><?php esc_html_e( 'Results arrive instantly and are re-checked 5, 10, 30 and 60 minutes after the call, so retries are followed through. The order is only moved if nobody changed it since the call.', 'robo-call-pakistan' ); ?></p>
						</div>
					</section>

					<section class="rcwc-card rcwc-channel" data-channel="sms">
						<div class="rcwc-card__head"><h3><span class="rcwc-num">3</span><span class="rcwc-chan rcwc-chan--sms">SMS</span> <?php esc_html_e( 'Text message', 'robo-call-pakistan' ); ?></h3>
							<label class="rcwc-switch"><input type="checkbox" name="rule[sms][enabled]" value="1" data-rcwc-section="sms" <?php checked( ! empty( $r['sms']['enabled'] ) ); ?>><span class="rcwc-switch__ui" aria-hidden="true"></span><span><?php esc_html_e( 'Send an SMS', 'robo-call-pakistan' ); ?></span></label></div>
						<div class="rcwc-channel__body" data-section="sms">
							<?php if ( ! $senders ) : ?>
								<div class="rcwc-alert rcwc-alert--warning"><?php esc_html_e( 'No approved SMS sender on your account yet.', 'robo-call-pakistan' ); ?> <a href="<?php echo esc_url( isset( $b['links']['senders'] ) ? $b['links']['senders'] : RCWC_PLATFORM_URL . '/app/sms-masks' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Sender IDs', 'robo-call-pakistan' ); ?> ↗</a></div>
							<?php endif; ?>
							<div class="rcwc-fields rcwc-fields--2">
								<label class="rcwc-field"><span><?php esc_html_e( 'Sender', 'robo-call-pakistan' ); ?></span>
									<select name="rule[sms][sender]" data-rcwc-sender>
										<option value=""><?php esc_html_e( 'Choose a sender…', 'robo-call-pakistan' ); ?></option>
										<?php foreach ( array( 'transactional' => __( 'Your brand sender: approved templates (transactional SMS balance)', 'robo-call-pakistan' ), 'marketing' => __( 'Shared / marketing sender: your own text (marketing SMS balance)', 'robo-call-pakistan' ) ) as $p => $plabel ) : ?>
											<optgroup label="<?php echo esc_attr( $plabel ); ?>">
											<?php foreach ( $senders as $m ) : ?>
												<?php if ( $m['purpose'] === $p ) : ?>
													<option value="<?php echo esc_attr( $p . '|' . $m['mask'] ); ?>" <?php selected( $r['sms']['purpose'] . '|' . $r['sms']['mask'], $p . '|' . $m['mask'] ); ?>><?php echo esc_html( $m['mask'] . ( ! empty( $m['shared'] ) ? ' (' . __( 'shared, pre-approved', 'robo-call-pakistan' ) . ')' : '' ) ); ?></option>
												<?php endif; ?>
											<?php endforeach; ?>
											</optgroup>
										<?php endforeach; ?>
									</select></label>
								<label class="rcwc-field" data-rcwc-sms="transactional"><span><?php esc_html_e( 'Approved template', 'robo-call-pakistan' ); ?></span>
									<select name="rule[sms][template_id]" data-rcwc-template>
										<option value=""><?php esc_html_e( 'Choose a template…', 'robo-call-pakistan' ); ?></option>
										<?php foreach ( $tpls as $t ) : ?>
											<option value="<?php echo esc_attr( $t['id'] ); ?>" <?php selected( $r['sms']['template_id'], $t['id'] ); ?>><?php echo esc_html( $t['name'] ); ?></option>
										<?php endforeach; ?>
									</select>
									<?php if ( ! $tpls ) : ?><small class="rcwc-warn"><?php esc_html_e( 'Order SMS must use a template approved on the platform (SMS templates).', 'robo-call-pakistan' ); ?></small><?php endif; ?>
								</label>
							</div>
							<div class="rcwc-smspreview" data-rcwc-sms="transactional" data-rcwc-tplpreview></div>
							<p class="rcwc-muted rcwc-small" data-rcwc-sms="marketing"><?php
							if ( $b && ! empty( $b['features']['shared_alerts'] ) ) {
								esc_html_e( 'Shared pre-approved sender: sent as an order alert, no template approval or marketing opt-in needed (numbers on DND are skipped). Uses your marketing SMS balance and goes out between 9 am and 9 pm; messages outside those hours wait until 9 am. Plain English only.', 'robo-call-pakistan' );
							} else {
								esc_html_e( 'Order alerts from a shared or marketing sender use your marketing SMS balance and go out between 9 am and 9 pm (messages outside those hours wait until 9 am). No template approval needed. Plain English only.', 'robo-call-pakistan' );
							}
							?></p>
							<label class="rcwc-field rcwc-field--wide" data-rcwc-sms="marketing"><span><?php esc_html_e( 'Message', 'robo-call-pakistan' ); ?></span>
								<textarea name="rule[sms][body]" rows="4" maxlength="1000" data-rcwc-counter placeholder="<?php esc_attr_e( 'Hi {{name}}, thanks for shopping at {{store_name}}! Use code SAVE10 on your next order.', 'robo-call-pakistan' ); ?>"><?php echo esc_textarea( $r['sms']['body'] ); ?></textarea></label>
							<p class="rcwc-muted rcwc-small" data-rcwc-sms="marketing"><?php esc_html_e( 'An SMS that uses {{tracking}} or {{tracking_url}} waits up to 2 hours for the courier to book the parcel, then sends.', 'robo-call-pakistan' ); ?></p>
							<p class="rcwc-muted rcwc-small"><?php esc_html_e( 'Placeholders filled from the order:', 'robo-call-pakistan' ); ?> <code>{{name}}</code> <code>{{order_id}}</code> <code>{{amount}}</code> <code>{{store_name}}</code> <code>{{city}}</code> <code>{{tracking}}</code> <code>{{tracking_url}}</code> <code>{{courier}}</code> <code>{{shipment_status}}</code> <code>{{status}}</code> <code>{{product}}</code> <code>{{meta.your_field}}</code></p>
						</div>
					</section>
				</div>
				<aside class="rcwc-col rcwc-col--side">
					<section class="rcwc-card rcwc-sticky-side">
						<h3><?php esc_html_e( 'Summary', 'robo-call-pakistan' ); ?></h3>
						<p class="rcwc-muted" data-rcwc-summary><?php echo esc_html( RCWC_Automations::trigger_label( $r['trigger'] ) . ' → ' . RCWC_Automations::describe( $r ) ); ?></p>
						<button type="submit" class="rcwc-btn rcwc-btn--primary rcwc-btn--block"><?php echo esc_html( $new ? __( 'Create automation', 'robo-call-pakistan' ) : __( 'Save changes', 'robo-call-pakistan' ) ); ?></button>
						<a class="rcwc-btn rcwc-btn--ghost rcwc-btn--block" href="<?php echo esc_url( admin_url( 'admin.php?page=robocall-automations' ) ); ?>"><?php esc_html_e( 'Cancel', 'robo-call-pakistan' ); ?></a>
						<?php if ( ! $new ) : ?>
							<hr>
							<h4 class="rcwc-h4"><?php esc_html_e( 'Send a test', 'robo-call-pakistan' ); ?></h4>
							<p class="rcwc-muted rcwc-small"><?php esc_html_e( 'Uses your latest order\'s details, sent only to your number. Save changes first.', 'robo-call-pakistan' ); ?></p>
							<label class="screen-reader-text" for="rcwc-test-phone"><?php esc_html_e( 'Your phone', 'robo-call-pakistan' ); ?></label>
							<input id="rcwc-test-phone" type="tel" form="rcwc-test-form" name="phone" value="<?php echo esc_attr( $settings['test_phone'] ); ?>" placeholder="03001234567" class="rcwc-input" required>
							<button type="submit" form="rcwc-test-form" class="rcwc-btn rcwc-btn--block"><?php esc_html_e( 'Send test to my phone', 'robo-call-pakistan' ); ?></button>
						<?php endif; ?>
					</section>
				</aside>
			</div>
		</form>
		<?php if ( ! $new ) : ?>
			<form id="rcwc-test-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="rcwc_test">
				<input type="hidden" name="rule" value="<?php echo esc_attr( $r['id'] ); ?>">
				<input type="hidden" name="back" value="editor">
				<?php wp_nonce_field( 'rcwc_test' ); ?>
			</form>
		<?php endif; ?>
		<?php
		RCWC_Admin::footer();
	}

	public static function save() {
		self::guard();
		check_admin_referer( 'rcwc_save_rule' );
		$in = isset( $_POST['rule'] ) && is_array( $_POST['rule'] ) ? map_deep( wp_unslash( $_POST['rule'] ), 'sanitize_textarea_field' ) : array(); // each field is then whitelisted/typed by sanitize_rule()
		if ( ! empty( $in['sms']['sender'] ) && false !== strpos( $in['sms']['sender'], '|' ) ) {
			list( $in['sms']['purpose'], $in['sms']['mask'] ) = explode( '|', $in['sms']['sender'], 2 );
		}
		$rule   = RCWC_Automations::sanitize_rule( $in );
		$errors = self::validate( $rule );
		if ( $errors ) {
			$rule['enabled'] = false;
		}
		$rules = RCWC_Settings::rules();
		$found = false;
		foreach ( $rules as $i => $r ) {
			if ( $r['id'] === $rule['id'] ) {
				$rules[ $i ] = $rule;
				$found       = true;
			}
		}
		if ( ! $found ) {
			$rules[] = $rule;
		}
		RCWC_Settings::save_rules( $rules );
		if ( $errors ) {
			RCWC_Connect::flash( 'warning', __( 'Saved but switched off:', 'robo-call-pakistan' ) . ' ' . implode( ' ', $errors ) );
			wp_safe_redirect( admin_url( 'admin.php?page=robocall-automations&edit=' . rawurlencode( $rule['id'] ) ) );
			exit;
		}
		RCWC_Connect::flash( 'success', __( 'Automation saved.', 'robo-call-pakistan' ) );
		wp_safe_redirect( admin_url( 'admin.php?page=robocall-automations' ) );
		exit;
	}

	/** Problems that would make every send fail. */
	private static function validate( array $rule ) {
		$e = array();
		if ( empty( $rule['call']['enabled'] ) && empty( $rule['sms']['enabled'] ) ) {
			$e[] = __( 'Turn on a call, an SMS or both.', 'robo-call-pakistan' );
		}
		if ( ! empty( $rule['call']['enabled'] ) ) {
			$v = RCWC_Automations::voice( (int) $rule['call']['voice_id'] );
			if ( ! $v ) {
				$e[] = __( 'Choose a voice message.', 'robo-call-pakistan' );
			} else {
				foreach ( (array) $v['variables'] as $var ) {
					if ( ! empty( $var['required'] ) && empty( $rule['call']['vars'][ $var['name'] ]['source'] ) ) {
						/* translators: %s variable label */
						$e[] = sprintf( __( 'Fill "%s" in the voice message.', 'robo-call-pakistan' ), $var['label'] ? $var['label'] : $var['name'] );
					}
				}
			}
		}
		if ( ! empty( $rule['sms']['enabled'] ) ) {
			if ( '' === $rule['sms']['mask'] ) {
				$e[] = __( 'Choose an SMS sender.', 'robo-call-pakistan' );
			} elseif ( 'transactional' === $rule['sms']['purpose'] && ! RCWC_Automations::sms_template( $rule['sms']['template_id'] ) ) {
				$e[] = __( 'Choose an approved SMS template.', 'robo-call-pakistan' );
			} elseif ( 'marketing' === $rule['sms']['purpose'] && '' === trim( $rule['sms']['body'] ) ) {
				$e[] = __( 'Write the SMS text.', 'robo-call-pakistan' );
			}
		}
		return $e;
	}

	/** <option>s for a call-result action: nothing, note only, a status, or create a new status. */
	public static function action_options( $selected ) {
		echo '<option value="">' . esc_html__( 'Do nothing', 'robo-call-pakistan' ) . '</option>';
		echo '<option value="note"' . selected( $selected, 'note', false ) . '>' . esc_html__( 'Add an order note only', 'robo-call-pakistan' ) . '</option>';
		echo '<optgroup label="' . esc_attr__( 'Move order to', 'robo-call-pakistan' ) . '">';
		foreach ( RCWC_Orders::statuses() as $slug => $label ) {
			if ( 'checkout-draft' === $slug ) {
				continue;
			}
			echo '<option value="' . esc_attr( 'status:' . $slug ) . '"' . selected( $selected, 'status:' . $slug, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</optgroup><option value="__new">+ ' . esc_html__( 'Create a new status…', 'robo-call-pakistan' ) . '</option>';
	}

	// ------------------------------------------------------------------ onboarding: starter automations

	public static function setup_starter() {
		$b        = RCWC_API::bootstrap();
		$voices   = $b && ! empty( $b['voices'] ) ? $b['voices'] : array();
		$senders  = array_values(
			array_filter(
				$b && ! empty( $b['senders'] ) ? $b['senders'] : array(),
				function ( $m ) {
					return 'transactional' === $m['purpose'];
				}
			)
		);
		$tpls     = $b && ! empty( $b['sms_templates'] ) ? $b['sms_templates'] : array();
		$mkt      = array_values(
			array_filter(
				$b && ! empty( $b['senders'] ) ? $b['senders'] : array(),
				function ( $m ) {
					return 'marketing' === $m['purpose'];
				}
			)
		);
		usort(
			$mkt,
			function ( $a, $c ) {
				return (int) ! empty( $c['shared'] ) - (int) ! empty( $a['shared'] ); // shared (pre-approved) first
			}
		);
		$statuses = RCWC_Orders::statuses();
		usort(
			$voices,
			function ( $a, $c ) {
				return strcmp( $a['purpose'], $c['purpose'] ) * -1; // transactional first
			}
		);
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="rcwc-form">
			<input type="hidden" name="action" value="rcwc_starter">
			<?php wp_nonce_field( 'rcwc_starter' ); ?>
			<div class="rcwc-intro">
				<h2><?php esc_html_e( 'Choose your first automations', 'robo-call-pakistan' ); ?></h2>
				<p class="rcwc-muted"><?php esc_html_e( 'Most stores start with a confirmation call for cash-on-delivery orders. You can change everything later.', 'robo-call-pakistan' ); ?></p>
			</div>
			<label class="rcwc-starter rcwc-card">
				<input type="checkbox" name="starter[call]" value="1" <?php checked( (bool) $voices ); ?> <?php disabled( ! $voices ); ?>>
				<div class="rcwc-starter__body">
					<h3><span class="rcwc-chan rcwc-chan--call"><?php esc_html_e( 'Call', 'robo-call-pakistan' ); ?></span> <?php esc_html_e( 'COD order confirmation call', 'robo-call-pakistan' ); ?></h3>
					<p class="rcwc-muted"><?php esc_html_e( 'Every new order gets your voice message. Press 1 → Robo Confirmed, press 2 → Robo Cancelled, no key → Robo No Action, not reached after retries → Robo Pending. You can change each one later.', 'robo-call-pakistan' ); ?></p>
					<?php if ( $voices ) : ?>
						<div class="rcwc-fields rcwc-fields--2">
							<label class="rcwc-field"><span><?php esc_html_e( 'Voice message', 'robo-call-pakistan' ); ?></span>
								<select name="starter[voice_id]">
									<?php foreach ( $voices as $v ) : ?>
										<option value="<?php echo (int) $v['id']; ?>"><?php echo esc_html( $v['name'] . ( 'marketing' === $v['purpose'] ? ' (' . __( 'marketing', 'robo-call-pakistan' ) . ')' : '' ) ); ?></option>
									<?php endforeach; ?>
								</select></label>
							<label class="rcwc-field"><span><?php esc_html_e( 'Orders', 'robo-call-pakistan' ); ?></span>
								<select name="starter[payment]">
									<option value="cod"><?php esc_html_e( 'Cash on delivery only', 'robo-call-pakistan' ); ?></option>
									<option value="any"><?php esc_html_e( 'All orders', 'robo-call-pakistan' ); ?></option>
								</select></label>
						</div>
					<?php else : ?>
						<div class="rcwc-alert rcwc-alert--warning"><?php esc_html_e( 'You need an approved voice message first. Upload your recording or make one with AI voice; approval takes 24–48 hours.', 'robo-call-pakistan' ); ?> <a href="<?php echo esc_url( isset( $b['links']['voices'] ) ? $b['links']['voices'] : RCWC_PLATFORM_URL . '/app/voice-templates' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Create a voice', 'robo-call-pakistan' ); ?> ↗</a></div>
					<?php endif; ?>
				</div>
			</label>
			<label class="rcwc-starter rcwc-card">
				<input type="checkbox" name="starter[sms]" value="1" <?php checked( ( $senders && $tpls ) || $mkt ); ?> <?php disabled( ! ( $senders && $tpls ) && ! $mkt ); ?>>
				<div class="rcwc-starter__body">
					<h3><span class="rcwc-chan rcwc-chan--sms">SMS</span> <?php esc_html_e( 'Order update SMS', 'robo-call-pakistan' ); ?></h3>
					<p class="rcwc-muted"><?php esc_html_e( 'An SMS when the order reaches a status, for example when it ships.', 'robo-call-pakistan' ); ?></p>
					<?php if ( $senders && $tpls ) : ?>
						<div class="rcwc-fields rcwc-fields--3">
							<label class="rcwc-field"><span><?php esc_html_e( 'When status becomes', 'robo-call-pakistan' ); ?></span>
								<select name="starter[sms_status]">
									<?php foreach ( $statuses as $slug => $label ) : ?>
										<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $slug, 'completed' ); ?>><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select></label>
							<label class="rcwc-field"><span><?php esc_html_e( 'Sender', 'robo-call-pakistan' ); ?></span>
								<select name="starter[mask]"><?php foreach ( $senders as $m ) : ?><option value="<?php echo esc_attr( $m['mask'] ); ?>"><?php echo esc_html( $m['mask'] ); ?></option><?php endforeach; ?></select></label>
							<label class="rcwc-field"><span><?php esc_html_e( 'Template', 'robo-call-pakistan' ); ?></span>
								<select name="starter[template_id]"><?php foreach ( $tpls as $t ) : ?><option value="<?php echo esc_attr( $t['id'] ); ?>"><?php echo esc_html( $t['name'] ); ?></option><?php endforeach; ?></select></label>
						</div>
					<?php elseif ( $mkt ) : ?>
						<input type="hidden" name="starter[sms_purpose]" value="marketing">
						<div class="rcwc-fields rcwc-fields--2">
							<label class="rcwc-field"><span><?php esc_html_e( 'When status becomes', 'robo-call-pakistan' ); ?></span>
								<select name="starter[sms_status]">
									<?php foreach ( $statuses as $slug => $label ) : ?>
										<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $slug, 'completed' ); ?>><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select></label>
							<label class="rcwc-field"><span><?php esc_html_e( 'Sender', 'robo-call-pakistan' ); ?></span>
								<select name="starter[mask]"><?php foreach ( $mkt as $m ) : ?><option value="<?php echo esc_attr( $m['mask'] ); ?>"><?php echo esc_html( $m['mask'] . ( ! empty( $m['shared'] ) ? ' (' . __( 'shared, pre-approved', 'robo-call-pakistan' ) . ')' : '' ) ); ?></option><?php endforeach; ?></select></label>
							<label class="rcwc-field rcwc-field--wide"><span><?php esc_html_e( 'Message', 'robo-call-pakistan' ); ?></span>
								<textarea name="starter[body]" rows="2" maxlength="300" data-rcwc-counter><?php echo esc_textarea( self::default_alert_text() ); ?></textarea></label>
						</div>
						<p class="rcwc-muted rcwc-small"><?php esc_html_e( 'No brand sender yet? Order alerts can go from the shared pre-approved sender. They use your marketing SMS balance and are sent between 9 am and 9 pm.', 'robo-call-pakistan' ); ?></p>
					<?php else : ?>
						<div class="rcwc-alert rcwc-alert--info"><?php esc_html_e( 'Order SMS need a sender: your brand sender ID with an approved template, or the shared pre-approved sender (marketing SMS balance). You can add this later.', 'robo-call-pakistan' ); ?> <a href="<?php echo esc_url( isset( $b['links']['senders'] ) ? $b['links']['senders'] : RCWC_PLATFORM_URL . '/app/sms-masks' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Get a sender', 'robo-call-pakistan' ); ?> ↗</a></div>
					<?php endif; ?>
				</div>
			</label>
			<label class="rcwc-starter rcwc-card">
				<input type="checkbox" name="starter[trk]" value="1" <?php checked( (bool) $mkt ); ?> <?php disabled( ! $mkt && ! ( $senders && $tpls ) ); ?>>
				<div class="rcwc-starter__body">
					<h3><span class="rcwc-chan rcwc-chan--sms">SMS</span> <?php esc_html_e( 'Parcel shipped SMS with tracking', 'robo-call-pakistan' ); ?></h3>
					<p class="rcwc-muted"><?php esc_html_e( 'Sent once, when your courier plugin adds the tracking number (for example "Booked at PostEx with tracking #…"). The customer gets the number and the tracking link.', 'robo-call-pakistan' ); ?></p>
					<?php if ( $mkt ) : ?>
						<input type="hidden" name="starter[trk_purpose]" value="marketing">
						<div class="rcwc-fields rcwc-fields--2">
							<label class="rcwc-field"><span><?php esc_html_e( 'Sender', 'robo-call-pakistan' ); ?></span>
								<select name="starter[trk_mask]"><?php foreach ( $mkt as $m ) : ?><option value="<?php echo esc_attr( $m['mask'] ); ?>"><?php echo esc_html( $m['mask'] . ( ! empty( $m['shared'] ) ? ' (' . __( 'shared, pre-approved', 'robo-call-pakistan' ) . ')' : '' ) ); ?></option><?php endforeach; ?></select></label>
							<label class="rcwc-field rcwc-field--wide"><span><?php esc_html_e( 'Message', 'robo-call-pakistan' ); ?></span>
								<textarea name="starter[trk_body]" rows="2" maxlength="300" data-rcwc-counter><?php echo esc_textarea( self::default_tracking_text() ); ?></textarea></label>
						</div>
					<?php elseif ( $senders && $tpls ) : ?>
						<input type="hidden" name="starter[trk_purpose]" value="transactional">
						<div class="rcwc-fields rcwc-fields--2">
							<label class="rcwc-field"><span><?php esc_html_e( 'Sender', 'robo-call-pakistan' ); ?></span>
								<select name="starter[trk_mask]"><?php foreach ( $senders as $m ) : ?><option value="<?php echo esc_attr( $m['mask'] ); ?>"><?php echo esc_html( $m['mask'] ); ?></option><?php endforeach; ?></select></label>
							<label class="rcwc-field"><span><?php esc_html_e( 'Template', 'robo-call-pakistan' ); ?></span>
								<select name="starter[trk_template_id]"><?php foreach ( $tpls as $t ) : ?><option value="<?php echo esc_attr( $t['id'] ); ?>" <?php selected( RCWC_Orders::uses_tracking( $t['body'] ) ); ?>><?php echo esc_html( $t['name'] . ( RCWC_Orders::uses_tracking( $t['body'] ) ? ' ✓ ' . __( 'has tracking', 'robo-call-pakistan' ) : '' ) ); ?></option><?php endforeach; ?></select></label>
						</div>
					<?php else : ?>
						<div class="rcwc-alert rcwc-alert--info"><?php esc_html_e( 'Needs an SMS sender. The quickest is the shared pre-approved sender: take it on the platform and send right away.', 'robo-call-pakistan' ); ?> <a href="<?php echo esc_url( isset( $b['links']['shared_sender'] ) ? $b['links']['shared_sender'] : RCWC_PLATFORM_URL . '/app/sms-masks?take=shared' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Get the shared sender', 'robo-call-pakistan' ); ?> ↗</a></div>
					<?php endif; ?>
				</div>
			</label>
			<div class="rcwc-actions">
				<button type="submit" class="rcwc-btn rcwc-btn--primary rcwc-btn--lg"><?php esc_html_e( 'Continue', 'robo-call-pakistan' ); ?></button>
				<a class="rcwc-btn rcwc-btn--ghost" href="<?php echo esc_url( admin_url( 'admin.php?page=robocall' ) ); ?>"><?php esc_html_e( 'Skip for now', 'robo-call-pakistan' ); ?></a>
			</div>
		</form>
		<?php
	}

	public static function save_starter() {
		self::guard();
		check_admin_referer( 'rcwc_starter' );
		$s     = isset( $_POST['starter'] ) && is_array( $_POST['starter'] ) ? map_deep( wp_unslash( $_POST['starter'] ), 'sanitize_textarea_field' ) : array(); // whitelisted/typed by sanitize_rule()
		$rules = RCWC_Settings::rules();
		if ( ! empty( $s['call'] ) && ! empty( $s['voice_id'] ) ) {
			$voice = RCWC_Automations::voice( (int) $s['voice_id'] );
			$vars  = array();
			$keys  = array();
			if ( $voice ) {
				foreach ( (array) $voice['variables'] as $v ) {
					$src = RCWC_Orders::guess_source( $v['name'], isset( $v['slot'] ) ? $v['slot'] : '' );
					if ( $src ) {
						$vars[ $v['name'] ] = array( 'source' => $src );
					}
				}
				// stores already using the Robo Confirmed / Robo Cancelled statuses keep that workflow
				$st      = RCWC_Orders::statuses();
				$confirm = isset( $st['rcpk-confirmed'] ) ? 'status:rcpk-confirmed' : 'status:processing';
				$cancel  = isset( $st['rcpk-cancelled'] ) ? 'status:rcpk-cancelled' : 'status:cancelled';
				foreach ( (array) $voice['keypresses'] as $k ) {
					$l = strtolower( $k['label'] );
					if ( false !== strpos( $l, 'cancel' ) ) {
						$keys[ $k['key'] ] = $cancel;
					} elseif ( false !== strpos( $l, 'confirm' ) || false !== strpos( $l, 'yes' ) ) {
						$keys[ $k['key'] ] = $confirm;
					} else {
						$keys[ $k['key'] ] = 'note';
					}
				}
				if ( ! $voice['keypresses'] ) {
					$keys = array( '1' => 'status:processing', '2' => 'status:cancelled' );
				}
			}
			$rules[] = RCWC_Automations::sanitize_rule(
				array(
					'name'    => __( 'COD confirmation call', 'robo-call-pakistan' ),
					'enabled' => 1,
					'trigger' => 'new_order',
					'payment' => isset( $s['payment'] ) ? $s['payment'] : 'cod',
					'call'    => array(
						'enabled'  => 1,
						'voice_id' => (int) $s['voice_id'],
						'vars'     => $vars,
						'keys'     => $keys,
						'outcomes' => array( 'no_input' => 'status:rcpk-noaction', 'not_reached' => 'status:rcpk-pending' ),
					),
				)
			);
		}
		if ( ! empty( $s['sms'] ) && ! empty( $s['mask'] ) && isset( $s['sms_purpose'] ) && 'marketing' === $s['sms_purpose'] && '' !== trim( (string) ( isset( $s['body'] ) ? $s['body'] : '' ) ) ) {
			$st      = isset( $s['sms_status'] ) ? sanitize_key( $s['sms_status'] ) : 'completed';
			$labels  = RCWC_Orders::statuses();
			$rules[] = RCWC_Automations::sanitize_rule(
				array(
					/* translators: %s status */
					'name'    => sprintf( __( 'SMS: order %s', 'robo-call-pakistan' ), strtolower( isset( $labels[ $st ] ) ? $labels[ $st ] : $st ) ),
					'enabled' => 1,
					'trigger' => 'status:' . $st,
					'sms'     => array(
						'enabled' => 1,
						'mask'    => $s['mask'],
						'purpose' => 'marketing',
						'body'    => $s['body'],
					),
				)
			);
		} elseif ( ! empty( $s['sms'] ) && ! empty( $s['mask'] ) && ! empty( $s['template_id'] ) ) {
			$st      = isset( $s['sms_status'] ) ? sanitize_key( $s['sms_status'] ) : 'completed';
			$labels  = RCWC_Orders::statuses();
			$rules[] = RCWC_Automations::sanitize_rule(
				array(
					/* translators: %s status */
					'name'    => sprintf( __( 'SMS: order %s', 'robo-call-pakistan' ), strtolower( isset( $labels[ $st ] ) ? $labels[ $st ] : $st ) ),
					'enabled' => 1,
					'trigger' => 'status:' . $st,
					'sms'     => array(
						'enabled'     => 1,
						'mask'        => $s['mask'],
						'purpose'     => 'transactional',
						'template_id' => $s['template_id'],
					),
				)
			);
		}
		if ( ! empty( $s['trk'] ) && ! empty( $s['trk_mask'] ) ) {
			$trk_mkt = isset( $s['trk_purpose'] ) && 'marketing' === $s['trk_purpose'];
			$trk_ok  = $trk_mkt ? '' !== trim( (string) ( isset( $s['trk_body'] ) ? $s['trk_body'] : '' ) ) : ! empty( $s['trk_template_id'] );
			if ( $trk_ok ) {
				$rules[] = RCWC_Automations::sanitize_rule(
					array(
						'name'    => __( 'SMS: parcel shipped with tracking', 'robo-call-pakistan' ),
						'enabled' => 1,
						'trigger' => 'tracking',
						'sms'     => array(
							'enabled'     => 1,
							'mask'        => $s['trk_mask'],
							'purpose'     => $trk_mkt ? 'marketing' : 'transactional',
							'body'        => $trk_mkt ? $s['trk_body'] : '',
							'template_id' => $trk_mkt ? '' : $s['trk_template_id'],
						),
					)
				);
			}
		}
		RCWC_Settings::save_rules( $rules );
		wp_safe_redirect( admin_url( 'admin.php?page=robocall-setup&step=test' ) );
		exit;
	}

	/** Default order alert for the shared sender: plain English, filled from the order. */
	public static function default_alert_text() {
		return __( 'Hi {{name}}, your order #{{order_id}} at {{store_name}} is now {{status}}. Thank you for shopping with us.', 'robo-call-pakistan' );
	}

	/** Default shipped-with-tracking SMS (same variables as the Robo SMS plugin's fulfilled SMS). */
	public static function default_tracking_text() {
		return __( 'Hi {{name}}, your {{store_name}} order #{{order_id}} has been shipped. Tracking: {{tracking}} {{tracking_url}}', 'robo-call-pakistan' );
	}

	private static function orders_in( $status ) {
		return (bool) wc_get_orders( array( 'status' => array( $status ), 'limit' => 1, 'return' => 'ids' ) );
	}

	// ------------------------------------------------------------------ test sends

	public static function setup_test() {
		$rules = RCWC_Settings::rules();
		$s     = RCWC_Settings::get();
		$sent  = isset( $_GET['sent'] ) ? absint( $_GET['sent'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		?>
		<div class="rcwc-intro">
			<h2><?php esc_html_e( 'Hear it yourself first', 'robo-call-pakistan' ); ?></h2>
			<p class="rcwc-muted"><?php esc_html_e( 'We send the automation to your phone with your latest order\'s details. Customers are not contacted.', 'robo-call-pakistan' ); ?></p>
		</div>
		<?php if ( ! $rules ) : ?>
			<div class="rcwc-card rcwc-empty rcwc-empty--small"><p><?php esc_html_e( 'Create an automation first.', 'robo-call-pakistan' ); ?></p><a class="rcwc-btn rcwc-btn--primary" href="<?php echo esc_url( admin_url( 'admin.php?page=robocall-setup&step=automation' ) ); ?>"><?php esc_html_e( 'Back', 'robo-call-pakistan' ); ?></a></div>
			<?php
			return;
		endif;
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="rcwc-card rcwc-form rcwc-testcard">
			<input type="hidden" name="action" value="rcwc_test">
			<input type="hidden" name="back" value="setup">
			<?php wp_nonce_field( 'rcwc_test' ); ?>
			<div class="rcwc-fields rcwc-fields--2">
				<label class="rcwc-field"><span><?php esc_html_e( 'Automation', 'robo-call-pakistan' ); ?></span>
					<select name="rule"><?php foreach ( $rules as $r ) : ?><option value="<?php echo esc_attr( $r['id'] ); ?>"><?php echo esc_html( $r['name'] . ' — ' . RCWC_Automations::describe( $r ) ); ?></option><?php endforeach; ?></select></label>
				<label class="rcwc-field"><span><?php esc_html_e( 'Your mobile number', 'robo-call-pakistan' ); ?></span>
					<input type="tel" name="phone" required placeholder="03001234567" inputmode="tel" value="<?php echo esc_attr( $s['test_phone'] ); ?>"></label>
			</div>
			<div class="rcwc-actions">
				<button type="submit" class="rcwc-btn rcwc-btn--primary"><?php esc_html_e( 'Send test', 'robo-call-pakistan' ); ?></button>
				<a class="rcwc-btn rcwc-btn--ghost" href="<?php echo esc_url( admin_url( 'admin.php?page=robocall-setup&step=done' ) ); ?>"><?php echo esc_html( $sent ? __( 'Looks good, finish', 'robo-call-pakistan' ) : __( 'Skip test', 'robo-call-pakistan' ) ); ?> →</a>
			</div>
			<?php if ( $sent ) : ?>
				<div class="rcwc-live" data-rcwc-test="<?php echo (int) $sent; ?>" aria-live="polite"><span class="rcwc-spinner" aria-hidden="true"></span> <span data-rcwc-test-text><?php esc_html_e( 'Sending… your phone should ring or buzz within a minute.', 'robo-call-pakistan' ); ?></span></div>
			<?php endif; ?>
		</form>
		<?php
	}

	/** Send a rule to the admin's own phone, using the latest order's values (or sample values). */
	public static function test() {
		self::guard();
		check_admin_referer( 'rcwc_test' );
		$rule_id = isset( $_POST['rule'] ) ? sanitize_key( wp_unslash( $_POST['rule'] ) ) : '';
		$phone   = RCWC_Orders::normalize_phone( isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '' );
		$back    = isset( $_POST['back'] ) && 'editor' === $_POST['back'] ? admin_url( 'admin.php?page=robocall-automations&edit=' . rawurlencode( $rule_id ) ) : admin_url( 'admin.php?page=robocall-setup&step=test' );
		$rule    = RCWC_Automations::rule( $rule_id );
		if ( ! $rule || '' === $phone ) {
			RCWC_Connect::flash( 'error', __( 'Enter a Pakistani mobile number, e.g. 03001234567.', 'robo-call-pakistan' ) );
			wp_safe_redirect( $back );
			exit;
		}
		RCWC_Settings::update( array( 'test_phone' => '0' . substr( $phone, 2 ) ) );
		$order = self::sample_order();
		$add   = function () {
			return 'TEST';
		};
		add_filter( 'woocommerce_order_number', $add );
		$n   = time();
		$ids = array();
		if ( ! empty( $rule['call']['enabled'] ) && ! empty( $rule['call']['voice_id'] ) ) {
			$ids[] = RCWC_Automations::send_call( $order, $rule, 'test', $phone, $n );
		}
		if ( ! empty( $rule['sms']['enabled'] ) && ! empty( $rule['sms']['mask'] ) ) {
			$ids[] = RCWC_Automations::send_sms( $order, $rule, 'test', $phone, $n );
		}
		remove_filter( 'woocommerce_order_number', $add );
		$ids  = array_filter( $ids );
		$last = $ids ? RCWC_Log::by_id( max( $ids ) ) : null;
		if ( $last && 'failed' === $last['status'] ) {
			RCWC_Connect::flash( 'error', __( 'Test not sent:', 'robo-call-pakistan' ) . ' ' . $last['error'] );
			wp_safe_redirect( $back );
			exit;
		}
		RCWC_Settings::save_connection( array( 'tested' => time() ) );
		RCWC_Connect::flash( 'success', __( 'Test sent to', 'robo-call-pakistan' ) . ' ' . RCWC_Orders::display_phone( $phone ) . '.' );
		wp_safe_redirect( add_query_arg( 'sent', $ids ? max( $ids ) : 0, $back ) );
		exit;
	}

	/** An unsaved order filled from the latest real order (values only), so tests sound real but touch nothing. */
	private static function sample_order() {
		$o      = new WC_Order();
		$latest = wc_get_orders(
			array(
				'limit'   => 1,
				'orderby' => 'date',
				'order'   => 'DESC',
				'status'  => array( 'processing', 'on-hold', 'completed', 'pending' ),
			)
		);
		if ( $latest ) {
			$l = $latest[0];
			$o->set_billing_first_name( $l->get_billing_first_name() );
			$o->set_billing_last_name( $l->get_billing_last_name() );
			$o->set_billing_city( $l->get_billing_city() );
			$o->set_shipping_city( $l->get_shipping_city() );
			$o->set_billing_address_1( $l->get_billing_address_1() );
			$o->set_payment_method( $l->get_payment_method() );
			$o->set_payment_method_title( $l->get_payment_method_title() );
			$o->set_total( $l->get_total() );
			$o->set_status( $l->get_status() );
		} else {
			$o->set_billing_first_name( 'Ali' );
			$o->set_billing_last_name( 'Khan' );
			$o->set_billing_city( 'Karachi' );
			$o->set_billing_address_1( 'House 12, Block 5, Gulshan-e-Iqbal' );
			$o->set_payment_method( 'cod' );
			$o->set_payment_method_title( 'Cash on delivery' );
			$o->set_total( 2500 );
		}
		return $o;
	}

	/** Live status of a test send (polled by the setup screen). */
	public static function test_status() {
		check_ajax_referer( 'rcwc_ajax', 'nonce' );
		if ( ! current_user_can( RCWC_Admin::CAP ) ) {
			wp_send_json_error( null, 403 );
		}
		$row = RCWC_Log::by_id( isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0 );
		if ( ! $row ) {
			wp_send_json_error( null, 404 );
		}
		if ( $row['platform_id'] && in_array( $row['status'], RCWC_Webhook::PENDING, true ) ) {
			$r = RCWC_API::get( ( 'call' === $row['channel'] ? '/calls/' : '/sms/' ) . rawurlencode( $row['platform_id'] ) );
			if ( $r['ok'] && is_array( $r['data'] ) ) {
				if ( 'call' === $row['channel'] ) {
					$r['data']['call_id'] = $row['platform_id'];
				}
				RCWC_Webhook::apply( $r['data'] );
				$row = RCWC_Log::by_id( $row['id'] );
			}
		}
		$done = ! in_array( $row['status'], RCWC_Webhook::PENDING, true );
		wp_send_json_success(
			array(
				'status' => $row['status'],
				'done'   => $done,
				'html'   => RCWC_Admin::status_badge( $row['status'] ) . ( '' !== (string) $row['dtmf'] ? ' ' . esc_html__( 'You pressed', 'robo-call-pakistan' ) . ' <span class="rcwc-key">' . esc_html( $row['dtmf'] ) . '</span> ' . esc_html( $row['dtmf_label'] ) : '' ) . ( $row['error'] && 'answered' !== $row['status'] ? ' <span class="rcwc-muted">' . esc_html( $row['error'] ) . '</span>' : '' ),
			)
		);
	}
}
