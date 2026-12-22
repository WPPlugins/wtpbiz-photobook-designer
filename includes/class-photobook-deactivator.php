<?php
/**
 * Deactivation routine. Data is kept; it is removed only in uninstall.php.
 *
 * @package Photobook
 */

defined( 'ABSPATH' ) || exit;

class Photobook_Deactivator {

	public static function deactivate() {
		wp_clear_scheduled_hook( 'photobook_cron' );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'photobook_sync_order' );
		}
		flush_rewrite_rules();
	}
}
