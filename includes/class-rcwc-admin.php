<?php
/**
 * Admin: menu, branded layout, dashboard, settings, onboarding, activity, order checks, incomplete checkouts and the
 * WooCommerce order screens (risk column, call status, metabox, bulk actions).
 *
 * @package RoboCallWooCommerce
 */

defined( 'ABSPATH' ) || exit;

class RCWC_Admin {

	const CAP = 'manage_woocommerce';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'admin_init', array( __CLASS__, 'activation_redirect' ) );
		add_action( 'admin_post_rcwc_save_settings', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_post_rcwc_hide_checklist', array( __CLASS__, 'hide_checklist' ) );
		add_action( 'admin_post_rcwc_dismiss', array( __CLASS__, 'dismiss' ) );
		add_action( 'admin_post_rcwc_activity_action', array( __CLASS__, 'activity_action' ) );
		add_action( 'wp_ajax_rcwc_dashboard_data', array( __CLASS__, 'ajax_dashboard' ) );
		add_filter( 'admin_body_class', array( __CLASS__, 'body_class' ) );
		RCWC_Admin_Rules::init();
		RCWC_Bulk::init();
		self::order_screens();
	}

	// ------------------------------------------------------------------ menu & assets

	public static function menu() {
		$icon = 'data:image/svg+xml;base64,' . base64_encode( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="#a7aaad" d="M6.6 2.2c.5-.1 1 .1 1.3.6l1.4 2.6c.3.5.2 1.1-.2 1.5L7.8 8.2c.8 1.7 2.2 3.1 3.9 3.9l1.3-1.3c.4-.4 1-.5 1.5-.2l2.6 1.4c.5.3.7.8.6 1.3l-.5 2.4c-.1.6-.6 1-1.2 1C8.6 16.7 3.3 11.4 3.3 4.1c0-.6.4-1.1 1-1.2l2.3-.7z"/></svg>' );
		add_menu_page( __( 'Robo Call Pakistan', 'robo-call-pakistan' ), __( 'Robo Call Pakistan', 'robo-call-pakistan' ), self::CAP, 'robocall', array( __CLASS__, 'page_dashboard' ), $icon, 56 );
		$pages = array(
			'robocall'            => array( __( 'Dashboard', 'robo-call-pakistan' ), 'page_dashboard' ),
			'robocall-automations'=> array( __( 'Automations', 'robo-call-pakistan' ), array( 'RCWC_Admin_Rules', 'page' ) ),
			'robocall-bulk'       => array( __( 'Bulk send', 'robo-call-pakistan' ), array( 'RCWC_Bulk', 'page' ) ),
			'robocall-checks'     => array( __( 'Order checks', 'robo-call-pakistan' ), 'page_checks' ),
			'robocall-checkouts'  => array( __( 'Incomplete checkouts', 'robo-call-pakistan' ), 'page_checkouts' ),
			'robocall-activity'   => array( __( 'Call & SMS logs', 'robo-call-pakistan' ), 'page_activity' ),
			'robocall-settings'   => array( __( 'Settings', 'robo-call-pakistan' ), 'page_settings' ),
			'robocall-setup'      => array( __( 'Setup', 'robo-call-pakistan' ), 'page_setup' ),
		);
		foreach ( $pages as $slug => $p ) {
			add_submenu_page( 'robocall', $p[0] . ' ‹ Robo Call Pakistan', $p[0], self::CAP, $slug, is_array( $p[1] ) ? $p[1] : array( __CLASS__, $p[1] ) );
		}
	}

	public static function is_ours() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		return 0 === strpos( $page, 'robocall' );
	}

	public static function body_class( $classes ) {
		return self::is_ours() ? $classes . ' rcwc-screen' : $classes;
	}

	public static function assets( $hook ) {
		// every admin screen: hide the setup wizard from the menu (it stays reachable by URL) and style our notices
		wp_register_style( 'rcwc-global', false, array(), RCWC_VERSION );
		wp_enqueue_style( 'rcwc-global' );
		wp_add_inline_style( 'rcwc-global', '#adminmenu a[href="admin.php?page=robocall-setup"]{display:none}#adminmenu li:has(> a[href="admin.php?page=robocall-setup"]){display:none}.rcwc-bnotice{display:flex;gap:12px;align-items:flex-start;padding:12px 14px!important;border-left-width:4px!important}.rcwc-bnotice.notice-info{border-left-color:#003fdd!important}.rcwc-bnotice img{width:28px;height:28px;border-radius:6px;flex:none;margin-top:2px}.rcwc-bnotice p{margin:0!important;padding:0!important;font-size:13px;line-height:1.55}.rcwc-bnotice strong{color:#0a1338}.rcwc-bnotice .rcwc-bnotice__actions{margin-top:8px!important;display:flex;gap:8px;flex-wrap:wrap;align-items:center}.rcwc-bnotice .button-primary{background:#003fdd;border-color:#003fdd}.rcwc-bnotice .button-primary:hover,.rcwc-bnotice .button-primary:focus{background:#0033b8;border-color:#0033b8}' );
		wp_register_style( 'rcwc-admin', RCWC_URL . 'assets/admin.css', array(), RCWC_VERSION );
		$order_screen = function_exists( 'wc_get_page_screen_id' ) && in_array( get_current_screen() ? get_current_screen()->id : '', array( wc_get_page_screen_id( 'shop-order' ), 'edit-shop_order', 'woocommerce_page_wc-orders' ), true );
		if ( $order_screen ) {
			wp_enqueue_style( 'rcwc-admin' );
		}
		if ( ! self::is_ours() ) {
			return;
		}
		wp_enqueue_style( 'rcwc-admin' );
		wp_enqueue_script( 'rcwc-admin', RCWC_URL . 'assets/admin.js', array(), RCWC_VERSION, true );
		if ( isset( $_GET['page'] ) && 'robocall' === sanitize_key( wp_unslash( $_GET['page'] ) ) && RCWC_Settings::is_connected() ) { // phpcs:ignore WordPress.Security.NonceVerification
			wp_enqueue_script( 'rcwc-charts', RCWC_URL . 'assets/charts.js', array( 'rcwc-admin' ), RCWC_VERSION, true );
		}
		$b = RCWC_Settings::is_connected() ? RCWC_API::bootstrap() : null;
		wp_localize_script(
			'rcwc-admin',
			'RCWC',
			array(
				'ajax'      => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( 'rcwc_ajax' ),
				'voices'    => $b && isset( $b['voices'] ) ? $b['voices'] : array(),
				'senders'   => $b && isset( $b['senders'] ) ? $b['senders'] : array(),
				'templates' => $b && isset( $b['sms_templates'] ) ? $b['sms_templates'] : array(),
				'statuses'  => RCWC_Orders::statuses(),
				'sources'   => RCWC_Orders::sources(),
				'i18n'      => array(
					'none'       => __( 'Do nothing', 'robo-call-pakistan' ),
					'note'       => __( 'Add an order note only', 'robo-call-pakistan' ),
					'moveTo'     => __( 'Move order to', 'robo-call-pakistan' ),
					'noVars'     => __( 'This voice has no variables to fill.', 'robo-call-pakistan' ),
					'noKeys'     => __( 'This voice has no keypress options.', 'robo-call-pakistan' ),
					'required'   => __( 'required', 'robo-call-pakistan' ),
					'segments'   => __( 'SMS', 'robo-call-pakistan' ),
					'chars'      => __( 'characters', 'robo-call-pakistan' ),
					'working'    => __( 'Working…', 'robo-call-pakistan' ),
					'newStatus'       => __( 'Create a new status…', 'robo-call-pakistan' ),
					'newStatusPrompt' => __( 'Name of the new order status (e.g. Call Later):', 'robo-call-pakistan' ),
					'confirmBulk'=> __( 'Send now? Calls/SMS go out to every valid number in the list and use your balance.', 'robo-call-pakistan' ),
				),
			)
		);
	}

	public static function activation_redirect() {
		if ( get_transient( 'rcwc_activation_redirect' ) && current_user_can( self::CAP ) && ! wp_doing_ajax() && empty( $_GET['activate-multi'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			delete_transient( 'rcwc_activation_redirect' );
			wp_safe_redirect( admin_url( 'admin.php?page=robocall-setup' ) );
			exit;
		}
	}

	// ------------------------------------------------------------------ notices

	public static function notices() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$screen = get_current_screen();
		// Notices are kept to the Plugins screen, WooCommerce order screens and this plugin's own pages (never the
		// dashboard or unrelated screens), and each one can be dismissed.
		$wc     = $screen && ( false !== strpos( $screen->id, 'shop_order' ) || 'woocommerce_page_wc-orders' === $screen->id );
		if ( ! RCWC_Settings::is_connected() && $screen && 'plugins' === $screen->id ) {
			if ( ! get_user_meta( get_current_user_id(), 'rcwc_connect_notice_hidden', true ) ) {
				self::brand_notice( 'info', '<p><strong>' . esc_html__( 'Robo Call Pakistan', 'robo-call-pakistan' ) . '</strong> · ' . esc_html__( 'connect your store to start order confirmation calls, SMS and checkout OTP.', 'robo-call-pakistan' ) . '</p><p class="rcwc-bnotice__actions"><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=robocall-setup' ) ) . '">' . esc_html__( 'Connect now', 'robo-call-pakistan' ) . '</a> <a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rcwc_dismiss&what=connect' ), 'rcwc_dismiss' ) ) . '">' . esc_html__( 'Dismiss', 'robo-call-pakistan' ) . '</a></p>' );
			}
			return;
		}
		if ( RCWC_Settings::is_connected() && get_option( 'rcwc_auth_failed' ) && ( $wc || self::is_ours() ) ) {
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Robo Call Pakistan', 'robo-call-pakistan' ) . ':</strong> ' . esc_html__( 'the platform no longer accepts this store\'s key (it was revoked or the store was removed). Calls and SMS are paused.', 'robo-call-pakistan' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=robocall-setup' ) ) . '">' . esc_html__( 'Reconnect', 'robo-call-pakistan' ) . '</a></p></div>';
		}
		if ( RCWC_Settings::is_connected() && self::is_ours() ) {
			self::otp_notice(); // feature status/tip: only inside this plugin's own pages
		}
		$low = get_option( 'rcwc_low_balance' );
		if ( is_array( $low ) && ( time() - (int) $low['at'] ) < DAY_IN_SECONDS && ( $wc || self::is_ours() ) ) {
			$b = RCWC_API::bootstrap();
			echo '<div class="notice notice-warning is-dismissible"><p><strong>' . esc_html__( 'Robo Call Pakistan', 'robo-call-pakistan' ) . ':</strong> ' . esc_html( 'call' === $low['channel'] ? __( 'a call was not placed because your call balance is used up.', 'robo-call-pakistan' ) : __( 'an SMS was not sent because your SMS balance is used up.', 'robo-call-pakistan' ) ) . ' <a href="' . esc_url( $b && isset( $b['links']['billing'] ) ? $b['links']['billing'] : RCWC_PLATFORM_URL . '/app/billing' ) . '" target="_blank" rel="noopener">' . esc_html__( 'Top up', 'robo-call-pakistan' ) . '</a> · <a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rcwc_dismiss&what=low_balance' ), 'rcwc_dismiss' ) ) . '">' . esc_html__( 'Dismiss', 'robo-call-pakistan' ) . '</a></p></div>';
		}
	}

	/**
	 * Robo Call Pakistan-styled admin notice (brand blue edge + icon), used outside our own pages too.
	 *
	 * @param string $tone info | warning | error | success
	 * @param string $html Already-escaped message HTML.
	 */
	public static function brand_notice( $tone, $html ) {
		echo '<div class="notice notice-' . esc_attr( $tone ) . ' rcwc-bnotice"><img src="' . esc_url( RCWC_URL . 'assets/icon.png' ) . '" alt=""><div>' . $html . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- $html is escaped by callers
	}

	/** Checkout OTP: tell the store what's missing (short code, approval, messages) or that it's ready to switch on. */
	private static function otp_notice() {
		if ( (int) get_user_meta( get_current_user_id(), 'rcwc_otp_notice_hidden', true ) > time() ) {
			return;
		}
		$b = self::is_ours() ? RCWC_API::bootstrap() : get_transient( 'rcwc_bootstrap' ); // never call the platform on other screens
		if ( ! is_array( $b ) || empty( $b['otp_status']['state'] ) ) {
			return;
		}
		$st    = $b['otp_status'];
		$mode  = RCWC_Otp::cfg()['mode'];
		$apply = isset( $b['links']['short_code'] ) ? $b['links']['short_code'] : RCWC_PLATFORM_URL . '/app/sms-masks?apply=short_code';
		$hide  = '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rcwc_dismiss&what=otp' ), 'rcwc_dismiss' ) ) . '">' . esc_html__( 'Not now', 'robo-call-pakistan' ) . '</a>';
		$set   = admin_url( 'admin.php?page=robocall-settings#otp' );
		$title = '<strong>' . esc_html__( 'Checkout OTP', 'robo-call-pakistan' ) . '</strong> · ';
		switch ( $st['state'] ) {
			case 'none':
				self::brand_notice( 'info', '<p>' . $title . esc_html__( 'Stop fake cash-on-delivery orders: customers confirm their number with an SMS code before ordering. OTP codes are sent from your own approved OTP short code, so apply for one on Robo Call Pakistan first.', 'robo-call-pakistan' ) . '</p><p class="rcwc-bnotice__actions"><a class="button button-primary" href="' . esc_url( $apply ) . '" target="_blank" rel="noopener">' . esc_html__( 'Apply for an OTP short code', 'robo-call-pakistan' ) . ' ↗</a> ' . $hide . '</p>' );
				break;
			case 'applied':
				$labels = array(
					'draft'            => __( 'not submitted yet', 'robo-call-pakistan' ),
					'awaiting_payment' => __( 'waiting for the setup invoice to be paid', 'robo-call-pakistan' ),
					'pending'          => __( 'under review', 'robo-call-pakistan' ),
				);
				$l = isset( $labels[ $st['application'] ] ) ? $labels[ $st['application'] ] : $st['application'];
				/* translators: %s: application status */
				self::brand_notice( 'info', '<p>' . $title . esc_html( sprintf( __( 'your OTP short code application is %s. You can turn on checkout OTP once it is approved.', 'robo-call-pakistan' ), $l ) ) . '</p><p class="rcwc-bnotice__actions"><a class="button" href="' . esc_url( $apply ) . '" target="_blank" rel="noopener">' . esc_html__( 'View application', 'robo-call-pakistan' ) . ' ↗</a> ' . $hide . '</p>' );
				break;
			case 'no_messages':
				/* translators: %s: short code */
				self::brand_notice( 'info', '<p>' . $title . esc_html( sprintf( __( 'short code %s is approved. Our team is adding its operator-approved OTP messages; checkout OTP can be turned on after that.', 'robo-call-pakistan' ), $st['sender'] ) ) . ' ' . $hide . '</p>' );
				break;
			case 'suspended':
				/* translators: %s: short code */
				self::brand_notice( 'warning', '<p>' . $title . esc_html( sprintf( __( 'short code %s is suspended (usually an unpaid monthly invoice). Orders are not blocked, but numbers are not being verified.', 'robo-call-pakistan' ), $st['sender'] ) ) . '</p><p class="rcwc-bnotice__actions"><a class="button button-primary" href="' . esc_url( isset( $b['links']['billing'] ) ? $b['links']['billing'] : RCWC_PLATFORM_URL . '/app/billing' ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open billing', 'robo-call-pakistan' ) . ' ↗</a></p>' );
				break;
			case 'ready':
				if ( 'off' === $mode ) {
					/* translators: %s: short code */
					self::brand_notice( 'success', '<p>' . $title . esc_html( sprintf( __( 'your short code %s is ready. Turn on phone verification for cash-on-delivery orders.', 'robo-call-pakistan' ), $st['sender'] ) ) . '</p><p class="rcwc-bnotice__actions"><a class="button button-primary" href="' . esc_url( $set ) . '">' . esc_html__( 'Set up checkout OTP', 'robo-call-pakistan' ) . '</a> ' . $hide . '</p>' );
				}
				break;
		}
	}

	public static function dismiss() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die();
		}
		check_admin_referer( 'rcwc_dismiss' );
		$what = isset( $_GET['what'] ) ? sanitize_key( wp_unslash( $_GET['what'] ) ) : '';
		if ( 'connect' === $what ) {
			update_user_meta( get_current_user_id(), 'rcwc_connect_notice_hidden', 1 ); // dismissed for good
			wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
			exit;
		}
		if ( 'otp' === $what ) {
			update_user_meta( get_current_user_id(), 'rcwc_otp_notice_hidden', time() + 30 * DAY_IN_SECONDS );
			wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
			exit;
		}
		delete_option( 'rcwc_low_balance' );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	// ------------------------------------------------------------------ layout

	public static function header( $active, $title = '', $subtitle = '' ) {
		$conn  = RCWC_Settings::connection();
		$tabs  = array(
			'robocall'             => __( 'Dashboard', 'robo-call-pakistan' ),
			'robocall-automations' => __( 'Automations', 'robo-call-pakistan' ),
			'robocall-bulk'        => __( 'Bulk send', 'robo-call-pakistan' ),
			'robocall-checks'      => __( 'Order checks', 'robo-call-pakistan' ),
			'robocall-checkouts'   => __( 'Incomplete checkouts', 'robo-call-pakistan' ),
			'robocall-activity'    => __( 'Logs', 'robo-call-pakistan' ),
			'robocall-settings'    => __( 'Settings', 'robo-call-pakistan' ),
		);
		$flash = RCWC_Connect::take_flash();
		?>
		<div class="rcwc">
			<header class="rcwc-top">
				<div class="rcwc-top__inner">
					<a class="rcwc-brand" href="<?php echo esc_url( admin_url( 'admin.php?page=robocall' ) ); ?>">
						<img src="<?php echo esc_url( RCWC_URL . 'assets/logo-dark.png' ); ?>" alt="<?php esc_attr_e( 'Robo Call Pakistan', 'robo-call-pakistan' ); ?>" width="160" height="36">
						<span class="rcwc-brand__tag"><?php esc_html_e( 'for WooCommerce', 'robo-call-pakistan' ); ?></span>
					</a>
					<div class="rcwc-top__right">
						<?php if ( RCWC_Settings::is_connected() ) : ?>
							<span class="rcwc-pill rcwc-pill--ok"><span class="rcwc-dot"></span><?php echo esc_html( ! empty( $conn['workspace'] ) ? $conn['workspace'] : __( 'Connected', 'robo-call-pakistan' ) ); ?></span>
							<a class="rcwc-top__link" href="<?php echo esc_url( RCWC_PLATFORM_URL . '/app' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open platform', 'robo-call-pakistan' ); ?> ↗</a>
						<?php else : ?>
							<span class="rcwc-pill rcwc-pill--off"><span class="rcwc-dot"></span><?php esc_html_e( 'Not connected', 'robo-call-pakistan' ); ?></span>
						<?php endif; ?>
					</div>
				</div>
				<?php if ( RCWC_Settings::is_connected() ) : ?>
					<nav class="rcwc-tabs" aria-label="<?php esc_attr_e( 'Robo Call Pakistan sections', 'robo-call-pakistan' ); ?>">
						<?php foreach ( $tabs as $slug => $label ) : ?>
							<a class="rcwc-tab<?php echo $slug === $active ? ' is-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=' . $slug ) ); ?>"<?php echo $slug === $active ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
						<?php endforeach; ?>
					</nav>
				<?php endif; ?>
			</header>
			<main class="rcwc-main">
				<h1 class="screen-reader-text"><?php echo esc_html( $title ? $title : __( 'Robo Call Pakistan', 'robo-call-pakistan' ) ); ?></h1>
				<?php if ( $title ) : ?>
					<div class="rcwc-pagehead">
						<div>
							<h2 class="rcwc-h1"><?php echo esc_html( $title ); ?></h2>
							<?php if ( $subtitle ) : ?><p class="rcwc-sub"><?php echo esc_html( $subtitle ); ?></p><?php endif; ?>
						</div>
						<div class="rcwc-pagehead__actions"><?php do_action( 'rcwc_page_actions_' . $active ); ?></div>
					</div>
				<?php endif; ?>
				<?php if ( $flash ) : ?>
					<div class="rcwc-alert rcwc-alert--<?php echo esc_attr( $flash['type'] ); ?>" role="status"><?php echo esc_html( $flash['msg'] ); ?></div>
				<?php endif; ?>
		<?php
	}

	public static function footer() {
		?>
			</main>
			<footer class="rcwc-foot">
				<span>Robo Call Pakistan v<?php echo esc_html( RCWC_VERSION ); ?></span>
				<a href="<?php echo esc_url( RCWC_PLATFORM_URL . '/docs' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'API docs', 'robo-call-pakistan' ); ?></a>
				<a href="https://robocall.pk" target="_blank" rel="noopener">robocall.pk</a>
			</footer>
		</div>
		<?php
	}

	/** Pages other than setup need a connection: show a friendly prompt instead. */
	private static function require_connection( $active, $title ) {
		if ( RCWC_Settings::is_connected() ) {
			return true;
		}
		self::header( $active, $title );
		echo '<div class="rcwc-card rcwc-empty"><div class="rcwc-empty__icon" aria-hidden="true">🔌</div><h3>' . esc_html__( 'Connect your store first', 'robo-call-pakistan' ) . '</h3><p>' . esc_html__( 'It takes one click: approve the connection on your Robo Call Pakistan account and you are back here.', 'robo-call-pakistan' ) . '</p><a class="rcwc-btn rcwc-btn--primary" href="' . esc_url( admin_url( 'admin.php?page=robocall-setup' ) ) . '">' . esc_html__( 'Connect store', 'robo-call-pakistan' ) . '</a></div>';
		self::footer();
		return false;
	}

	public static function status_badge( $status ) {
		$map = array(
			'answered'   => array( 'green', __( 'Answered', 'robo-call-pakistan' ) ),
			'delivered'  => array( 'green', __( 'Delivered', 'robo-call-pakistan' ) ),
			'sent'       => array( 'green', __( 'Sent', 'robo-call-pakistan' ) ),
			'submitted'  => array( 'blue', __( 'Sent', 'robo-call-pakistan' ) ),
			'no_answer'  => array( 'amber', __( 'No answer', 'robo-call-pakistan' ) ),
			'busy'       => array( 'amber', __( 'Busy', 'robo-call-pakistan' ) ),
			'retrying'   => array( 'amber', __( 'Retrying', 'robo-call-pakistan' ) ),
			'failed'     => array( 'red', __( 'Failed', 'robo-call-pakistan' ) ),
			'cancelled'  => array( 'gray', __( 'Cancelled', 'robo-call-pakistan' ) ),
			'skipped'    => array( 'gray', __( 'Skipped', 'robo-call-pakistan' ) ),
			'unknown'    => array( 'gray', __( 'Unknown', 'robo-call-pakistan' ) ),
			'ringing'    => array( 'blue', __( 'Ringing', 'robo-call-pakistan' ) ),
			'processing' => array( 'blue', __( 'In progress', 'robo-call-pakistan' ) ),
			'submitting' => array( 'blue', __( 'In progress', 'robo-call-pakistan' ) ),
		);
		$m = isset( $map[ $status ] ) ? $map[ $status ] : array( 'blue', __( 'Queued', 'robo-call-pakistan' ) );
		return '<span class="rcwc-badge rcwc-badge--' . esc_attr( $m[0] ) . '">' . esc_html( $m[1] ) . '</span>';
	}

	public static function risk_badge( $level, $score = null ) {
		$map = array(
			'high'   => array( 'red', __( 'High risk', 'robo-call-pakistan' ) ),
			'medium' => array( 'amber', __( 'Review', 'robo-call-pakistan' ) ),
			'low'    => array( 'green', __( 'Looks good', 'robo-call-pakistan' ) ),
		);
		if ( ! isset( $map[ $level ] ) ) {
			return '';
		}
		return '<span class="rcwc-badge rcwc-badge--' . esc_attr( $map[ $level ][0] ) . '">' . esc_html( $map[ $level ][1] ) . ( null !== $score ? ' · ' . (int) $score : '' ) . '</span>';
	}

	private static function ago( $mysql_gmt ) {
		$t = strtotime( $mysql_gmt . ' UTC' );
		/* translators: %s: time */
		return $t ? sprintf( __( '%s ago', 'robo-call-pakistan' ), human_time_diff( $t, time() ) ) : '';
	}

	private static function activity_table( array $rows, $show_order = true, $actions = false ) {
		if ( ! $rows ) {
			echo '<div class="rcwc-empty rcwc-empty--small"><p>' . esc_html__( 'Nothing sent yet. Calls and SMS from your automations appear here.', 'robo-call-pakistan' ) . '</p></div>';
			return;
		}
		$sources = array(
			'automation' => __( 'Automation', 'robo-call-pakistan' ),
			'manual'     => __( 'Manual', 'robo-call-pakistan' ),
			'bulk'       => __( 'Bulk', 'robo-call-pakistan' ),
			'checkout'   => __( 'Checkout reminder', 'robo-call-pakistan' ),
			'otp'        => __( 'Checkout OTP', 'robo-call-pakistan' ),
			'test'       => __( 'Test', 'robo-call-pakistan' ),
		);
		echo '<div class="rcwc-tablewrap"><table class="rcwc-table"><thead><tr>' . ( $actions ? '<th class="rcwc-cb"><input type="checkbox" data-rcwc-checkall aria-label="' . esc_attr__( 'Select all', 'robo-call-pakistan' ) . '"></th>' : '' ) . '<th>' . esc_html__( 'When', 'robo-call-pakistan' ) . '</th><th>' . esc_html__( 'Type', 'robo-call-pakistan' ) . '</th>';
		if ( $show_order ) {
			echo '<th>' . esc_html__( 'Order', 'robo-call-pakistan' ) . '</th>';
		}
		echo '<th>' . esc_html__( 'Phone', 'robo-call-pakistan' ) . '</th><th>' . esc_html__( 'Status', 'robo-call-pakistan' ) . '</th><th>' . esc_html__( 'Customer reply', 'robo-call-pakistan' ) . '</th><th>' . esc_html__( 'Source', 'robo-call-pakistan' ) . '</th>' . ( $actions ? '<th class="rcwc-right">' . esc_html__( 'Actions', 'robo-call-pakistan' ) . '</th>' : '' ) . '</tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$order_cell = '—';
			if ( $r['order_id'] ) {
				$o = wc_get_order( $r['order_id'] );
				$order_cell = $o ? '<a href="' . esc_url( $o->get_edit_order_url() ) . '">#' . esc_html( $o->get_order_number() ) . '</a>' : '#' . (int) $r['order_id'];
			}
			$reply = '—';
			$taken = ucfirst( preg_replace( '/^(outcome|otp): /', '', (string) $r['action_taken'] ) );
			if ( '' !== (string) $r['dtmf'] ) {
				$reply = '<span class="rcwc-key">' . esc_html( $r['dtmf'] ) . '</span> ' . esc_html( $r['dtmf_label'] ? $r['dtmf_label'] : '' );
				if ( $r['action_taken'] ) {
					$reply .= '<div class="rcwc-muted">→ ' . esc_html( $taken ) . '</div>';
				}
			} elseif ( $r['action_taken'] ) {
				$reply = '<span class="rcwc-muted">' . esc_html( $taken ) . '</span>';
			}
			$status = self::status_badge( $r['status'] );
			if ( $r['error'] && in_array( $r['status'], array( 'failed', 'no_answer', 'busy', 'retrying', 'skipped' ), true ) ) {
				$status .= '<div class="rcwc-muted">' . esc_html( $r['error'] ) . '</div>';
			}
			if ( (int) $r['attempt'] > 1 ) {
				/* translators: %d attempt */
				$status .= '<div class="rcwc-muted">' . esc_html( sprintf( __( 'attempt %d', 'robo-call-pakistan' ), (int) $r['attempt'] ) ) . '</div>';
			}
			echo '<tr>' . ( $actions ? '<td class="rcwc-cb"><input type="checkbox" name="ids[]" value="' . (int) $r['id'] . '" form="rcwc-activity-bulk" aria-label="' . esc_attr__( 'Select', 'robo-call-pakistan' ) . '"></td>' : '' ) . '<td><span title="' . esc_attr( $r['created_at'] ) . ' UTC">' . esc_html( self::ago( $r['created_at'] ) ) . '</span></td>';
			echo '<td><span class="rcwc-chan rcwc-chan--' . esc_attr( $r['channel'] ) . '">' . esc_html( 'call' === $r['channel'] ? __( 'Call', 'robo-call-pakistan' ) : 'SMS' ) . '</span></td>';
			if ( $show_order ) {
				echo '<td>' . $order_cell . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above
			}
			echo '<td>' . esc_html( $r['phone'] ? RCWC_Orders::display_phone( $r['phone'] ) : '—' ) . '</td><td>' . $status . '</td><td>' . $reply . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
			$src = isset( $sources[ $r['source'] ] ) ? $sources[ $r['source'] ] : $r['source'];
			$rule = $r['rule_id'] ? RCWC_Automations::rule( $r['rule_id'] ) : null;
			echo '<td>' . esc_html( $src ) . ( $rule ? '<div class="rcwc-muted">' . esc_html( $rule['name'] ) . '</div>' : '' ) . '</td>';
			if ( $actions ) {
				$links = array();
				$base  = wp_nonce_url( admin_url( 'admin-post.php?action=rcwc_activity_action&ids[]=' . (int) $r['id'] ), 'rcwc_activity_action' );
				if ( $r['platform_id'] ) {
					$links[] = '<a href="' . esc_url( $base . '&do=refresh' ) . '">' . esc_html__( 'Refresh', 'robo-call-pakistan' ) . '</a>';
				}
				if ( self::can_resend( $r ) ) {
					$links[] = '<a href="' . esc_url( $base . '&do=resend' ) . '" data-confirm="' . esc_attr__( 'Send this call/SMS again to the customer?', 'robo-call-pakistan' ) . '">' . esc_html__( 'Resend', 'robo-call-pakistan' ) . '</a>';
				}
				echo '<td class="rcwc-right rcwc-nowrap">' . implode( ' · ', $links ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}

	// ------------------------------------------------------------------ dashboard

	/** Chart data for the dashboard (7/30/90 days). Cached briefly so range switching stays fast on big stores. */
	public static function ajax_dashboard() {
		check_ajax_referer( 'rcwc_ajax', 'nonce' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}
		$days = isset( $_GET['days'] ) ? absint( $_GET['days'] ) : 30;
		$days = in_array( $days, array( 7, 30, 90 ), true ) ? $days : 30;
		$key  = 'rcwc_dash_' . $days;
		$data = get_transient( $key );
		if ( false === $data ) {
			$data = RCWC_Log::dashboard( $days );
			set_transient( $key, $data, 60 );
		}
		wp_send_json_success( $data );
	}

	public static function page_dashboard() {
		if ( ! RCWC_Settings::is_connected() ) {
			self::page_setup();
			return;
		}
		$b     = RCWC_API::bootstrap();
		if ( ! get_transient( 'rcwc_hb_recent' ) ) { // keep the platform's store card current
			set_transient( 'rcwc_hb_recent', 1, HOUR_IN_SECONDS );
			RCWC_Plugin::heartbeat();
		}
		$rules = RCWC_Settings::rules();
		$active_rules = array_filter(
			$rules,
			function ( $r ) {
				return ! empty( $r['enabled'] );
			}
		);
		$conn  = RCWC_Settings::connection();
		$flagged = RCWC_Intel::flagged( 5 );
		add_action(
			'rcwc_page_actions_robocall',
			function () {
				echo '<a class="rcwc-btn" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rcwc_refresh' ), 'rcwc_refresh' ) ) . '">' . esc_html__( 'Refresh', 'robo-call-pakistan' ) . '</a> <a class="rcwc-btn rcwc-btn--primary" href="' . esc_url( admin_url( 'admin.php?page=robocall-automations&edit=new' ) ) . '">+ ' . esc_html__( 'New automation', 'robo-call-pakistan' ) . '</a>';
			}
		);
		$hour  = (int) current_time( 'G' );
		$greet = $hour < 12 ? __( 'Good morning', 'robo-call-pakistan' ) : ( $hour < 17 ? __( 'Good afternoon', 'robo-call-pakistan' ) : __( 'Good evening', 'robo-call-pakistan' ) );
		$user  = wp_get_current_user();
		self::header( 'robocall', $greet . ( $user->first_name ? ', ' . $user->first_name : '' ), __( 'Order confirmations, customer replies and order checks at a glance.', 'robo-call-pakistan' ) );

		// balances
		echo '<section class="rcwc-grid rcwc-grid--4" aria-label="' . esc_attr__( 'Balances', 'robo-call-pakistan' ) . '">';
		$bal_meta = array(
			'transactional_call_units'   => array( __( 'Order calls', 'robo-call-pakistan' ), __( 'units', 'robo-call-pakistan' ), 'call' ),
			'transactional_sms_segments' => array( __( 'Order SMS', 'robo-call-pakistan' ), __( 'SMS', 'robo-call-pakistan' ), 'sms' ),
			'marketing_call_units'       => array( __( 'Marketing calls', 'robo-call-pakistan' ), __( 'units', 'robo-call-pakistan' ), 'call' ),
			'marketing_sms_segments'     => array( __( 'Marketing SMS', 'robo-call-pakistan' ), __( 'SMS', 'robo-call-pakistan' ), 'sms' ),
		);
		foreach ( $bal_meta as $key => $m ) {
			$avail = ( $b && isset( $b['balances'][ $key ]['available'] ) ) ? (int) $b['balances'][ $key ]['available'] : null;
			$low   = null !== $avail && $avail < 50;
			echo '<div class="rcwc-card rcwc-stat' . ( $low ? ' rcwc-stat--low' : '' ) . '"><div class="rcwc-stat__label"><span class="rcwc-chan rcwc-chan--' . esc_attr( $m[2] ) . '">' . esc_html( 'call' === $m[2] ? __( 'Call', 'robo-call-pakistan' ) : 'SMS' ) . '</span> ' . esc_html( $m[0] ) . '</div>';
			echo '<div class="rcwc-stat__value">' . ( null === $avail ? '—' : esc_html( number_format_i18n( $avail ) ) ) . ' <small>' . esc_html( $m[1] ) . '</small></div>';
			if ( $low ) {
				echo '<a class="rcwc-stat__link" href="' . esc_url( isset( $b['links']['billing'] ) ? $b['links']['billing'] : RCWC_PLATFORM_URL . '/app/billing' ) . '" target="_blank" rel="noopener">' . esc_html__( 'Running low · Top up ↗', 'robo-call-pakistan' ) . '</a>';
			}
			echo '</div>';
		}
		echo '</section>';

		// guided setup checklist first, until everything is done (new stores see what to do before empty charts)
		echo self::setup_checklist( $b, $rules ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside

		// performance: interactive charts (assets/charts.js fills these from rcwc_dashboard_data)
		echo '<section class="rcwc-dash" data-rcwc-dash aria-labelledby="rcwc-perf">';
		echo '<div class="rcwc-dash__head"><h3 id="rcwc-perf">' . esc_html__( 'Performance', 'robo-call-pakistan' ) . '</h3>';
		echo '<div class="rcwc-seg-ctl" role="group" aria-label="' . esc_attr__( 'Date range', 'robo-call-pakistan' ) . '">';
		foreach ( array( 7 => __( '7 days', 'robo-call-pakistan' ), 30 => __( '30 days', 'robo-call-pakistan' ), 90 => __( '90 days', 'robo-call-pakistan' ) ) as $d => $l ) {
			echo '<button type="button" data-range="' . (int) $d . '" aria-pressed="' . ( 30 === $d ? 'true' : 'false' ) . '">' . esc_html( $l ) . '</button>';
		}
		echo '</div></div>';
		echo '<div class="rcwc-grid rcwc-grid--6" data-kpis>';
		for ( $i = 0; $i < 6; $i++ ) {
			echo '<div class="rcwc-card rcwc-stat rcwc-stat--kpi rcwc-skel" aria-hidden="true"><div class="rcwc-stat__label">&nbsp;</div><div class="rcwc-stat__value">&nbsp;</div></div>';
		}
		echo '</div>';
		$charts = array(
			'daily'    => array( __( 'Calls per day', 'robo-call-pakistan' ), __( 'What happened on every order call', 'robo-call-pakistan' ), 'rcwc-chartcard--wide' ),
			'outcomes' => array( __( 'Call outcomes', 'robo-call-pakistan' ), __( 'Share of calls by result', 'robo-call-pakistan' ), '' ),
			'hours'    => array( __( 'Best time to call', 'robo-call-pakistan' ), __( 'Answer rate by hour of day', 'robo-call-pakistan' ), 'rcwc-chartcard--wide' ),
			'sms'      => array( __( 'SMS sent', 'robo-call-pakistan' ), __( 'Messages per day', 'robo-call-pakistan' ), '' ),
		);
		echo '<div class="rcwc-chartgrid">';
		foreach ( $charts as $k => $c ) {
			echo '<section class="rcwc-card rcwc-chartcard ' . esc_attr( $c[2] ) . '"><div class="rcwc-card__head"><div><h3>' . esc_html( $c[0] ) . '</h3><div class="rcwc-muted">' . esc_html( $c[1] ) . '</div></div><button type="button" class="rcwc-linkbtn" data-table-toggle="' . esc_attr( $k ) . '" aria-pressed="false">' . esc_html__( 'Table', 'robo-call-pakistan' ) . '</button></div><div class="rcwc-chart" data-chart="' . esc_attr( $k ) . '"><div class="rcwc-chart-loading">' . esc_html__( 'Loading…', 'robo-call-pakistan' ) . '</div></div></section>';
		}
		echo '</div></section>';

		echo '<div class="rcwc-cols">';
		echo '<div class="rcwc-col rcwc-col--main">';

		echo '<section class="rcwc-card"><div class="rcwc-card__head"><h3>' . esc_html__( 'Recent activity', 'robo-call-pakistan' ) . '</h3><a href="' . esc_url( admin_url( 'admin.php?page=robocall-activity' ) ) . '">' . esc_html__( 'View all', 'robo-call-pakistan' ) . ' →</a></div>';
		self::activity_table( RCWC_Log::recent( 8 ) );
		echo '</section>';
		echo '</div><aside class="rcwc-col rcwc-col--side">';

		// automations summary
		echo '<section class="rcwc-card"><div class="rcwc-card__head"><h3>' . esc_html__( 'Automations', 'robo-call-pakistan' ) . '</h3><a href="' . esc_url( admin_url( 'admin.php?page=robocall-automations' ) ) . '">' . esc_html__( 'Manage', 'robo-call-pakistan' ) . ' →</a></div>';
		if ( ! $rules ) {
			echo '<p class="rcwc-muted">' . esc_html__( 'No automations yet.', 'robo-call-pakistan' ) . '</p><a class="rcwc-btn rcwc-btn--primary rcwc-btn--block" href="' . esc_url( admin_url( 'admin.php?page=robocall-setup&step=automation' ) ) . '">' . esc_html__( 'Create your first automation', 'robo-call-pakistan' ) . '</a>';
		} else {
			echo '<ul class="rcwc-list">';
			foreach ( array_slice( $rules, 0, 6 ) as $r ) {
				echo '<li><span class="rcwc-dot ' . ( ! empty( $r['enabled'] ) ? 'rcwc-dot--on' : 'rcwc-dot--off' ) . '"></span><div><strong>' . esc_html( $r['name'] ) . '</strong><div class="rcwc-muted">' . esc_html( RCWC_Automations::trigger_label( $r['trigger'] ) . ' · ' . RCWC_Automations::describe( $r ) ) . '</div></div></li>';
			}
			echo '</ul>';
		}
		echo '</section>';

		// flagged orders
		echo '<section class="rcwc-card"><div class="rcwc-card__head"><h3>' . esc_html__( 'Orders to review', 'robo-call-pakistan' ) . '</h3><a href="' . esc_url( admin_url( 'admin.php?page=robocall-checks' ) ) . '">' . esc_html__( 'All', 'robo-call-pakistan' ) . ' →</a></div>';
		if ( ! $flagged ) {
			echo '<p class="rcwc-muted">' . esc_html__( 'No risky orders. New orders are checked automatically.', 'robo-call-pakistan' ) . '</p>';
		} else {
			echo '<ul class="rcwc-list">';
			foreach ( $flagged as $o ) {
				$res = RCWC_Intel::result( $o );
				echo '<li><div><a href="' . esc_url( $o->get_edit_order_url() ) . '"><strong>#' . esc_html( $o->get_order_number() ) . '</strong></a> ' . wp_kses_post( self::risk_badge( $res ? $res['level'] : '', $res ? $res['score'] : null ) ) . '<div class="rcwc-muted">' . esc_html( wc_get_order_status_name( $o->get_status() ) . ' · ' . wp_strip_all_tags( wc_price( $o->get_total() ) ) ) . '</div></div></li>';
			}
			echo '</ul>';
		}
		echo '</section>';

		// live updates
		$live = (bool) RCWC_Settings::webhook_secret();
		$last = (int) get_option( 'rcwc_last_webhook' );
		echo '<section class="rcwc-card rcwc-card--soft"><h3>' . esc_html__( 'Results sync', 'robo-call-pakistan' ) . '</h3><p>' . ( $live ? '<span class="rcwc-badge rcwc-badge--green">' . esc_html__( 'Live', 'robo-call-pakistan' ) . '</span> ' . esc_html__( 'Results arrive instantly.', 'robo-call-pakistan' ) : '<span class="rcwc-badge rcwc-badge--amber">' . esc_html__( 'Every 5 minutes', 'robo-call-pakistan' ) . '</span> ' . esc_html__( 'The platform cannot reach this site, so results are fetched on a schedule.', 'robo-call-pakistan' ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		if ( $last ) {
			/* translators: %s time */
			echo '<p class="rcwc-muted">' . esc_html( sprintf( __( 'Last update received %s ago.', 'robo-call-pakistan' ), human_time_diff( $last ) ) ) . '</p>';
		}
		echo '</section>';
		echo '</aside></div>';
		self::footer();
	}

	/**
	 * Setup steps in the order a store needs them: sender → balance → voice → confirmation call → order SMS →
	 * shipped SMS with tracking → test → order checks. Each open step links to the exact screen that finishes it.
	 *
	 * @return array[] each: done, label, hint, url, cta
	 */
	public static function setup_steps( $b, array $rules ) {
		$senders  = $b && ! empty( $b['senders'] ) ? $b['senders'] : array();
		$shared   = (bool) array_filter(
			$senders,
			function ( $m ) {
				return ! empty( $m['shared'] );
			}
		);
		$has_bal  = false;
		foreach ( array( 'transactional_call_units', 'transactional_sms_segments', 'marketing_call_units', 'marketing_sms_segments' ) as $k ) {
			if ( $b && ! empty( $b['balances'][ $k ]['available'] ) && (int) $b['balances'][ $k ]['available'] > 0 ) {
				$has_bal = true;
			}
		}
		$on       = array_filter(
			$rules,
			function ( $r ) {
				return ! empty( $r['enabled'] );
			}
		);
		$has_call = $has_sms = $has_trk = false;
		foreach ( $on as $r ) {
			if ( ! empty( $r['call']['enabled'] ) && ! empty( $r['call']['voice_id'] ) && 'tracking' !== $r['trigger'] ) {
				$has_call = true;
			}
			if ( ! empty( $r['sms']['enabled'] ) && ! empty( $r['sms']['mask'] ) ) {
				if ( 'tracking' === $r['trigger'] || RCWC_Automations::sms_uses_tracking( $r ) ) {
					$has_trk = true;
				} else {
					$has_sms = true;
				}
			}
		}
		$intel = RCWC_Settings::get();
		$link  = function ( $k, $fallback ) use ( $b ) {
			return isset( $b['links'][ $k ] ) ? $b['links'][ $k ] : RCWC_PLATFORM_URL . $fallback;
		};
		$voice_ok = $b && ! empty( $b['voices'] );
		return array(
			array(
				'done'  => true,
				'label' => __( 'Store connected', 'robo-call-pakistan' ),
			),
			array(
				'done'  => (bool) $senders,
				'label' => __( 'SMS sender ready', 'robo-call-pakistan' ),
				'hint'  => __( 'Start today with the shared pre-approved sender (INFO SHARE): no approval wait. Your own brand sender ID can follow later.', 'robo-call-pakistan' ),
				'url'   => $link( 'shared_sender', '/app/sms-masks?take=shared' ),
				'cta'   => __( 'Get the shared sender', 'robo-call-pakistan' ),
			),
			array(
				'done'  => $has_bal,
				'label' => __( 'Balance on your account', 'robo-call-pakistan' ),
				'hint'  => __( 'Buy a package for calls and SMS. Order calls are charged only when answered.', 'robo-call-pakistan' ),
				'url'   => $link( 'billing', '/app/billing' ),
				'cta'   => __( 'Buy a package', 'robo-call-pakistan' ),
			),
			array(
				'done'  => $voice_ok,
				'label' => __( 'Approved voice message for confirmation calls', 'robo-call-pakistan' ),
				'hint'  => __( 'Upload your recording or make one with AI voice. Approval takes 24–48 hours; set up SMS meanwhile.', 'robo-call-pakistan' ),
				'url'   => $link( 'voices', '/app/voice-templates' ),
				'cta'   => __( 'Create a voice', 'robo-call-pakistan' ),
			),
			array(
				'done'  => $has_call,
				'label' => __( 'COD confirmation call is on', 'robo-call-pakistan' ),
				'hint'  => __( 'Press 1 confirms the order, press 2 cancels it. The order status updates by itself.', 'robo-call-pakistan' ),
				'url'   => admin_url( $voice_ok ? 'admin.php?page=robocall-setup&step=automation' : 'admin.php?page=robocall-automations' ),
				'cta'   => __( 'Turn it on', 'robo-call-pakistan' ),
			),
			array(
				'done'  => $has_sms,
				'label' => __( 'Order update SMS is on', 'robo-call-pakistan' ),
				'hint'  => $shared ? __( 'Sent from the shared sender as an order alert: no template approval needed.', 'robo-call-pakistan' ) : __( 'For example when the order is confirmed or delivered.', 'robo-call-pakistan' ),
				'url'   => admin_url( 'admin.php?page=robocall-automations&edit=new&preset=order_sms' ),
				'cta'   => __( 'Set it up', 'robo-call-pakistan' ),
			),
			array(
				'done'  => $has_trk,
				'label' => __( 'Shipped SMS with courier tracking is on', 'robo-call-pakistan' ),
				'hint'  => __( 'Sent when PostEx or your courier plugin adds the tracking number, with the tracking link.', 'robo-call-pakistan' ),
				'url'   => admin_url( 'admin.php?page=robocall-automations&edit=new&preset=tracking' ),
				'cta'   => __( 'Set it up', 'robo-call-pakistan' ),
			),
			array(
				'done'  => (bool) RCWC_Log::count_sent(),
				'label' => __( 'Test sent to your own phone', 'robo-call-pakistan' ),
				'hint'  => __( 'Hear and read exactly what customers get, filled from your latest order.', 'robo-call-pakistan' ),
				'url'   => admin_url( 'admin.php?page=robocall-setup&step=test' ),
				'cta'   => __( 'Send a test', 'robo-call-pakistan' ),
			),
			array(
				'done'  => ! empty( $intel['intel']['enabled'] ),
				'label' => __( 'Order checks are on', 'robo-call-pakistan' ),
				'hint'  => __( 'Flags fake addresses, duplicate orders and repeat cancellers.', 'robo-call-pakistan' ),
				'url'   => admin_url( 'admin.php?page=robocall-settings#checks' ),
				'cta'   => __( 'Turn on', 'robo-call-pakistan' ),
			),
		);
	}

	/** Checklist card for the dashboard; '' when everything is done or the store hid it. */
	public static function setup_checklist( $b, array $rules ) {
		$steps = self::setup_steps( $b, $rules );
		$done  = count( array_filter( wp_list_pluck( $steps, 'done' ) ) );
		$total = count( $steps );
		if ( $done >= $total || get_option( 'rcwc_hide_checklist' ) ) {
			return '';
		}
		$next = null;
		$out  = '<section class="rcwc-card rcwc-setup" aria-labelledby="rcwc-setup-h"><div class="rcwc-card__head"><div><h3 id="rcwc-setup-h">' . esc_html__( 'Finish setting up', 'robo-call-pakistan' ) . '</h3><div class="rcwc-muted">' . esc_html( sprintf( /* translators: 1: done 2: total */ __( '%1$d of %2$d done', 'robo-call-pakistan' ), $done, $total ) ) . '</div></div>';
		$out .= '<a class="rcwc-linkbtn" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rcwc_hide_checklist' ), 'rcwc_hide_checklist' ) ) . '">' . esc_html__( 'Hide', 'robo-call-pakistan' ) . '</a></div>';
		$out .= '<div class="rcwc-progress" role="progressbar" aria-label="' . esc_attr__( 'Setup progress', 'robo-call-pakistan' ) . '" aria-valuemin="0" aria-valuemax="' . (int) $total . '" aria-valuenow="' . (int) $done . '"><span style="width:' . (int) round( 100 * $done / $total ) . '%"></span></div><ol class="rcwc-checklist">';
		foreach ( $steps as $st ) {
			$is_next = ! $st['done'] && null === $next;
			if ( $is_next ) {
				$next = $st;
			}
			$url  = isset( $st['url'] ) ? $st['url'] : '';
			$ext  = $url && 0 !== strpos( $url, admin_url() );
			$out .= '<li class="' . ( $st['done'] ? 'is-done' : ( $is_next ? 'is-next' : '' ) ) . '"><span class="rcwc-check" aria-hidden="true">' . ( $st['done'] ? '✓' : '' ) . '</span><div class="rcwc-checklist__text"><span>' . esc_html( $st['label'] ) . '</span>' . ( $st['done'] ? ' <span class="screen-reader-text">' . esc_html__( '(done)', 'robo-call-pakistan' ) . '</span>' : '' );
			if ( ! $st['done'] && ! empty( $st['hint'] ) ) {
				$out .= '<small class="rcwc-muted">' . esc_html( $st['hint'] ) . '</small>';
			}
			$out .= '</div>';
			if ( ! $st['done'] && $url ) {
				$out .= '<a class="rcwc-btn ' . ( $is_next ? 'rcwc-btn--primary' : '' ) . ' rcwc-btn--sm" href="' . esc_url( $url ) . '"' . ( $ext ? ' target="_blank" rel="noopener"' : '' ) . '>' . esc_html( $st['cta'] ) . ( $ext ? ' ↗' : '' ) . '</a>';
			}
			$out .= '</li>';
		}
		return $out . '</ol></section>';
	}

	public static function hide_checklist() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'robo-call-pakistan' ) );
		}
		check_admin_referer( 'rcwc_hide_checklist' );
		if ( isset( $_GET['show'] ) ) {
			delete_option( 'rcwc_hide_checklist' );
		} else {
			update_option( 'rcwc_hide_checklist', 1, false );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=robocall' ) );
		exit;
	}

	// ------------------------------------------------------------------ onboarding

	public static function page_setup() {
		$step = isset( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! RCWC_Settings::is_connected() ) {
			$step = 'connect';
		} elseif ( '' === $step || 'connect' === $step ) {
			$step = RCWC_Settings::rules() ? 'test' : 'automation';
		}
		$steps = array(
			'connect'    => __( 'Connect', 'robo-call-pakistan' ),
			'automation' => __( 'First automation', 'robo-call-pakistan' ),
			'test'       => __( 'Test', 'robo-call-pakistan' ),
			'done'       => __( 'Go live', 'robo-call-pakistan' ),
		);
		self::header( 'robocall-setup' );
		echo '<div class="rcwc-wizard">';
		echo '<ol class="rcwc-steps">';
		$passed = true;
		foreach ( $steps as $k => $label ) {
			$cls = $k === $step ? 'is-current' : ( $passed ? 'is-done' : '' );
			if ( $k === $step ) {
				$passed = false;
			}
			echo '<li class="' . esc_attr( $cls ) . '"><span class="rcwc-steps__n" aria-hidden="true"></span>' . esc_html( $label ) . '</li>';
		}
		echo '</ol>';
		if ( 'connect' === $step ) {
			self::setup_connect();
		} elseif ( 'automation' === $step ) {
			RCWC_Admin_Rules::setup_starter();
		} elseif ( 'test' === $step ) {
			RCWC_Admin_Rules::setup_test();
		} else {
			self::setup_done();
		}
		echo '</div>';
		self::footer();
	}

	private static function setup_connect() {
		?>
		<section class="rcwc-hero">
			<div class="rcwc-hero__text">
				<span class="rcwc-eyebrow"><?php esc_html_e( 'Welcome', 'robo-call-pakistan' ); ?></span>
				<h2><?php esc_html_e( 'Confirm every COD order with an automated call. Before you ship it.', 'robo-call-pakistan' ); ?></h2>
				<p><?php esc_html_e( 'Customers hear your recorded message, press 1 to confirm or 2 to cancel, and the order status updates by itself. Add SMS on any order status, call or SMS lists from a sheet, and let AI flag fake addresses and duplicate orders.', 'robo-call-pakistan' ); ?></p>
				<ul class="rcwc-ticks">
					<li><?php esc_html_e( 'Calls are charged only when answered', 'robo-call-pakistan' ); ?></li>
					<li><?php esc_html_e( 'Works with every order status, including custom ones', 'robo-call-pakistan' ); ?></li>
					<li><?php esc_html_e( 'No API keys to copy: approve the connection in one click', 'robo-call-pakistan' ); ?></li>
				</ul>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="rcwc_connect">
					<?php wp_nonce_field( 'rcwc_connect' ); ?>
					<button type="submit" class="rcwc-btn rcwc-btn--primary rcwc-btn--lg"><?php esc_html_e( 'Connect with Robo Call Pakistan', 'robo-call-pakistan' ); ?></button>
					<button type="submit" name="signup" value="1" class="rcwc-btn rcwc-btn--ghost rcwc-btn--lg"><?php esc_html_e( 'New? Create a free account', 'robo-call-pakistan' ); ?></button>
				</form>
				<p class="rcwc-muted rcwc-small">
					<?php
					/* translators: %s: host */
					echo esc_html( sprintf( __( 'You will sign in (or create your account) at %s and approve access for this store, then come straight back here. The plugin gets its own key that you can revoke any time.', 'robo-call-pakistan' ), wp_parse_url( RCWC_PLATFORM_URL, PHP_URL_HOST ) ) );
					?>
				</p>
			</div>
			<div class="rcwc-hero__art" aria-hidden="true">
				<div class="rcwc-phone">
					<div class="rcwc-phone__bar"><?php esc_html_e( 'Incoming call', 'robo-call-pakistan' ); ?></div>
					<div class="rcwc-phone__brand"><?php echo esc_html( RCWC_Orders::store_name() ); ?></div>
					<div class="rcwc-phone__msg"><?php esc_html_e( '“Your order of Rs 3,450 is ready. Press 1 to confirm, 2 to cancel.”', 'robo-call-pakistan' ); ?></div>
					<div class="rcwc-phone__keys"><span>1</span><span>2</span><span>3</span></div>
					<div class="rcwc-phone__ok">✓ <?php esc_html_e( 'Order confirmed → Processing', 'robo-call-pakistan' ); ?></div>
				</div>
			</div>
		</section>
		<section class="rcwc-grid rcwc-grid--3">
			<div class="rcwc-card"><h3>1 · <?php esc_html_e( 'Connect', 'robo-call-pakistan' ); ?></h3><p class="rcwc-muted"><?php esc_html_e( 'Sign in to your Robo Call Pakistan account, or create one in a minute, and approve this store.', 'robo-call-pakistan' ); ?></p></div>
			<div class="rcwc-card"><h3>2 · <?php esc_html_e( 'Choose what to send', 'robo-call-pakistan' ); ?></h3><p class="rcwc-muted"><?php esc_html_e( 'Pick your voice message, SMS sender and the order statuses that trigger them.', 'robo-call-pakistan' ); ?></p></div>
			<div class="rcwc-card"><h3>3 · <?php esc_html_e( 'Test and go live', 'robo-call-pakistan' ); ?></h3><p class="rcwc-muted"><?php esc_html_e( 'Call your own phone first, then every new order is confirmed automatically.', 'robo-call-pakistan' ); ?></p></div>
		</section>
		<?php
	}

	private static function setup_done() {
		$s = RCWC_Settings::get();
		RCWC_Settings::update( array( 'onboarded' => true ) );
		?>
		<section class="rcwc-card rcwc-done">
			<div class="rcwc-done__icon" aria-hidden="true">✓</div>
			<h2><?php esc_html_e( 'You are live', 'robo-call-pakistan' ); ?></h2>
			<p><?php esc_html_e( 'New orders now get your call and SMS automatically. Replies update the order status, and every order is checked for address problems and duplicates.', 'robo-call-pakistan' ); ?></p>
			<div class="rcwc-done__actions">
				<a class="rcwc-btn rcwc-btn--primary" href="<?php echo esc_url( admin_url( 'admin.php?page=robocall' ) ); ?>"><?php esc_html_e( 'Open dashboard', 'robo-call-pakistan' ); ?></a>
				<a class="rcwc-btn" href="<?php echo esc_url( admin_url( 'admin.php?page=robocall-automations' ) ); ?>"><?php esc_html_e( 'Add more automations', 'robo-call-pakistan' ); ?></a>
				<a class="rcwc-btn" href="<?php echo esc_url( admin_url( 'admin.php?page=robocall-bulk' ) ); ?>"><?php esc_html_e( 'Send to a list', 'robo-call-pakistan' ); ?></a>
			</div>
			<?php if ( empty( $s['checkouts']['enabled'] ) ) : ?>
				<p class="rcwc-muted"><?php esc_html_e( 'Tip: turn on Incomplete checkouts in Settings to call or SMS shoppers who left without ordering.', 'robo-call-pakistan' ); ?></p>
			<?php endif; ?>
		</section>
		<?php
	}

	// ------------------------------------------------------------------ settings

	public static function page_settings() {
		if ( ! self::require_connection( 'robocall-settings', __( 'Settings', 'robo-call-pakistan' ) ) ) {
			return;
		}
		$s    = RCWC_Settings::get();
		$c    = RCWC_Settings::connection();
		$b    = RCWC_API::bootstrap();
		$live = (bool) RCWC_Settings::webhook_secret();
		self::header( 'robocall-settings', __( 'Settings', 'robo-call-pakistan' ), __( 'Connection, store details, order checks and incomplete checkouts.', 'robo-call-pakistan' ) );
		?>
		<section class="rcwc-card" id="connection">
			<div class="rcwc-card__head"><h3><?php esc_html_e( 'Connection', 'robo-call-pakistan' ); ?></h3><span class="rcwc-badge rcwc-badge--green"><?php esc_html_e( 'Connected', 'robo-call-pakistan' ); ?></span></div>
			<dl class="rcwc-dl">
				<dt><?php esc_html_e( 'Workspace', 'robo-call-pakistan' ); ?></dt><dd><?php echo esc_html( ! empty( $c['workspace'] ) ? $c['workspace'] : '—' ); ?></dd>
				<dt><?php esc_html_e( 'Store key', 'robo-call-pakistan' ); ?></dt><dd><code><?php echo esc_html( RCWC_Settings::masked_key() ); ?></code> <span class="rcwc-muted"><?php esc_html_e( 'stored encrypted', 'robo-call-pakistan' ); ?></span></dd>
				<dt><?php esc_html_e( 'Connected', 'robo-call-pakistan' ); ?></dt><dd><?php echo ! empty( $c['connected_at'] ) ? esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $c['connected_at'] ) ) : '—'; ?></dd>
				<dt><?php esc_html_e( 'Results', 'robo-call-pakistan' ); ?></dt>
				<dd>
					<?php if ( $live ) : ?>
						<span class="rcwc-badge rcwc-badge--green"><?php esc_html_e( 'Live (webhook)', 'robo-call-pakistan' ); ?></span>
					<?php else : ?>
						<span class="rcwc-badge rcwc-badge--amber"><?php esc_html_e( 'Checked every 5 minutes', 'robo-call-pakistan' ); ?></span>
						<?php if ( ! empty( $c['webhook_error'] ) ) : ?>
							<div class="rcwc-muted"><?php echo esc_html( $c['webhook_error'] ); ?></div>
						<?php endif; ?>
						<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rcwc_webhook_retry' ), 'rcwc_webhook_retry' ) ); ?>"><?php esc_html_e( 'Try live updates again', 'robo-call-pakistan' ); ?></a>
					<?php endif; ?>
				</dd>
			</dl>
			<div class="rcwc-actions">
				<a class="rcwc-btn" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rcwc_refresh' ), 'rcwc_refresh' ) ); ?>"><?php esc_html_e( 'Refresh voices & senders', 'robo-call-pakistan' ); ?></a>
				<a class="rcwc-btn" href="<?php echo esc_url( ! empty( $c['dashboard_url'] ) ? $c['dashboard_url'] : RCWC_PLATFORM_URL . '/app/integrations/woocommerce' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Manage on platform', 'robo-call-pakistan' ); ?> ↗</a>
				<a class="rcwc-btn rcwc-btn--danger" data-confirm="<?php esc_attr_e( 'Disconnect this store? Automations stop until you connect again.', 'robo-call-pakistan' ); ?>" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rcwc_disconnect' ), 'rcwc_disconnect' ) ); ?>"><?php esc_html_e( 'Disconnect', 'robo-call-pakistan' ); ?></a>
			</div>
		</section>

		<section class="rcwc-card" id="statuses">
			<div class="rcwc-card__head"><h3><?php esc_html_e( 'Order statuses for call results', 'robo-call-pakistan' ); ?></h3></div>
			<p class="rcwc-muted"><?php esc_html_e( 'Use these in your automations (key 1, key 2, no key pressed, not reached). Create your own from any automation\'s action list.', 'robo-call-pakistan' ); ?></p>
			<div class="rcwc-statuslist">
				<?php foreach ( RCWC_Statuses::builtin() as $slug => $label ) : ?>
					<span class="rcwc-badge rcwc-badge--blue"><?php echo esc_html( $label ); ?></span>
				<?php endforeach; ?>
				<?php foreach ( RCWC_Statuses::custom() as $slug => $label ) : ?>
					<span class="rcwc-badge rcwc-badge--gray"><?php echo esc_html( $label ); ?> <a class="rcwc-x" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rcwc_delete_status&slug=' . rawurlencode( $slug ) ), 'rcwc_delete_status' ) ); ?>" data-confirm="<?php esc_attr_e( 'Remove this status?', 'robo-call-pakistan' ); ?>" aria-label="<?php esc_attr_e( 'Remove', 'robo-call-pakistan' ); ?>">×</a></span>
				<?php endforeach; ?>
			</div>
		</section>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="rcwc-form">
			<input type="hidden" name="action" value="rcwc_save_settings">
			<?php wp_nonce_field( 'rcwc_save_settings' ); ?>
			<section class="rcwc-card">
				<h3><?php esc_html_e( 'Store details', 'robo-call-pakistan' ); ?></h3>
				<div class="rcwc-fields rcwc-fields--2">
					<label class="rcwc-field"><span><?php esc_html_e( 'Store name in calls and SMS', 'robo-call-pakistan' ); ?></span>
						<input type="text" name="store_name" maxlength="60" value="<?php echo esc_attr( $s['store_name'] ); ?>" placeholder="<?php echo esc_attr( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ); ?>">
						<small><?php esc_html_e( 'Used for {{store_name}}. Leave empty to use the site title.', 'robo-call-pakistan' ); ?></small></label>
					<label class="rcwc-field"><span><?php esc_html_e( 'Your test phone', 'robo-call-pakistan' ); ?></span>
						<input type="tel" name="test_phone" value="<?php echo esc_attr( $s['test_phone'] ); ?>" placeholder="03001234567" inputmode="tel">
						<small><?php esc_html_e( 'Test calls and SMS go here only.', 'robo-call-pakistan' ); ?></small></label>
				</div>
			</section>

			<section class="rcwc-card" id="checks">
				<h3><?php esc_html_e( 'Order checks', 'robo-call-pakistan' ); ?></h3>
				<p class="rcwc-muted"><?php esc_html_e( 'Every new order gets a risk score from its address, duplicate orders and the customer\'s history. Only the address, city and total are sent to the AI check.', 'robo-call-pakistan' ); ?></p>
				<div class="rcwc-fields rcwc-fields--2">
					<label class="rcwc-switch"><input type="checkbox" name="intel[enabled]" value="1" <?php checked( ! empty( $s['intel']['enabled'] ) ); ?>><span class="rcwc-switch__ui" aria-hidden="true"></span><span><?php esc_html_e( 'Check new orders', 'robo-call-pakistan' ); ?></span></label>
					<label class="rcwc-switch"><input type="checkbox" name="intel[history_check]" value="1" <?php checked( ! empty( $s['intel']['history_check'] ) ); ?>><span class="rcwc-switch__ui" aria-hidden="true"></span><span><?php esc_html_e( 'Count past cancelled/refused orders from the same phone', 'robo-call-pakistan' ); ?></span></label>
					<label class="rcwc-field"><span><?php esc_html_e( 'AI address check', 'robo-call-pakistan' ); ?></span>
						<select name="intel[ai_mode]">
							<option value="flagged" <?php selected( $s['intel']['ai_mode'], 'flagged' ); ?>><?php esc_html_e( 'Only when an address looks wrong (recommended)', 'robo-call-pakistan' ); ?></option>
							<option value="all" <?php selected( $s['intel']['ai_mode'], 'all' ); ?>><?php esc_html_e( 'Every order', 'robo-call-pakistan' ); ?></option>
							<option value="off" <?php selected( $s['intel']['ai_mode'], 'off' ); ?>><?php esc_html_e( 'Off', 'robo-call-pakistan' ); ?></option>
						</select>
						<?php if ( $b && isset( $b['ai']['order_check'] ) && ! $b['ai']['order_check'] ) : ?>
							<small class="rcwc-warn"><?php esc_html_e( 'AI checks are not enabled for your account yet; the rule-based checks still run.', 'robo-call-pakistan' ); ?></small>
						<?php endif; ?>
					</label>
					<label class="rcwc-field"><span><?php esc_html_e( 'Duplicate window (hours)', 'robo-call-pakistan' ); ?></span>
						<input type="number" min="1" max="720" name="intel[duplicate_hours]" value="<?php echo esc_attr( $s['intel']['duplicate_hours'] ); ?>"></label>
					<label class="rcwc-field"><span><?php esc_html_e( 'High-value COD from (Rs)', 'robo-call-pakistan' ); ?></span>
						<input type="number" min="0" step="100" name="intel[cod_high_value]" value="<?php echo esc_attr( $s['intel']['cod_high_value'] ); ?>"></label>
					<label class="rcwc-switch"><input type="checkbox" name="intel[hold_high_risk]" value="1" <?php checked( ! empty( $s['intel']['hold_high_risk'] ) ); ?>><span class="rcwc-switch__ui" aria-hidden="true"></span><span><?php esc_html_e( 'Put high-risk orders On hold automatically', 'robo-call-pakistan' ); ?></span></label>
				</div>
			</section>

			<section class="rcwc-card" id="tracking">
				<h3><?php esc_html_e( 'Courier tracking', 'robo-call-pakistan' ); ?></h3>
				<p class="rcwc-muted"><?php esc_html_e( 'Fills {{tracking}}, {{tracking_url}}, {{courier}} and {{shipment_status}} in SMS and calls, and starts "Courier tracking number added" automations. Found automatically from PostEx order notes ("Booked at PostEx with tracking # …"), WooCommerce Shipment Tracking and common courier plugins. Set the fields below only if your courier plugin saves tracking somewhere else.', 'robo-call-pakistan' ); ?></p>
				<?php
				$trk_order = wc_get_orders( array( 'limit' => 20, 'orderby' => 'date', 'order' => 'DESC', 'status' => array_keys( RCWC_Orders::statuses() ) ) );
				$trk_found = null;
				foreach ( $trk_order as $o ) {
					$d = RCWC_Tracking::data( $o );
					if ( '' !== $d['number'] ) {
						$trk_found = array( $o, $d );
						break;
					}
				}
				if ( $trk_found ) :
					?>
					<div class="rcwc-alert rcwc-alert--success"><?php echo esc_html( sprintf( /* translators: 1: order number 2: tracking number 3: courier 4: where it was found */ __( 'Working: order #%1$s has tracking %2$s%3$s (from %4$s).', 'robo-call-pakistan' ), $trk_found[0]->get_order_number(), $trk_found[1]['number'], '' !== $trk_found[1]['courier'] ? ' · ' . $trk_found[1]['courier'] : '', RCWC_Tracking::describe_source( $trk_found[0] ) ) ); ?><?php if ( '' !== $trk_found[1]['url'] ) : ?> <a href="<?php echo esc_url( $trk_found[1]['url'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Tracking link', 'robo-call-pakistan' ); ?> ↗</a><?php endif; ?></div>
				<?php else : ?>
					<div class="rcwc-alert rcwc-alert--info"><?php esc_html_e( 'No tracking found on your latest 20 orders yet. Book one order with your courier, then reload this page to check.', 'robo-call-pakistan' ); ?></div>
				<?php endif; ?>
				<div class="rcwc-fields rcwc-fields--2">
					<label class="rcwc-field"><span><?php esc_html_e( 'Tracking number field (optional)', 'robo-call-pakistan' ); ?></span>
						<input type="text" name="tracking[number_meta_key]" maxlength="80" value="<?php echo esc_attr( $s['tracking']['number_meta_key'] ); ?>" placeholder="_postex_tracking_number">
						<small><?php esc_html_e( 'Order meta key your courier plugin uses.', 'robo-call-pakistan' ); ?></small></label>
					<label class="rcwc-field"><span><?php esc_html_e( 'Courier name field (optional)', 'robo-call-pakistan' ); ?></span>
						<input type="text" name="tracking[courier_meta_key]" maxlength="80" value="<?php echo esc_attr( $s['tracking']['courier_meta_key'] ); ?>" placeholder="_courier_name"></label>
					<label class="rcwc-field"><span><?php esc_html_e( 'Tracking link field (optional)', 'robo-call-pakistan' ); ?></span>
						<input type="text" name="tracking[url_meta_key]" maxlength="80" value="<?php echo esc_attr( $s['tracking']['url_meta_key'] ); ?>" placeholder="_tracking_url"></label>
					<label class="rcwc-field"><span><?php esc_html_e( 'Tracking link pattern (optional)', 'robo-call-pakistan' ); ?></span>
						<input type="text" name="tracking[url_pattern]" maxlength="200" value="<?php echo esc_attr( $s['tracking']['url_pattern'] ); ?>" placeholder="https://postex.pk/tracking?cn=%TRACKING_NUMBER%">
						<small><?php esc_html_e( 'Used when no link is saved. %TRACKING_NUMBER% is replaced. PostEx links are built automatically.', 'robo-call-pakistan' ); ?></small></label>
				</div>
			</section>

			<?php RCWC_Otp::settings_section( $s, $b ); ?>

			<section class="rcwc-card" id="checkouts">
				<h3><?php esc_html_e( 'Incomplete checkouts', 'robo-call-pakistan' ); ?></h3>
				<p class="rcwc-muted"><?php esc_html_e( 'Saves the phone number a shopper types at checkout so you can remind them if they leave without ordering. Mention this in your privacy policy before turning it on.', 'robo-call-pakistan' ); ?></p>
				<div class="rcwc-fields rcwc-fields--2">
					<label class="rcwc-switch"><input type="checkbox" name="checkouts[enabled]" value="1" <?php checked( ! empty( $s['checkouts']['enabled'] ) ); ?>><span class="rcwc-switch__ui" aria-hidden="true"></span><span><?php esc_html_e( 'Capture incomplete checkouts', 'robo-call-pakistan' ); ?></span></label>
					<label class="rcwc-field"><span><?php esc_html_e( 'Count as abandoned after (minutes)', 'robo-call-pakistan' ); ?></span>
						<input type="number" min="10" max="1440" name="checkouts[abandon_minutes]" value="<?php echo esc_attr( $s['checkouts']['abandon_minutes'] ); ?>"></label>
					<label class="rcwc-field"><span><?php esc_html_e( 'Remind by', 'robo-call-pakistan' ); ?></span>
						<select name="checkouts[channel]" data-rcwc-toggle="rcwc-rec">
							<option value="sms" <?php selected( $s['checkouts']['channel'], 'sms' ); ?>><?php esc_html_e( 'SMS', 'robo-call-pakistan' ); ?></option>
							<option value="call" <?php selected( $s['checkouts']['channel'], 'call' ); ?>><?php esc_html_e( 'Call', 'robo-call-pakistan' ); ?></option>
						</select></label>
					<label class="rcwc-switch"><input type="checkbox" name="checkouts[auto_recover]" value="1" <?php checked( ! empty( $s['checkouts']['auto_recover'] ) ); ?>><span class="rcwc-switch__ui" aria-hidden="true"></span><span><?php esc_html_e( 'Send the reminder automatically (once per checkout)', 'robo-call-pakistan' ); ?></span></label>
					<label class="rcwc-field" data-rcwc-show="rcwc-rec:call"><span><?php esc_html_e( 'Reminder voice', 'robo-call-pakistan' ); ?></span>
						<select name="checkouts[voice_id]"><option value="0"><?php esc_html_e( 'Choose…', 'robo-call-pakistan' ); ?></option>
						<?php
						$rcwc_gap_sel = array();
						foreach ( ( $b && ! empty( $b['voices'] ) ) ? $b['voices'] : array() as $v ) :
							$rcwc_gap = RCWC_Checkouts::voice_gap( $v );
							if ( $rcwc_gap && (int) $s['checkouts']['voice_id'] === (int) $v['id'] ) {
								$rcwc_gap_sel = $rcwc_gap;
							}
							?>
							<option value="<?php echo (int) $v['id']; ?>" <?php selected( (int) $s['checkouts']['voice_id'], (int) $v['id'] ); ?> <?php disabled( $rcwc_gap && (int) $s['checkouts']['voice_id'] !== (int) $v['id'] ); ?>><?php echo esc_html( $v['name'] . ' (' . $v['purpose'] . ')' . ( $rcwc_gap ? ' — ' . sprintf( /* translators: %s: variable labels */ __( 'needs %s', 'robo-call-pakistan' ), implode( ', ', $rcwc_gap ) ) : '' ) ); ?></option>
						<?php endforeach; ?></select>
						<?php if ( $rcwc_gap_sel ) : ?>
							<small class="rcwc-danger"><?php echo esc_html( sprintf( /* translators: %s: variable labels */ __( 'This voice needs %s, which an unfinished checkout does not have, so reminders will not be sent. Choose another voice.', 'robo-call-pakistan' ), implode( ', ', $rcwc_gap_sel ) ) ); ?></small>
						<?php else : ?>
							<small><?php esc_html_e( 'Only voices that need just the amount, store name, customer name or city can be used: a checkout has no order number yet.', 'robo-call-pakistan' ); ?></small>
						<?php endif; ?></label>
					<label class="rcwc-field" data-rcwc-show="rcwc-rec:sms"><span><?php esc_html_e( 'Marketing sender', 'robo-call-pakistan' ); ?></span>
						<select name="checkouts[mask]"><option value=""><?php esc_html_e( 'Choose…', 'robo-call-pakistan' ); ?></option>
						<?php foreach ( ( $b && ! empty( $b['senders'] ) ) ? $b['senders'] : array() as $m ) : ?>
							<?php if ( 'marketing' === $m['purpose'] ) : ?>
								<option value="<?php echo esc_attr( $m['mask'] ); ?>" <?php selected( $s['checkouts']['mask'], $m['mask'] ); ?>><?php echo esc_html( $m['mask'] ); ?></option>
							<?php endif; ?>
						<?php endforeach; ?></select></label>
					<label class="rcwc-field rcwc-field--wide" data-rcwc-show="rcwc-rec:sms"><span><?php esc_html_e( 'Reminder text', 'robo-call-pakistan' ); ?></span>
						<textarea name="checkouts[body]" rows="3" maxlength="600" data-rcwc-counter placeholder="<?php esc_attr_e( 'Hi {{name}}, your cart at {{store_name}} is waiting (Rs {{amount}}). Complete your order: {{link}}', 'robo-call-pakistan' ); ?>"><?php echo esc_textarea( $s['checkouts']['body'] ); ?></textarea>
						<small><?php esc_html_e( 'Placeholders: {{name}}, {{amount}}, {{store_name}}, {{city}}, {{link}}', 'robo-call-pakistan' ); ?></small></label>
				</div>
			</section>
			<div class="rcwc-sticky"><button type="submit" class="rcwc-btn rcwc-btn--primary"><?php esc_html_e( 'Save settings', 'robo-call-pakistan' ); ?></button></div>
		</form>
		<?php
		if ( get_option( 'rcwc_hide_checklist' ) ) {
			echo '<p class="rcwc-muted"><a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rcwc_hide_checklist&show=1' ), 'rcwc_hide_checklist' ) ) . '">' . esc_html__( 'Show the setup checklist on the dashboard again', 'robo-call-pakistan' ) . '</a></p>';
		}
		self::footer();
	}

	public static function save_settings() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'robo-call-pakistan' ) );
		}
		check_admin_referer( 'rcwc_save_settings' );
		$p     = wp_unslash( $_POST );
		$intel = isset( $p['intel'] ) ? (array) $p['intel'] : array();
		$chk   = isset( $p['checkouts'] ) ? (array) $p['checkouts'] : array();
		$otp   = RCWC_Otp::sanitize_settings( isset( $p['otp'] ) ? (array) $p['otp'] : array() );
		$otp_tpl = '' !== $otp['sender'] ? RCWC_Otp::template( $otp['sender'], $otp['template_id'] ) : null;
		$otp_off = 'off' !== $otp['mode'] && ( ! $otp_tpl || RCWC_Otp::needs( $otp_tpl ) );
		if ( $otp_off ) {
			$otp['mode'] = 'off';
			RCWC_Connect::flash( 'error', __( 'Checkout OTP was turned off: choose an approved OTP message from your short code.', 'robo-call-pakistan' ) );
		}
		$test  = isset( $p['test_phone'] ) ? sanitize_text_field( $p['test_phone'] ) : '';
		if ( '' !== $test && '' === RCWC_Orders::normalize_phone( $test ) ) {
			RCWC_Connect::flash( 'error', __( 'The test phone must be a Pakistani mobile number, e.g. 03001234567.', 'robo-call-pakistan' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=robocall-settings' ) );
			exit;
		}
		RCWC_Settings::update(
			array(
				'store_name' => isset( $p['store_name'] ) ? mb_substr( sanitize_text_field( $p['store_name'] ), 0, 60 ) : '',
				'test_phone' => $test,
				'intel'      => array(
					'enabled'         => ! empty( $intel['enabled'] ),
					'history_check'   => ! empty( $intel['history_check'] ),
					'hold_high_risk'  => ! empty( $intel['hold_high_risk'] ),
					'ai_mode'         => isset( $intel['ai_mode'] ) && in_array( $intel['ai_mode'], array( 'off', 'flagged', 'all' ), true ) ? $intel['ai_mode'] : 'flagged',
					'duplicate_hours' => isset( $intel['duplicate_hours'] ) ? max( 1, min( 720, (int) $intel['duplicate_hours'] ) ) : 24,
					'cod_high_value'  => isset( $intel['cod_high_value'] ) ? max( 0, (float) $intel['cod_high_value'] ) : 25000,
				),
				'otp'        => $otp,
				'tracking'   => array(
					'number_meta_key'  => isset( $p['tracking']['number_meta_key'] ) ? self::meta_key( $p['tracking']['number_meta_key'] ) : '',
					'url_meta_key'     => isset( $p['tracking']['url_meta_key'] ) ? self::meta_key( $p['tracking']['url_meta_key'] ) : '',
					'courier_meta_key' => isset( $p['tracking']['courier_meta_key'] ) ? self::meta_key( $p['tracking']['courier_meta_key'] ) : '',
					'url_pattern'      => isset( $p['tracking']['url_pattern'] ) ? self::url_pattern( $p['tracking']['url_pattern'] ) : '',
				),
				'checkouts'  => array(
					'enabled'         => ! empty( $chk['enabled'] ),
					'auto_recover'    => ! empty( $chk['auto_recover'] ),
					'abandon_minutes' => isset( $chk['abandon_minutes'] ) ? max( 10, min( 1440, (int) $chk['abandon_minutes'] ) ) : 30,
					'channel'         => isset( $chk['channel'] ) && 'call' === $chk['channel'] ? 'call' : 'sms',
					'voice_id'        => isset( $chk['voice_id'] ) ? absint( $chk['voice_id'] ) : 0,
					'mask'            => isset( $chk['mask'] ) ? mb_substr( sanitize_text_field( $chk['mask'] ), 0, 20 ) : '',
					'body'            => isset( $chk['body'] ) ? mb_substr( sanitize_textarea_field( $chk['body'] ), 0, 600 ) : '',
				),
			)
		);
		if ( ! $otp_off ) {
			RCWC_Connect::flash( 'success', __( 'Settings saved.', 'robo-call-pakistan' ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=robocall-settings' ) );
		exit;
	}

	/** Order meta keys: letters, digits, _ - . and : only. */
	private static function meta_key( $k ) {
		return mb_substr( preg_replace( '/[^A-Za-z0-9_\-.:]/', '', (string) $k ), 0, 80 );
	}

	/** Tracking link pattern: an https/http URL (placeholders allowed), else ''. */
	private static function url_pattern( $u ) {
		$u = trim( sanitize_text_field( (string) $u ) );
		if ( '' === $u ) {
			return '';
		}
		$test = str_replace( array( '%TRACKING_NUMBER%', '%TRACKING%', '%COURIER%' ), 'X1', $u );
		return preg_match( '#^https?://#i', $u ) && wp_http_validate_url( $test ) ? mb_substr( $u, 0, 200 ) : '';
	}

	// ------------------------------------------------------------------ activity

	/** Order-linked call/SMS whose automation still exists can be sent again (as a new call). */
	public static function can_resend( array $r ) {
		if ( ! $r['order_id'] || ! $r['rule_id'] || in_array( $r['status'], RCWC_Webhook::PENDING, true ) ) {
			return false;
		}
		$rule = RCWC_Automations::rule( $r['rule_id'] );
		return $rule && ! empty( $rule[ 'call' === $r['channel'] ? 'call' : 'sms' ]['enabled'] );
	}

	public static function page_activity() {
		if ( ! self::require_connection( 'robocall-activity', __( 'Activity', 'robo-call-pakistan' ) ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification
		$f = array(
			'channel' => isset( $_GET['channel'] ) && in_array( $_GET['channel'], array( 'call', 'sms' ), true ) ? sanitize_key( $_GET['channel'] ) : '',
			'group'   => isset( $_GET['group'] ) ? sanitize_key( $_GET['group'] ) : '',
			'q'       => isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : '',
		);
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable
		$per = 30;
		list( $rows, $total ) = RCWC_Log::search( $f, $per, ( $paged - 1 ) * $per );
		self::header( 'robocall-activity', __( 'Call & SMS logs', 'robo-call-pakistan' ), __( 'Every call and SMS this store sent, the customer\'s keypress and what happened to the order. Results update by webhook and are re-checked after retries.', 'robo-call-pakistan' ) );
		$url = function ( $over ) use ( $f ) {
			return add_query_arg( array_merge( array( 'page' => 'robocall-activity' ), $f, $over ), admin_url( 'admin.php' ) );
		};
		echo '<div class="rcwc-toolbar"><div class="rcwc-filters">';
		foreach ( array( '' => __( 'All', 'robo-call-pakistan' ), 'call' => __( 'Calls', 'robo-call-pakistan' ), 'sms' => 'SMS' ) as $k => $label ) {
			echo '<a class="rcwc-chip' . ( $k === $f['channel'] ? ' is-active' : '' ) . '" href="' . esc_url( $url( array( 'channel' => $k, 'paged' => 1 ) ) ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '<span class="rcwc-sep" aria-hidden="true"></span>';
		$groups = array(
			''            => __( 'Any result', 'robo-call-pakistan' ),
			'answered'    => __( 'Key pressed', 'robo-call-pakistan' ),
			'no_key'      => __( 'Answered, no key', 'robo-call-pakistan' ),
			'not_reached' => __( 'Not reached', 'robo-call-pakistan' ),
			'pending'     => __( 'In progress', 'robo-call-pakistan' ),
			'failed'      => __( 'Failed', 'robo-call-pakistan' ),
		);
		foreach ( $groups as $k => $label ) {
			echo '<a class="rcwc-chip' . ( $k === $f['group'] ? ' is-active' : '' ) . '" href="' . esc_url( $url( array( 'group' => $k, 'paged' => 1 ) ) ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</div><form method="get" class="rcwc-search" role="search"><input type="hidden" name="page" value="robocall-activity">';
		foreach ( array( 'channel', 'group' ) as $k ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $f[ $k ] ) . '">';
		}
		echo '<label class="screen-reader-text" for="rcwc-q">' . esc_html__( 'Search', 'robo-call-pakistan' ) . '</label><input id="rcwc-q" type="search" name="q" value="' . esc_attr( $f['q'] ) . '" placeholder="' . esc_attr__( 'Order ID or phone', 'robo-call-pakistan' ) . '"><button class="rcwc-btn" type="submit">' . esc_html__( 'Search', 'robo-call-pakistan' ) . '</button></form></div>';

		echo '<form id="rcwc-activity-bulk" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rcwc-bulkbar"><input type="hidden" name="action" value="rcwc_activity_action">';
		wp_nonce_field( 'rcwc_activity_action' );
		echo '<span class="rcwc-muted">' . esc_html( sprintf( /* translators: %s count */ _n( '%s entry', '%s entries', $total, 'robo-call-pakistan' ), number_format_i18n( $total ) ) ) . '</span>';
		echo '<button class="rcwc-btn rcwc-btn--sm" name="do" value="refresh" type="submit">' . esc_html__( 'Refresh selected', 'robo-call-pakistan' ) . '</button>';
		echo '<button class="rcwc-btn rcwc-btn--sm" name="do" value="resend" type="submit" data-confirm="' . esc_attr__( 'Send the selected calls/SMS again to these customers?', 'robo-call-pakistan' ) . '">' . esc_html__( 'Resend selected', 'robo-call-pakistan' ) . '</button></form>';

		echo '<section class="rcwc-card rcwc-card--flush">';
		self::activity_table( $rows, true, true );
		echo '</section>';
		$pages = (int) ceil( $total / $per );
		if ( $pages > 1 ) {
			echo '<nav class="rcwc-pager">' . wp_kses_post(
				paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%', $url( array() ) ),
						'current' => $paged,
						'total'   => $pages,
					)
				)
			) . '</nav>';
		}
		self::footer();
	}

	/** Refresh (re-read result) or resend selected log rows. Resend creates a new call/SMS for that order. */
	public static function activity_action() {
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'robo-call-pakistan' ) );
		}
		check_admin_referer( 'rcwc_activity_action' );
		$do  = isset( $_REQUEST['do'] ) && 'resend' === $_REQUEST['do'] ? 'resend' : 'refresh';
		$ids = isset( $_REQUEST['ids'] ) ? array_slice( array_map( 'absint', (array) $_REQUEST['ids'] ), 0, 25 ) : array();
		$n   = 0;
		$skipped = 0;
		foreach ( $ids as $id ) {
			$r = RCWC_Log::by_id( $id );
			if ( ! $r ) {
				continue;
			}
			if ( 'refresh' === $do && $r['platform_id'] ) {
				RCWC_Webhook::check_call( $r['id'], 0, true );
				++$n;
			} elseif ( 'resend' === $do && self::can_resend( $r ) ) {
				RCWC_Automations::run_manual( $r['order_id'], $r['rule_id'], true, 'call' === $r['channel'] ? 'call' : 'sms' );
				$o = wc_get_order( $r['order_id'] );
				if ( $o ) {
					/* translators: %s user */
					$o->add_order_note( sprintf( __( 'Robo Call: resent from the call logs by %s.', 'robo-call-pakistan' ), wp_get_current_user()->display_name ) );
				}
				++$n;
			} else {
				++$skipped;
			}
		}
		$msg = 'resend' === $do
			/* translators: %d count */
			? sprintf( _n( '%d call/SMS sent again.', '%d calls/SMS sent again.', $n, 'robo-call-pakistan' ), $n )
			/* translators: %d count */
			: sprintf( _n( '%d result refreshed.', '%d results refreshed.', $n, 'robo-call-pakistan' ), $n );
		if ( $skipped ) {
			/* translators: %d count */
			$msg .= ' ' . sprintf( __( '%d skipped (still in progress, not linked to an order/automation, or nothing to refresh).', 'robo-call-pakistan' ), $skipped );
		}
		RCWC_Connect::flash( $n ? 'success' : 'warning', $msg );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=robocall-activity' ) );
		exit;
	}

	// ------------------------------------------------------------------ order checks

	public static function page_checks() {
		if ( ! self::require_connection( 'robocall-checks', __( 'Order checks', 'robo-call-pakistan' ) ) ) {
			return;
		}
		$level  = isset( $_GET['level'] ) ? sanitize_key( wp_unslash( $_GET['level'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$level  = in_array( $level, array( 'high', 'medium' ), true ) ? $level : '';
		$orders = RCWC_Intel::flagged( 60, $level );
		$labels = RCWC_Intel::flag_labels();
		$s      = RCWC_Settings::get();
		self::header( 'robocall-checks', __( 'Order checks', 'robo-call-pakistan' ), __( 'Orders with address problems, duplicates or risky history. Review them before you ship.', 'robo-call-pakistan' ) );
		if ( empty( $s['intel']['enabled'] ) ) {
			echo '<div class="rcwc-alert rcwc-alert--warning">' . esc_html__( 'Order checks are off.', 'robo-call-pakistan' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=robocall-settings#checks' ) ) . '">' . esc_html__( 'Turn them on', 'robo-call-pakistan' ) . '</a></div>';
		}
		echo '<div class="rcwc-filters">';
		foreach ( array( '' => __( 'All flagged', 'robo-call-pakistan' ), 'high' => __( 'High risk', 'robo-call-pakistan' ), 'medium' => __( 'Review', 'robo-call-pakistan' ) ) as $k => $label ) {
			echo '<a class="rcwc-chip' . ( $k === $level ? ' is-active' : '' ) . '" href="' . esc_url( add_query_arg( array( 'page' => 'robocall-checks', 'level' => $k ), admin_url( 'admin.php' ) ) ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</div>';
		if ( ! $orders ) {
			echo '<div class="rcwc-card rcwc-empty"><div class="rcwc-empty__icon" aria-hidden="true">🛡️</div><h3>' . esc_html__( 'Nothing to review', 'robo-call-pakistan' ) . '</h3><p>' . esc_html__( 'New orders are checked as they arrive. Orders that need attention will show here.', 'robo-call-pakistan' ) . '</p></div>';
			self::footer();
			return;
		}
		echo '<section class="rcwc-card rcwc-card--flush"><div class="rcwc-tablewrap"><table class="rcwc-table"><thead><tr><th>' . esc_html__( 'Order', 'robo-call-pakistan' ) . '</th><th>' . esc_html__( 'Risk', 'robo-call-pakistan' ) . '</th><th>' . esc_html__( 'Why', 'robo-call-pakistan' ) . '</th><th>' . esc_html__( 'Address', 'robo-call-pakistan' ) . '</th><th>' . esc_html__( 'Status', 'robo-call-pakistan' ) . '</th><th>' . esc_html__( 'Call', 'robo-call-pakistan' ) . '</th></tr></thead><tbody>';
		foreach ( $orders as $o ) {
			$r    = RCWC_Intel::result( $o );
			$why  = array();
			foreach ( $r ? $r['flags'] : array() as $f ) {
				$why[] = isset( $labels[ $f ] ) ? $labels[ $f ] : $f;
			}
			$logs = RCWC_Log::for_order( $o->get_id() );
			$call = '—';
			foreach ( $logs as $l ) {
				if ( 'call' === $l['channel'] ) {
					$call = self::status_badge( $l['status'] ) . ( $l['dtmf'] ? ' <span class="rcwc-key">' . esc_html( $l['dtmf'] ) . '</span>' : '' );
					break;
				}
			}
			$addr = RCWC_Orders::address_line( $o ) . ( $o->get_shipping_city() ? ', ' . $o->get_shipping_city() : ( $o->get_billing_city() ? ', ' . $o->get_billing_city() : '' ) );
			echo '<tr><td><a href="' . esc_url( $o->get_edit_order_url() ) . '"><strong>#' . esc_html( $o->get_order_number() ) . '</strong></a><div class="rcwc-muted">' . esc_html( $o->get_formatted_billing_full_name() ) . ' · ' . wp_kses_post( wc_price( $o->get_total() ) ) . '</div></td>';
			echo '<td>' . wp_kses_post( self::risk_badge( $r ? $r['level'] : '', $r ? $r['score'] : null ) ) . '</td>';
			echo '<td><ul class="rcwc-why">';
			foreach ( $why as $w ) {
				echo '<li>' . esc_html( $w ) . '</li>';
			}
			if ( $r && ! empty( $r['ai']['issues'] ) ) {
				foreach ( $r['ai']['issues'] as $i ) {
					echo '<li class="rcwc-ai">AI: ' . esc_html( $i ) . '</li>';
				}
			}
			echo '</ul></td><td class="rcwc-addr">' . esc_html( $addr ) . ( $r && ! empty( $r['ai']['suggested_city'] ) ? '<div class="rcwc-muted">' . esc_html__( 'AI suggests city:', 'robo-call-pakistan' ) . ' ' . esc_html( $r['ai']['suggested_city'] ) . '</div>' : '' ) . '</td>';
			echo '<td>' . esc_html( wc_get_order_status_name( $o->get_status() ) ) . '</td><td>' . $call . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</tbody></table></div></section>';
		self::footer();
	}

	// ------------------------------------------------------------------ incomplete checkouts

	public static function page_checkouts() {
		if ( ! self::require_connection( 'robocall-checkouts', __( 'Incomplete checkouts', 'robo-call-pakistan' ) ) ) {
			return;
		}
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$status = in_array( $status, array( 'open', 'abandoned', 'contacted', 'converted' ), true ) ? $status : '';
		$s      = RCWC_Settings::get();
		$counts = RCWC_Checkouts::counts();
		self::header( 'robocall-checkouts', __( 'Incomplete checkouts', 'robo-call-pakistan' ), __( 'Shoppers who entered their number at checkout but did not place the order.', 'robo-call-pakistan' ) );
		if ( empty( $s['checkouts']['enabled'] ) ) {
			echo '<div class="rcwc-card rcwc-empty"><div class="rcwc-empty__icon" aria-hidden="true">🛒</div><h3>' . esc_html__( 'Recover lost orders', 'robo-call-pakistan' ) . '</h3><p>' . esc_html__( 'Turn on capture to see who left at checkout, then call or SMS them to finish the order. Off by default for privacy.', 'robo-call-pakistan' ) . '</p><a class="rcwc-btn rcwc-btn--primary" href="' . esc_url( admin_url( 'admin.php?page=robocall-settings#checkouts' ) ) . '">' . esc_html__( 'Set up in Settings', 'robo-call-pakistan' ) . '</a></div>';
			self::footer();
			return;
		}
		$recovered = $counts['converted'];
		$total     = array_sum( $counts );
		echo '<section class="rcwc-grid rcwc-grid--4">';
		foreach ( array(
			array( __( 'Still at checkout', 'robo-call-pakistan' ), $counts['open'] ),
			array( __( 'Abandoned', 'robo-call-pakistan' ), $counts['abandoned'] ),
			array( __( 'Reminded', 'robo-call-pakistan' ), $counts['contacted'] ),
			array( __( 'Became orders', 'robo-call-pakistan' ), $recovered . ( $total ? ' (' . round( 100 * $recovered / $total ) . '%)' : '' ) ),
		) as $k ) {
			echo '<div class="rcwc-card rcwc-stat"><div class="rcwc-stat__label">' . esc_html( $k[0] ) . '</div><div class="rcwc-stat__value">' . esc_html( $k[1] ) . '</div></div>';
		}
		echo '</section><div class="rcwc-filters">';
		foreach ( array( '' => __( 'All', 'robo-call-pakistan' ), 'abandoned' => __( 'Abandoned', 'robo-call-pakistan' ), 'contacted' => __( 'Reminded', 'robo-call-pakistan' ), 'converted' => __( 'Became orders', 'robo-call-pakistan' ), 'open' => __( 'Still at checkout', 'robo-call-pakistan' ) ) as $k => $label ) {
			echo '<a class="rcwc-chip' . ( $k === $status ? ' is-active' : '' ) . '" href="' . esc_url( add_query_arg( array( 'page' => 'robocall-checkouts', 'status' => $k ), admin_url( 'admin.php' ) ) ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</div>';
		$rows = RCWC_Checkouts::rows( $status, 100 );
		if ( ! $rows ) {
			echo '<div class="rcwc-card rcwc-empty rcwc-empty--small"><p>' . esc_html__( 'Nothing here yet.', 'robo-call-pakistan' ) . '</p></div>';
			self::footer();
			return;
		}
		$map = array(
			'open'      => array( 'blue', __( 'At checkout', 'robo-call-pakistan' ) ),
			'abandoned' => array( 'amber', __( 'Abandoned', 'robo-call-pakistan' ) ),
			'contacted' => array( 'blue', __( 'Reminded', 'robo-call-pakistan' ) ),
			'converted' => array( 'green', __( 'Ordered', 'robo-call-pakistan' ) ),
		);
		echo '<section class="rcwc-card rcwc-card--flush"><div class="rcwc-tablewrap"><table class="rcwc-table"><thead><tr><th>' . esc_html__( 'Shopper', 'robo-call-pakistan' ) . '</th><th>' . esc_html__( 'Cart', 'robo-call-pakistan' ) . '</th><th>' . esc_html__( 'Status', 'robo-call-pakistan' ) . '</th><th>' . esc_html__( 'Last seen', 'robo-call-pakistan' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$items = json_decode( (string) $r['items'], true );
			$names = array();
			foreach ( is_array( $items ) ? $items : array() as $i ) {
				$names[] = $i['qty'] . '× ' . $i['name'];
			}
			$m = isset( $map[ $r['status'] ] ) ? $map[ $r['status'] ] : array( 'gray', $r['status'] );
			echo '<tr><td><strong>' . esc_html( $r['name'] ? $r['name'] : __( 'Unknown', 'robo-call-pakistan' ) ) . '</strong><div class="rcwc-muted">' . esc_html( $r['phone'] ? RCWC_Orders::display_phone( $r['phone'] ) : (string) $r['email'] ) . ( $r['city'] ? ' · ' . esc_html( $r['city'] ) : '' ) . '</div></td>';
			echo '<td>' . wp_kses_post( wc_price( $r['cart_total'] ) ) . '<div class="rcwc-muted">' . esc_html( implode( ', ', array_slice( $names, 0, 3 ) ) ) . '</div></td>';
			echo '<td><span class="rcwc-badge rcwc-badge--' . esc_attr( $m[0] ) . '">' . esc_html( $m[1] ) . '</span>' . ( $r['order_id'] ? ' <a href="' . esc_url( RCWC_Orders::edit_url( $r['order_id'] ) ) . '">#' . (int) $r['order_id'] . '</a>' : '' ) . '</td>';
			echo '<td>' . esc_html( self::ago( $r['updated_at'] ) ) . '</td><td class="rcwc-right">';
			if ( in_array( $r['status'], array( 'abandoned', 'open' ), true ) && $r['phone'] ) {
				echo '<a class="rcwc-btn rcwc-btn--sm" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rcwc_recover&id=' . (int) $r['id'] ), 'rcwc_recover' ) ) . '">' . esc_html( 'call' === $s['checkouts']['channel'] ? __( 'Call now', 'robo-call-pakistan' ) : __( 'Send SMS', 'robo-call-pakistan' ) ) . '</a>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div></section>';
		self::footer();
	}

	// ------------------------------------------------------------------ WooCommerce order screens

	private static function order_screens() {
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( __CLASS__, 'order_column' ), 20 );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( __CLASS__, 'order_column_hpos' ), 20, 2 );
		add_filter( 'manage_edit-shop_order_columns', array( __CLASS__, 'order_column' ), 20 );
		add_action( 'manage_shop_order_posts_custom_column', array( __CLASS__, 'order_column_legacy' ), 20, 2 );
		add_filter( 'bulk_actions-woocommerce_page_wc-orders', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'bulk_actions-edit-shop_order', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', array( __CLASS__, 'handle_bulk' ), 10, 3 );
		add_filter( 'handle_bulk_actions-edit-shop_order', array( __CLASS__, 'handle_bulk' ), 10, 3 );
		add_action( 'add_meta_boxes', array( __CLASS__, 'metabox' ) );
		add_action( 'admin_post_rcwc_order_send', array( __CLASS__, 'order_send' ) );
	}

	public static function order_column( $cols ) {
		$out = array();
		foreach ( $cols as $k => $v ) {
			$out[ $k ] = $v;
			if ( 'order_status' === $k ) {
				$out['rcwc'] = __( 'Robo Call', 'robo-call-pakistan' );
			}
		}
		if ( ! isset( $out['rcwc'] ) ) {
			$out['rcwc'] = __( 'Robo Call', 'robo-call-pakistan' );
		}
		return $out;
	}

	public static function order_column_hpos( $column, $order ) {
		if ( 'rcwc' === $column && $order instanceof WC_Order ) {
			self::order_cell( $order );
		}
	}

	public static function order_column_legacy( $column, $post_id ) {
		if ( 'rcwc' === $column ) {
			$order = wc_get_order( $post_id );
			if ( $order ) {
				self::order_cell( $order );
			}
		}
	}

	private static function order_cell( WC_Order $order ) {
		$r    = RCWC_Intel::result( $order );
		$logs = RCWC_Log::for_order( $order->get_id() );
		$out  = '';
		foreach ( $logs as $l ) {
			if ( 'call' === $l['channel'] && 'skipped' !== $l['status'] ) {
				$out .= self::status_badge( $l['status'] );
				if ( '' !== (string) $l['dtmf'] ) {
					$out .= ' <span class="rcwc-key" title="' . esc_attr( $l['dtmf_label'] ) . '">' . esc_html( $l['dtmf'] ) . '</span>';
				}
				break;
			}
		}
		if ( $r && 'low' !== $r['level'] ) {
			$out .= ( $out ? '<br>' : '' ) . self::risk_badge( $r['level'] );
		}
		echo $out ? '<div class="rcwc-cell">' . $out . '</div>' : '<span class="rcwc-muted">—</span>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts
	}

	public static function bulk_actions( $actions ) {
		if ( ! RCWC_Settings::is_connected() ) {
			return $actions;
		}
		foreach ( RCWC_Settings::rules() as $r ) {
			/* translators: %s automation name */
			$actions[ 'rcwc_rule_' . $r['id'] ] = sprintf( __( 'Robo Call: %s', 'robo-call-pakistan' ), $r['name'] );
		}
		$actions['rcwc_recheck'] = __( 'Robo Call: check orders again', 'robo-call-pakistan' );
		return $actions;
	}

	public static function handle_bulk( $redirect, $action, $ids ) {
		if ( 0 !== strpos( $action, 'rcwc_' ) || ! current_user_can( 'edit_shop_orders' ) ) {
			return $redirect;
		}
		$ids = array_slice( array_map( 'absint', (array) $ids ), 0, 200 );
		if ( 'rcwc_recheck' === $action ) {
			foreach ( $ids as $id ) {
				$o = wc_get_order( $id );
				if ( $o ) {
					RCWC_Intel::check_order( $o, true );
				}
			}
			/* translators: %d count */
			RCWC_Connect::flash( 'success', sprintf( __( '%d orders checked.', 'robo-call-pakistan' ), count( $ids ) ) );
			return add_query_arg( 'rcwc_done', count( $ids ), $redirect );
		}
		$rule_id = substr( $action, 10 );
		if ( RCWC_Automations::rule( $rule_id ) ) {
			foreach ( $ids as $id ) {
				RCWC_Automations::run_manual( $id, $rule_id );
			}
		}
		return add_query_arg( 'rcwc_done', count( $ids ), $redirect );
	}

	public static function metabox() {
		if ( ! function_exists( 'wc_get_page_screen_id' ) ) {
			return;
		}
		add_meta_box( 'rcwc-order', __( 'Robo Call Pakistan', 'robo-call-pakistan' ), array( __CLASS__, 'render_metabox' ), wc_get_page_screen_id( 'shop-order' ), 'side', 'high' );
	}

	public static function render_metabox( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order ) {
			return;
		}
		echo '<div class="rcwc-box">';
		if ( ! RCWC_Settings::is_connected() ) {
			echo '<p>' . esc_html__( 'Connect your store to call and SMS customers.', 'robo-call-pakistan' ) . '</p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=robocall-setup' ) ) . '">' . esc_html__( 'Connect', 'robo-call-pakistan' ) . '</a></div>';
			return;
		}
		$r      = RCWC_Intel::result( $order );
		$labels = RCWC_Intel::flag_labels();
		$phone  = RCWC_Orders::order_phone( $order );
		echo '<div class="rcwc-box__row"><span>' . esc_html__( 'Phone', 'robo-call-pakistan' ) . '</span><strong>' . esc_html( $phone ? RCWC_Orders::display_phone( $phone ) : __( 'invalid', 'robo-call-pakistan' ) ) . '</strong></div>';
		if ( $r ) {
			echo '<div class="rcwc-box__row"><span>' . esc_html__( 'Order check', 'robo-call-pakistan' ) . '</span>' . wp_kses_post( self::risk_badge( $r['level'], $r['score'] ) ) . '</div>';
			if ( $r['flags'] ) {
				echo '<ul class="rcwc-why">';
				foreach ( $r['flags'] as $f ) {
					echo '<li>' . esc_html( isset( $labels[ $f ] ) ? $labels[ $f ] : $f ) . '</li>';
				}
				echo '</ul>';
			}
			if ( ! empty( $r['duplicates'] ) ) {
				echo '<p class="rcwc-muted">' . esc_html__( 'Other recent orders:', 'robo-call-pakistan' ) . ' ';
				foreach ( $r['duplicates'] as $d ) {
					echo '<a href="' . esc_url( RCWC_Orders::edit_url( $d ) ) . '">#' . (int) $d . '</a> ';
				}
				echo '</p>';
			}
			if ( ! empty( $r['ai'] ) ) {
				if ( ! empty( $r['ai']['error'] ) ) {
					echo '<p class="rcwc-muted">AI: ' . esc_html( $r['ai']['error'] ) . '</p>';
				} else {
					echo '<div class="rcwc-aibox"><strong>AI</strong> ' . esc_html( ucfirst( $r['ai']['verdict'] ) ) . ( null !== $r['ai']['score'] ? ' · ' . (int) $r['ai']['score'] . '/100' : '' );
					foreach ( (array) $r['ai']['issues'] as $i ) {
						echo '<div>• ' . esc_html( $i ) . '</div>';
					}
					if ( ! empty( $r['ai']['normalized'] ) ) {
						echo '<div class="rcwc-muted">' . esc_html__( 'Cleaned address:', 'robo-call-pakistan' ) . ' ' . esc_html( $r['ai']['normalized'] ) . '</div>';
					}
					echo '</div>';
				}
			}
		}
		echo '<p><a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rcwc_recheck&order_id=' . $order->get_id() ), 'rcwc_recheck' ) ) . '">' . esc_html__( 'Check again (with AI)', 'robo-call-pakistan' ) . '</a></p>';

		$logs = RCWC_Log::for_order( $order->get_id() );
		if ( $logs ) {
			echo '<h4>' . esc_html__( 'Calls & SMS', 'robo-call-pakistan' ) . '</h4><ul class="rcwc-mini">';
			foreach ( array_slice( $logs, 0, 6 ) as $l ) {
				echo '<li><span class="rcwc-chan rcwc-chan--' . esc_attr( $l['channel'] ) . '">' . esc_html( 'call' === $l['channel'] ? __( 'Call', 'robo-call-pakistan' ) : 'SMS' ) . '</span> ' . wp_kses_post( self::status_badge( $l['status'] ) );
				if ( '' !== (string) $l['dtmf'] ) {
					echo ' <span class="rcwc-key">' . esc_html( $l['dtmf'] ) . '</span> ' . esc_html( $l['dtmf_label'] );
				}
				echo '<div class="rcwc-muted">' . esc_html( self::ago( $l['created_at'] ) ) . ( $l['error'] && 'answered' !== $l['status'] ? ' · ' . esc_html( $l['error'] ) : '' ) . '</div></li>';
			}
			echo '</ul>';
		}
		$rules = RCWC_Settings::rules();
		if ( $rules && $phone ) {
			echo '<div class="rcwc-box__send"><label class="screen-reader-text" for="rcwc-send-rule">' . esc_html__( 'Automation to send', 'robo-call-pakistan' ) . '</label><select id="rcwc-send-rule" data-rcwc-order="' . (int) $order->get_id() . '">';
			foreach ( $rules as $rule ) {
				echo '<option value="' . esc_attr( $rule['id'] ) . '">' . esc_html( $rule['name'] ) . '</option>';
			}
			$url = wp_nonce_url( admin_url( 'admin-post.php?action=rcwc_order_send&order_id=' . $order->get_id() ), 'rcwc_order_send' );
			echo '</select><a class="button" href="' . esc_url( $url ) . '" onclick="this.href=this.href.replace(/&rule=[^&]*/,\'\')+\'&rule=\'+encodeURIComponent(document.getElementById(\'rcwc-send-rule\').value);">' . esc_html__( 'Send now', 'robo-call-pakistan' ) . '</a></div>';
		}
		echo '</div>';
	}

	public static function order_send() {
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'robo-call-pakistan' ) );
		}
		check_admin_referer( 'rcwc_order_send' );
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		$rule_id  = isset( $_GET['rule'] ) ? sanitize_key( $_GET['rule'] ) : '';
		if ( $order_id && RCWC_Automations::rule( $rule_id ) ) {
			RCWC_Automations::run_manual( $order_id, $rule_id );
			$o = wc_get_order( $order_id );
			if ( $o ) {
				$rule = RCWC_Automations::rule( $rule_id );
				/* translators: 1: rule 2: user */
				$o->add_order_note( sprintf( __( 'Robo Call: "%1$s" queued manually by %2$s.', 'robo-call-pakistan' ), $rule['name'], wp_get_current_user()->display_name ) );
			}
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}
}
