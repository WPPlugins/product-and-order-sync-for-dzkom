<?php
/**
 * Uninstall cleanup for Product and Order Sync for DZKOM.
 *
 * Removes the plugin's own options (settings incl. the API key, and
 * the log), its result transients, and the private
 * `_dzkom_buying_price` product meta (cost data must not be left
 * behind). Imported WooCommerce products, their DZKOM link meta
 * (`_dzkom_product_id`, `_dzkom_variant_id`) and order meta are
 * deliberately kept: uninstalling the plugin must never delete
 * store products or order history, and keeping the link meta lets
 * a later reinstall recognise already-imported products instead of
 * duplicating them (see the readme FAQ).
 *
 * @package Product_And_Order_Sync_For_DZKOM
 */

// Exit if not called by WordPress uninstall.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'dzkom_woocommerce_sync_settings' );
delete_option( 'dzkom_woocommerce_sync_log' );
delete_transient( 'dzkom_woo_sync_test_result' );

// Per-user result transients (F-15) and any order send locks (F-18).
global $wpdb;
if ( isset( $wpdb ) && is_object( $wpdb ) ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall-only cleanup of this plugin's own transients by prefix.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_dzkom_woo_sync_test_result_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_dzkom_woo_sync_test_result_' ) . '%',
			$wpdb->esc_like( '_transient_dzkom_woo_sync_order_lock_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_dzkom_woo_sync_order_lock_' ) . '%'
		)
	);
}

// Private cost data is removed; product/order link meta is kept.
delete_post_meta_by_key( '_dzkom_buying_price' );
