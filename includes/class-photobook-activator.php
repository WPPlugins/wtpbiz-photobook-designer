<?php
/**
 * Activation routine.
 *
 * @package Photobook
 */

defined( 'ABSPATH' ) || exit;

class Photobook_Activator {

	/**
	 * Runs on plugin activation (and on version upgrade).
	 */
	public static function activate() {
		if ( version_compare( PHP_VERSION, '8.0', '<' ) ) {
			deactivate_plugins( PHOTOBOOK_BASENAME );
			wp_die( esc_html__( 'Photobook Designer requires PHP 8.0 or higher.', 'wtpbiz-photobook-designer' ) );
		}

		// Default settings (connection to the Next.js admin is stored here).
		add_option(
			'photobook_settings',
			array(
				'shop_id' => '',
			),
			'',
			false
		);

		// Show the connection screen right after activation.
		set_transient( 'photobook_activation_redirect', 1, 30 );

		update_option( 'photobook_version', PHOTOBOOK_VERSION );

		if ( ! get_option( 'photobook_installed_at' ) ) {
			update_option( 'photobook_installed_at', time() );
		}

		flush_rewrite_rules();
	}
}
