<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 *
 * Uses WordPress / WooCommerce APIs, plus one query to drop the plugin's own table.
 *
 * @package Photobook
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Options.
delete_option( 'photobook_settings' );
delete_option( 'photobook_version' );
delete_option( 'photobook_installed_at' );
delete_option( 'photobook_rewrite_version' );
delete_option( 'photobook_db_version' );
delete_option( 'photobook_secure' ); // Encrypted Photobook key + webhook secret.

// Per-user dismissal flag for the plan notice.
delete_metadata( 'user', 0, 'photobook_plan_notice_dismissed', '', true );

// Customers' saved designs (the plugin's own table).
global $wpdb;
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}photobook_saved_designs" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- removing the plugin's own table on uninstall.

// Transients. Short-lived ones (rate limit: 10 min) expire on their own
// and are removed by WordPress' daily expired-transient cleanup.
delete_transient( 'photobook_subscription' );
delete_transient( 'photobook_activation_redirect' );
delete_transient( 'photobook_connecting' );

// Product meta (assigned template), including variations.
delete_post_meta_by_key( '_photobook_template_sku' );

// Scheduled tasks.
wp_clear_scheduled_hook( 'photobook_cron' );
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'photobook_sync_order' );
}

// Order sync status meta (orders themselves and their Project IDs are kept).
$photobook_sync_keys = array( '_photobook_sync_status', '_photobook_sync_attempts', '_photobook_sync_error', '_photobook_synced_at' );

// Orders stored as posts (legacy storage).
foreach ( $photobook_sync_keys as $photobook_key ) {
	delete_post_meta_by_key( $photobook_key );
}

// Orders in WooCommerce High-Performance Order Storage (HPOS).
if ( function_exists( 'wc_get_orders' ) ) {
	$photobook_batches = 0;
	do {
		++$photobook_batches;
		$photobook_orders = wc_get_orders(
			array(
				'limit'      => 100,
				'return'     => 'objects',
				'type'       => 'shop_order',
				'status'     => 'any',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one-time cleanup on uninstall.
					array(
						'key'     => '_photobook_sync_status',
						'compare' => 'EXISTS',
					),
				),
			)
		);

		foreach ( $photobook_orders as $photobook_order ) {
			foreach ( $photobook_sync_keys as $photobook_key ) {
				$photobook_order->delete_meta_data( $photobook_key );
			}
			$photobook_order->save_meta_data();
		}
	} while ( count( $photobook_orders ) === 100 && $photobook_batches < 500 );
}
