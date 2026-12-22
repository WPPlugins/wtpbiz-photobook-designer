<?php
/**
 * Plugin Name:       WTPBiz Photobook Designer for WooCommerce
 * Description:       Photobook builder for WooCommerce.
 * Version:           1.0.1
 * Requires at least: 6.5
 * Requires PHP:      8.0
 * Requires Plugins:  woocommerce
 * Author:            WTPBIZ
 * Author URI:        https://wtpbiz.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wtpbiz-photobook-designer
 * Domain Path:       /languages
 *
 * WC requires at least: 8.0
 * WC tested up to:      11.3
 *
 * @package Photobook
 */

defined( 'ABSPATH' ) || exit;

define( 'PHOTOBOOK_VERSION', '1.0.1' );
define( 'PHOTOBOOK_FILE', __FILE__ );
define( 'PHOTOBOOK_PATH', plugin_dir_path( __FILE__ ) );
define( 'PHOTOBOOK_URL', plugin_dir_url( __FILE__ ) );
define( 'PHOTOBOOK_BASENAME', plugin_basename( __FILE__ ) );

require_once PHOTOBOOK_PATH . 'includes/class-photobook-activator.php';
require_once PHOTOBOOK_PATH . 'includes/class-photobook-deactivator.php';
require_once PHOTOBOOK_PATH . 'includes/class-photobook.php';

register_activation_hook( __FILE__, array( 'Photobook_Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Photobook_Deactivator', 'deactivate' ) );

// Declare compatibility with WooCommerce High-Performance Order Storage.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

/**
 * Main plugin instance.
 *
 * @return Photobook
 */
function photobook() {
	return Photobook::instance();
}

add_action( 'plugins_loaded', 'photobook' );
