<?php
/**
 * Admin screens: connection to the Photobook (Next.js) admin.
 *
 * @package Photobook
 */

defined( 'ABSPATH' ) || exit;

class Photobook_Admin {

	const PAGE_SLUG = 'photobook';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'activation_redirect' ) );
		add_action( 'admin_post_photobook_connect', array( $this, 'handle_connect' ) );
		add_action( 'admin_post_photobook_disconnect', array( $this, 'handle_disconnect' ) );
		add_action( 'admin_post_photobook_save_settings', array( $this, 'handle_save_settings' ) );
		add_action( 'admin_post_photobook_refresh_plan', array( $this, 'handle_refresh_plan' ) );
		add_action( 'admin_post_photobook_dismiss_plan_notice', array( $this, 'handle_dismiss_plan_notice' ) );
		add_action( 'admin_notices', array( $this, 'plan_admin_notice' ) );
		add_action( 'admin_init', array( $this, 'privacy_policy_content' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_photobook_check_connected', array( $this, 'ajax_check_connected' ) );
	}

	/**
	 * Load the connect poller on the Photobook page (while the store is not connected).
	 *
	 * @param string $hook Current admin page.
	 */
	public function enqueue_assets( $hook ) {
		if ( 'toplevel_page_' . self::PAGE_SLUG !== $hook || Photobook_Connection::is_connected() ) {
			return;
		}
		wp_enqueue_script( 'photobook-admin', PHOTOBOOK_URL . 'assets/js/admin.js', array(), PHOTOBOOK_VERSION, true );
		wp_localize_script(
			'photobook-admin',
			'photobookAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'photobook_check_connected' ),
				'pageUrl' => add_query_arg( 'photobook_notice', 'connected', self::page_url() ),
			)
		);
	}

	/**
	 * Local check (no external call): has Photobook pushed the keys yet?
	 * Lets the page flip to "Connected" on its own once the keys arrive.
	 */
	public function ajax_check_connected() {
		check_ajax_referer( 'photobook_check_connected', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'wtpbiz-photobook-designer' ) ), 403 );
		}

		wp_send_json_success( array( 'connected' => Photobook_Connection::is_connected() ) );
	}

	/**
	 * Suggested text for the site's privacy policy (Settings → Privacy → Policy guide).
	 */
	public function privacy_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$host = wp_parse_url( Photobook_Connection::app_url(), PHP_URL_HOST );
		$text = '<p class="privacy-policy-tutorial">' . esc_html__( 'Photobook sends data to the Photobook service so customers can design products and so orders can be produced.', 'wtpbiz-photobook-designer' ) . '</p>'
			. '<p><strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'wtpbiz-photobook-designer' ) . ' </strong>'
			. sprintf(
				/* translators: %s: Photobook service host name */
				esc_html__( 'When you personalise a product, the design editor is provided by Photobook (%s). Your designs and uploaded photos are stored by that service. If you are logged in, your email address is shared with the editor. When you place an order containing a personalised product, your order details — order number, name, email address, phone number, billing and shipping address, ordered products and prices — are sent to Photobook so your product can be produced.', 'wtpbiz-photobook-designer' ),
				esc_html( $host )
			)
			. '</p>';

		wp_add_privacy_policy_content( 'Photobook Designer', wp_kses_post( wpautop( $text, false ) ) );
	}

	public function register_menu() {
		add_menu_page(
			__( 'Photobook Designer', 'wtpbiz-photobook-designer' ),
			__( 'Photobook Designer', 'wtpbiz-photobook-designer' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( $this, 'render_page' ),
			'dashicons-book-alt',
			56
		);
	}

	/**
	 * After activation, send the admin to the connection screen once.
	 */
	public function activation_redirect() {
		if ( ! get_transient( 'photobook_activation_redirect' ) ) {
			return;
		}
		delete_transient( 'photobook_activation_redirect' );

		if ( wp_doing_ajax() || is_network_admin() || isset( $_GET['activate-multi'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}

		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * "Connect" button: open the Photobook register page (in a new tab).
	 * The Photobook page (assets/js/admin.js) then polls for the store's keys.
	 */
	public function handle_connect() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'wtpbiz-photobook-designer' ) );
		}
		check_admin_referer( 'photobook_connect' );

		wp_redirect( Photobook_Secure::start_connect() ); // phpcs:ignore WordPress.Security.SafeRedirect -- external Photobook app.
		exit;
	}

	public function handle_disconnect() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'wtpbiz-photobook-designer' ) );
		}
		check_admin_referer( 'photobook_disconnect' );

		Photobook_Secure::disconnect(); // Tells Photobook (when securely connected) and deletes the keys.
		Photobook_Connection::clear();

		wp_safe_redirect( add_query_arg( 'photobook_notice', 'disconnected', self::page_url() ) );
		exit;
	}

	public function handle_save_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'wtpbiz-photobook-designer' ) );
		}
		check_admin_referer( 'photobook_save_settings' );

		$settings                = Photobook_Connection::settings();
		$settings['auto_button']      = ! empty( $_POST['auto_button'] ) ? 1 : 0;
		$settings['button_text']      = mb_substr( sanitize_text_field( wp_unslash( $_POST['button_text'] ?? '' ) ), 0, 60 );
		$settings['shop_button_text'] = mb_substr( sanitize_text_field( wp_unslash( $_POST['shop_button_text'] ?? '' ) ), 0, 60 );
		update_option( 'photobook_settings', $settings, false );

		wp_safe_redirect( add_query_arg( 'photobook_notice', 'saved', self::page_url( 'settings' ) ) );
		exit;
	}

	public function handle_refresh_plan() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'wtpbiz-photobook-designer' ) );
		}
		check_admin_referer( 'photobook_refresh_plan' );

		Photobook_Connection::subscription( true );

		wp_safe_redirect( add_query_arg( 'photobook_notice', 'plan_refreshed', self::page_url() ) );
		exit;
	}

	/**
	 * Dismiss the cross-page plan notice for the current user, until the plan situation changes.
	 */
	public function handle_dismiss_plan_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'wtpbiz-photobook-designer' ) );
		}
		check_admin_referer( 'photobook_dismiss_plan_notice' );

		$key = isset( $_GET['pb_key'] ) ? sanitize_text_field( wp_unslash( $_GET['pb_key'] ) ) : '';
		update_user_meta( get_current_user_id(), 'photobook_plan_notice_dismissed', $key );

		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : self::page_url() );
		exit;
	}

	/**
	 * Message for each plan state that needs action: [notice type, title, text].
	 *
	 * @param array $status Result of Photobook_Connection::plan_status().
	 * @return array|null
	 */
	private static function plan_message( $status ) {
		$sub      = $status['subscription'];
		$end_ts   = ! empty( $sub['currentPeriodEnd'] ) ? strtotime( $sub['currentPeriodEnd'] ) : 0;
		$end      = $end_ts ? wp_date( get_option( 'date_format' ), $end_ts ) : '';
		$days     = isset( $sub['daysUntilExpiry'] ) ? (int) $sub['daysUntilExpiry'] : 0;
		$ended_on = $end_ts && $end_ts < time() ? $end : '';

		switch ( $status['state'] ) {
			case 'none':
				return array( 'error', __( 'No active plan', 'wtpbiz-photobook-designer' ), __( 'Your store does not have a Photobook plan yet. Choose a plan to let customers personalise products.', 'wtpbiz-photobook-designer' ) );
			case 'free':
				return array( 'warning', __( 'Free plan', 'wtpbiz-photobook-designer' ), __( 'Your store is on the free plan. Upgrade your plan to let customers personalise products.', 'wtpbiz-photobook-designer' ) );
			case 'expired':
				return array(
					'error',
					__( 'Plan expired', 'wtpbiz-photobook-designer' ),
					$ended_on
						/* translators: %s: date */
						? sprintf( __( 'Your Photobook plan ended on %s. Update your plan to keep personalisation working on your store.', 'wtpbiz-photobook-designer' ), $ended_on )
						: __( 'Your Photobook plan has expired. Update your plan to keep personalisation working on your store.', 'wtpbiz-photobook-designer' ),
				);
			case 'expiring':
				return array(
					'warning',
					__( 'Plan expiring soon', 'wtpbiz-photobook-designer' ),
					/* translators: 1: number of days, 2: date */
					sprintf( _n( 'Your Photobook plan expires in %1$d day (%2$s). Update your plan to avoid interruption.', 'Your Photobook plan expires in %1$d days (%2$s). Update your plan to avoid interruption.', $days, 'wtpbiz-photobook-designer' ), $days, $end ),
				);
		}
		return null;
	}

	/**
	 * Warning on other admin pages (Dashboard, Plugins, WooCommerce, Products) when the plan needs updating.
	 */
	public function plan_admin_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! Photobook_Connection::is_connected() ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'toplevel_page_' . self::PAGE_SLUG === $screen->id ) {
			return; // Shown in full on the Photobook page.
		}
		$allowed = array( 'dashboard', 'plugins', 'edit-product', 'product', 'woocommerce_page_wc-orders', 'edit-shop_order', 'woocommerce_page_wc-admin' );
		if ( ! in_array( $screen->id, $allowed, true ) ) {
			return;
		}

		$status  = Photobook_Connection::plan_status();
		$message = self::plan_message( $status );
		if ( ! $message || 'expiring' === $status['state'] ) {
			return; // Only "action needed" states outside the Photobook page.
		}

		// Let the admin dismiss this; it comes back only if the plan situation changes.
		$sub         = $status['subscription'];
		$dismiss_key = md5( $status['state'] . '|' . ( $sub['currentPeriodEnd'] ?? '' ) );
		if ( (string) get_user_meta( get_current_user_id(), 'photobook_plan_notice_dismissed', true ) === $dismiss_key ) {
			return;
		}
		$dismiss_url = wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'photobook_dismiss_plan_notice',
					'pb_key' => $dismiss_key,
				),
				admin_url( 'admin-post.php' )
			),
			'photobook_dismiss_plan_notice'
		);

		printf(
			'<div class="notice notice-%1$s"><p><strong>%2$s:</strong> %3$s <a href="%4$s">%5$s</a> &nbsp;&middot;&nbsp; <a href="%6$s">%7$s</a></p></div>',
			esc_attr( $message[0] ),
			esc_html__( 'Photobook Designer', 'wtpbiz-photobook-designer' ),
			esc_html( $message[2] ),
			esc_url( self::page_url() ),
			esc_html__( 'View plan', 'wtpbiz-photobook-designer' ),
			esc_url( $dismiss_url ),
			esc_html__( 'Dismiss', 'wtpbiz-photobook-designer' )
		);
	}

	/**
	 * "Plan" card on the Photobook page.
	 */
	private function render_plan_card() {
		$status  = Photobook_Connection::plan_status();
		$sub     = $status['subscription'];
		$message = self::plan_message( $status );
		$labels  = array(
			'active'   => __( 'Active', 'wtpbiz-photobook-designer' ),
			'expiring' => __( 'Expiring soon', 'wtpbiz-photobook-designer' ),
			'free'     => __( 'Free plan', 'wtpbiz-photobook-designer' ),
			'expired'  => __( 'Expired', 'wtpbiz-photobook-designer' ),
			'none'     => __( 'No plan', 'wtpbiz-photobook-designer' ),
			'unknown'  => __( 'Unknown', 'wtpbiz-photobook-designer' ),
		);
		$colors  = array(
			'active'   => '#00a32a',
			'expiring' => '#dba617',
			'free'     => '#dba617',
			'expired'  => '#d63638',
			'none'     => '#d63638',
			'unknown'  => '#646970',
		);
		$state   = isset( $labels[ $status['state'] ] ) ? $status['state'] : 'unknown';
		?>
		<div class="card" style="max-width:640px">
			<h2>
				<?php esc_html_e( 'Plan', 'wtpbiz-photobook-designer' ); ?>
				<span style="display:inline-block;margin-left:8px;padding:2px 10px;border-radius:12px;font-size:12px;vertical-align:middle;color:#fff;background:<?php echo esc_attr( $colors[ $state ] ); ?>">
					<?php echo esc_html( $labels[ $state ] ); ?>
				</span>
			</h2>

			<?php if ( $message ) : ?>
				<div class="notice notice-<?php echo esc_attr( $message[0] ); ?> inline">
					<p><strong><?php echo esc_html( $message[1] ); ?>.</strong> <?php echo esc_html( $message[2] ); ?></p>
				</div>
			<?php elseif ( 'unknown' === $state ) : ?>
				<p><?php echo esc_html( $status['error'] ); ?></p>
			<?php endif; ?>

			<?php if ( $sub ) : ?>
				<table class="widefat striped" style="margin:12px 0">
					<tbody>
						<tr>
							<td style="width:40%"><?php esc_html_e( 'Plan', 'wtpbiz-photobook-designer' ); ?></td>
							<td><?php echo esc_html( ucfirst( (string) ( $sub['planType'] ?? '' ) ) ); ?></td>
						</tr>
						<?php if ( isset( $sub['subscriptionAmount'] ) ) : ?>
							<tr>
								<td><?php esc_html_e( 'Amount', 'wtpbiz-photobook-designer' ); ?></td>
								<td><?php echo esc_html( $sub['subscriptionAmount'] ); ?></td>
							</tr>
						<?php endif; ?>
						<?php if ( ! empty( $sub['currentPeriodEnd'] ) ) : ?>
							<tr>
								<?php $photobook_ended = strtotime( $sub['currentPeriodEnd'] ) < time(); ?>
								<td><?php echo $photobook_ended ? esc_html__( 'Ended on', 'wtpbiz-photobook-designer' ) : esc_html__( 'Renews / expires on', 'wtpbiz-photobook-designer' ); ?></td>
								<td>
									<?php echo esc_html( wp_date( get_option( 'date_format' ), strtotime( $sub['currentPeriodEnd'] ) ) ); ?>
									<?php if ( ! $photobook_ended && 'expired' !== $state && isset( $sub['daysUntilExpiry'] ) ) : ?>
										<?php /* translators: %d: days */ ?>
										(<?php echo esc_html( sprintf( _n( '%d day left', '%d days left', (int) $sub['daysUntilExpiry'], 'wtpbiz-photobook-designer' ), (int) $sub['daysUntilExpiry'] ) ); ?>)
									<?php endif; ?>
								</td>
							</tr>
						<?php endif; ?>
						<?php if ( ! empty( $sub['cancelAtPeriodEnd'] ) ) : ?>
							<tr>
								<td><?php esc_html_e( 'Auto-renew', 'wtpbiz-photobook-designer' ); ?></td>
								<td><?php esc_html_e( 'Off — plan ends at the end of this period', 'wtpbiz-photobook-designer' ); ?></td>
							</tr>
						<?php endif; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<p>
				<?php if ( in_array( $state, array( 'none', 'free', 'expired', 'expiring' ), true ) ) : ?>
					<a class="button button-primary" href="<?php echo esc_url( Photobook_Connection::billing_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Update plan', 'wtpbiz-photobook-designer' ); ?></a>
				<?php else : ?>
					<a class="button" href="<?php echo esc_url( Photobook_Connection::billing_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Manage plan', 'wtpbiz-photobook-designer' ); ?></a>
				<?php endif; ?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="photobook_refresh_plan">
				<?php wp_nonce_field( 'photobook_refresh_plan' ); ?>
				<button type="submit" class="button-link"><?php esc_html_e( 'Already updated? Refresh status', 'wtpbiz-photobook-designer' ); ?></button>
			</form>
		</div>
		<?php
	}

	public function render_page() {
		$connected = Photobook_Connection::is_connected();
		$settings  = Photobook_Connection::settings();
		$notice    = sanitize_key( $_GET['photobook_notice'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification

		$notices = array(
			'connected'      => array( 'success', __( 'Your store is connected to Photobook.', 'wtpbiz-photobook-designer' ) ),
			'disconnected'   => array( 'warning', __( 'Your store has been disconnected.', 'wtpbiz-photobook-designer' ) ),
			'saved'          => array( 'success', __( 'Settings saved.', 'wtpbiz-photobook-designer' ) ),
			'plan_refreshed' => array( 'success', __( 'Plan status refreshed.', 'wtpbiz-photobook-designer' ) ),
		);

		$tabs = array(
			'dashboard' => __( 'Dashboard', 'wtpbiz-photobook-designer' ),
			'settings'  => __( 'Settings', 'wtpbiz-photobook-designer' ),
		);
		$tab  = sanitize_key( $_GET['tab'] ?? 'dashboard' ); // phpcs:ignore WordPress.Security.NonceVerification
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'dashboard';
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Photobook Designer', 'wtpbiz-photobook-designer' ); ?></h1>

			<?php if ( isset( $notices[ $notice ] ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notices[ $notice ][0] ); ?> is-dismissible">
					<p><?php echo esc_html( $notices[ $notice ][1] ); ?></p>
				</div>
			<?php endif; ?>

			<nav class="nav-tab-wrapper" style="margin-bottom:16px">
				<?php foreach ( $tabs as $slug => $label ) : ?>
					<a href="<?php echo esc_url( self::page_url( $slug ) ); ?>" class="nav-tab<?php echo $tab === $slug ? ' nav-tab-active' : ''; ?>"<?php echo $tab === $slug ? ' aria-current="page"' : ''; ?>>
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<?php if ( 'settings' === $tab ) : ?>
				<?php $this->render_settings_tab( $connected, $settings ); ?>
			<?php else : ?>
				<?php $this->render_dashboard_tab( $connected, $settings ); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Dashboard tab: connection and plan.
	 *
	 * @param bool  $connected Store connected.
	 * @param array $settings  Saved settings.
	 */
	private function render_dashboard_tab( $connected, $settings ) {
		?>
			<div class="card" style="max-width:640px">
				<?php if ( $connected ) : ?>
					<h2><?php esc_html_e( 'Connected', 'wtpbiz-photobook-designer' ); ?></h2>
					<p>
						<?php esc_html_e( 'Shop name:', 'wtpbiz-photobook-designer' ); ?>
						<code><?php echo esc_html( Photobook_Connection::shop_name() ); ?></code>
					</p>
					<p>
						<?php esc_html_e( 'Store URL:', 'wtpbiz-photobook-designer' ); ?>
						<code><?php echo esc_html( Photobook_Secure::store_url() ); ?></code>
					</p>
					<?php if ( Photobook_Secure::has_key() ) : ?>
						<p>
							<?php esc_html_e( 'Photobook key:', 'wtpbiz-photobook-designer' ); ?>
							<code>••••••••<?php echo esc_html( Photobook_Secure::key_hint() ); ?></code>
							<span class="dashicons dashicons-lock" style="color:#00a32a" title="<?php esc_attr_e( 'Stored encrypted', 'wtpbiz-photobook-designer' ); ?>"></span>
						</p>
					<?php else : ?>
						<div class="notice notice-warning inline">
							<p><?php esc_html_e( 'This store was connected with the old method and has no Photobook key. Disconnect and connect again to secure the connection.', 'wtpbiz-photobook-designer' ); ?></p>
						</div>
					<?php endif; ?>
					<?php if ( ! empty( $settings['connected_at'] ) ) : ?>
						<p>
							<?php esc_html_e( 'Connected on:', 'wtpbiz-photobook-designer' ); ?>
							<?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $settings['connected_at'] ) ); ?>
						</p>
					<?php endif; ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="photobook_disconnect">
						<?php wp_nonce_field( 'photobook_disconnect' ); ?>
						<?php submit_button( __( 'Disconnect store', 'wtpbiz-photobook-designer' ), 'secondary', 'submit', false, array( 'onclick' => "return confirm('" . esc_js( __( 'Disconnect this store from Photobook?', 'wtpbiz-photobook-designer' ) ) . "');" ) ); ?>
					</form>
				<?php else : ?>
					<h2><?php esc_html_e( 'Connect your store', 'wtpbiz-photobook-designer' ); ?></h2>
					<p><?php esc_html_e( 'Connect this WooCommerce store to your Photobook account to start your free trial and use photobook templates on your products.', 'wtpbiz-photobook-designer' ); ?></p>
					<p>
						<?php esc_html_e( 'Shop name:', 'wtpbiz-photobook-designer' ); ?>
						<code><?php echo esc_html( Photobook_Connection::shop_name() ); ?></code>
						<br><span class="description">
							<?php if ( '' !== Photobook_Connection::saved_shop_name() ) : ?>
								<?php esc_html_e( 'Saved when this store was first connected. Changing the Site Title does not change it.', 'wtpbiz-photobook-designer' ); ?>
							<?php else : ?>
								<?php
								printf(
									/* translators: %s: link to Settings → General */
									esc_html__( 'Taken from your Site Title (%s). Set it before connecting — it is saved when you connect and does not change after that.', 'wtpbiz-photobook-designer' ),
									'<a href="' . esc_url( admin_url( 'options-general.php' ) ) . '">' . esc_html__( 'Settings → General', 'wtpbiz-photobook-designer' ) . '</a>'
								);
								?>
							<?php endif; ?>
						</span>
					</p>
					<form id="photobook-connect-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" target="_blank">
						<input type="hidden" name="action" value="photobook_connect">
						<?php wp_nonce_field( 'photobook_connect' ); ?>
						<?php submit_button( __( 'Connect to Photobook', 'wtpbiz-photobook-designer' ), 'primary', 'submit', false ); ?>
					</form>
					<p id="photobook-connect-hint" class="description" hidden>
						<span class="spinner is-active" style="float:none;margin:0 4px 0 0"></span>
						<?php esc_html_e( 'Complete the registration in the new tab — this page will update automatically when your store is connected.', 'wtpbiz-photobook-designer' ); ?>
					</p>
				<?php endif; ?>
			</div>

			<?php if ( $connected ) : ?>
				<?php $this->render_plan_card(); ?>
			<?php endif; ?>

			<div class="card" style="max-width:640px;border-left:4px solid #dba617">
				<h2><?php esc_html_e( 'Removing the plugin', 'wtpbiz-photobook-designer' ); ?></h2>
				<p><?php echo esc_html( self::delete_warning_text() ); ?></p>
				<p class="description"><?php esc_html_e( 'To stop using Photobook for a while, deactivate the plugin instead of deleting it.', 'wtpbiz-photobook-designer' ); ?></p>
			</div>
		<?php
	}

	/**
	 * Settings tab: button settings and shortcode help.
	 *
	 * @param bool  $connected Store connected.
	 * @param array $settings  Saved settings.
	 */
	private function render_settings_tab( $connected, $settings ) {
		?>
			<?php if ( ! $connected ) : ?>
				<div class="notice notice-info inline" style="max-width:640px">
					<p>
						<?php esc_html_e( 'Connect your store first to use Photobook on your products.', 'wtpbiz-photobook-designer' ); ?>
						<a href="<?php echo esc_url( self::page_url() ); ?>"><?php esc_html_e( 'Go to Dashboard', 'wtpbiz-photobook-designer' ); ?></a>
					</p>
				</div>
			<?php else : ?>
				<div class="card" style="max-width:640px">
					<h2><?php esc_html_e( 'Personalise button', 'wtpbiz-photobook-designer' ); ?></h2>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="photobook_save_settings">
						<?php wp_nonce_field( 'photobook_save_settings' ); ?>
						<p>
							<label>
								<input type="checkbox" name="auto_button" value="1" <?php checked( Photobook_Connection::auto_button_enabled() ); ?>>
								<?php esc_html_e( 'Show the button automatically next to "Add to cart"', 'wtpbiz-photobook-designer' ); ?>
							</label>
						</p>
						<p class="description">
							<?php esc_html_e( 'Turn this off if you place the button yourself with the shortcode (for example in an Elementor product template), so it does not appear twice.', 'wtpbiz-photobook-designer' ); ?>
						</p>
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><label for="photobook_button_text"><?php esc_html_e( 'Product page button text', 'wtpbiz-photobook-designer' ); ?></label></th>
								<td>
									<input type="text" class="regular-text" id="photobook_button_text" name="button_text"
										value="<?php echo esc_attr( $settings['button_text'] ?? '' ); ?>"
										placeholder="<?php esc_attr_e( 'Personalise Design', 'wtpbiz-photobook-designer' ); ?>" maxlength="60">
									<p class="description"><?php esc_html_e( 'Button next to "Add to cart" on the product page.', 'wtpbiz-photobook-designer' ); ?></p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="photobook_shop_button_text"><?php esc_html_e( 'Shop page button text', 'wtpbiz-photobook-designer' ); ?></label></th>
								<td>
									<input type="text" class="regular-text" id="photobook_shop_button_text" name="shop_button_text"
										value="<?php echo esc_attr( $settings['shop_button_text'] ?? '' ); ?>"
										placeholder="<?php esc_attr_e( 'Personalise', 'wtpbiz-photobook-designer' ); ?>" maxlength="60">
									<p class="description"><?php esc_html_e( 'Replaces "Add to cart" for personalised products on shop and category pages.', 'wtpbiz-photobook-designer' ); ?></p>
								</td>
							</tr>
						</table>
						<p class="description"><?php esc_html_e( 'Leave empty to use the default text.', 'wtpbiz-photobook-designer' ); ?></p>
						<h3><?php esc_html_e( 'Shortcode', 'wtpbiz-photobook-designer' ); ?></h3>
						<p><code>[photobook_button]</code> — <?php esc_html_e( 'on a product page (uses the current product).', 'wtpbiz-photobook-designer' ); ?></p>
						<p><code>[photobook_button product_id="34"]</code> — <?php esc_html_e( 'for a specific product, anywhere on the site.', 'wtpbiz-photobook-designer' ); ?></p>
						<p><code>[photobook_button text="Design your book" class="my-class"]</code> — <?php esc_html_e( 'custom text and CSS class.', 'wtpbiz-photobook-designer' ); ?></p>
						<?php submit_button( __( 'Save settings', 'wtpbiz-photobook-designer' ) ); ?>
					</form>
				</div>
			<?php endif; ?>
		<?php
	}

	/**
	 * Number of products and variations that have a Template SKU.
	 */
	private static function template_sku_count() {
		$query = new WP_Query(
			array(
				'post_type'      => array( 'product', 'product_variation' ),
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin screens only, one count.
					array(
						'key'     => '_photobook_template_sku',
						'value'   => '',
						'compare' => '!=',
					),
				),
			)
		);
		return (int) $query->found_posts;
	}

	/**
	 * Warning text: deleting the plugin removes its data, deactivating keeps it.
	 */
	private static function delete_warning_text() {
		$count = self::template_sku_count();
		$text  = __( 'Deleting Photobook Designer permanently removes its data: the Template SKUs on your products, the store connection and the settings. After installing it again, every product must be set up again. Deactivating the plugin keeps everything.', 'wtpbiz-photobook-designer' );

		if ( $count > 0 ) {
			$text .= ' ' . sprintf(
				/* translators: %d: number of products/variations */
				_n( '%d product or variation currently has a Template SKU.', '%d products and variations currently have a Template SKU.', $count, 'wtpbiz-photobook-designer' ),
				$count
			);
		}
		return $text;
	}

	/**
	 * Photobook page URL, optionally on a tab (dashboard is the default).
	 *
	 * @param string $tab Tab slug.
	 */
	public static function page_url( $tab = '' ) {
		$url = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
		return ( '' !== $tab && 'dashboard' !== $tab ) ? add_query_arg( 'tab', $tab, $url ) : $url;
	}
}
