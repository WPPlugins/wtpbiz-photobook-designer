<?php
/**
 * Core plugin class.
 *
 * @package Photobook
 */

defined( 'ABSPATH' ) || exit;

final class Photobook {

	/**
	 * Single instance.
	 *
	 * @var Photobook|null
	 */
	private static $instance = null;

	/**
	 * Get the single instance.
	 *
	 * @return Photobook
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( $this, 'woocommerce_missing_notice' ) );
			return;
		}

		$this->maybe_upgrade();
		$this->init_hooks();
	}

	/**
	 * Register hooks. Feature modules will be loaded from here.
	 */
	private function init_hooks() {
		require_once PHOTOBOOK_PATH . 'includes/class-photobook-connection.php';
		require_once PHOTOBOOK_PATH . 'includes/class-photobook-secure.php';
		new Photobook_Secure(); // REST POST /photobook/v1/keys receives the keys from Photobook.

		if ( is_admin() ) {
			require_once PHOTOBOOK_PATH . 'includes/class-photobook-admin.php';
			new Photobook_Admin();
		}

		require_once PHOTOBOOK_PATH . 'includes/class-photobook-product.php';
		require_once PHOTOBOOK_PATH . 'includes/class-photobook-cart.php';
		new Photobook_Cart();

		require_once PHOTOBOOK_PATH . 'includes/class-photobook-order-sync.php';
		new Photobook_Order_Sync();

		// My Account → Saved designs (the endpoint is registered on every request so permalinks stay valid).
		require_once PHOTOBOOK_PATH . 'includes/class-photobook-saved-designs.php';
		new Photobook_Saved_Designs();

		if ( is_admin() ) {
			new Photobook_Product();
		} else {
			require_once PHOTOBOOK_PATH . 'includes/class-photobook-frontend.php';
			require_once PHOTOBOOK_PATH . 'includes/class-photobook-editor.php';
			new Photobook_Frontend();
			new Photobook_Editor();
		}
	}

	/**
	 * Run activation routine again if the stored version is older (e.g. plugin updated via FTP).
	 */
	private function maybe_upgrade() {
		if ( version_compare( get_option( 'photobook_version', '0' ), PHOTOBOOK_VERSION, '<' ) ) {
			Photobook_Activator::activate();
		}
	}

	public function woocommerce_missing_notice() {
		echo '<div class="notice notice-error"><p>' .
			esc_html__( 'Photobook Designer requires WooCommerce to be installed and active.', 'wtpbiz-photobook-designer' ) .
			'</p></div>';
	}
}
