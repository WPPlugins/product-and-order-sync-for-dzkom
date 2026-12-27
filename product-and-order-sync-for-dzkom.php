<?php
/**
 * Plugin Name:       Product and Order Sync for DZKOM
 * Plugin URI:        https://www.dzkom.com
 * Description:       Import DZKOM products into WooCommerce and send checkout orders containing them to DZKOM, with a Delivered/Retry status column.
 * Version:           1.1.6
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.0
 * WC tested up to:   11.3
 * Author:            Creative Software
 * Author URI:        https://creativesoftware.com.bd
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       product-and-order-sync-for-dzkom
 * Domain Path:       /languages
 *
 * @package Product_And_Order_Sync_For_DZKOM
 *
 * Copyright (C) 2026 Creative Software
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version. See the LICENSE file.
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Plugin constants.
define( 'DZKOM_WOO_SYNC_VERSION', '1.1.6' );
define( 'DZKOM_WOO_SYNC_FILE', __FILE__ );
define( 'DZKOM_WOO_SYNC_PATH', plugin_dir_path( __FILE__ ) );
define( 'DZKOM_WOO_SYNC_URL', plugin_dir_url( __FILE__ ) );
define( 'DZKOM_WOO_SYNC_SLUG', 'product-and-order-sync-for-dzkom' );
define( 'DZKOM_WOO_SYNC_TEXT_DOMAIN', 'product-and-order-sync-for-dzkom' );
define( 'DZKOM_WOO_SYNC_OPTION', 'dzkom_woocommerce_sync_settings' );
define( 'DZKOM_WOO_SYNC_LOG_OPTION', 'dzkom_woocommerce_sync_log' );

/**
 * PSR-4-style autoloader for this plugin.
 *
 * Maps the DZKOM_WooCommerce_Sync namespace to the includes/ directory:
 *   DZKOM_WooCommerce_Sync\ApiClient -> includes/class-api-client.php
 *   DZKOM_WooCommerce_Sync\LogsErrors (trait) -> includes/trait-logs-errors.php
 *
 * Pattern: Advanced PHP Programming (Schlossnagle), autoloading chapter —
 * class name to file, loaded on demand. Modern form uses
 * spl_autoload_register() (the book's __autoload() is PHP 5 era and is
 * not used here).
 *
 * @param string $class_name Fully-qualified class name.
 */
function dzkom_woo_sync_autoload( $class_name ) {
	$prefix = 'DZKOM_WooCommerce_Sync\\';

	if ( 0 !== strpos( $class_name, $prefix ) ) {
		return;
	}

	$relative = substr( $class_name, strlen( $prefix ) );
	$slug     = strtolower( preg_replace( '/(?<!^)[A-Z]/', '-$0', $relative ) );

	// Try the class file first, then the trait file.
	$class_file = DZKOM_WOO_SYNC_PATH . 'includes/class-' . $slug . '.php';
	$trait_file = DZKOM_WOO_SYNC_PATH . 'includes/trait-' . $slug . '.php';

	if ( file_exists( $class_file ) ) {
		require_once $class_file;
	} elseif ( file_exists( $trait_file ) ) {
		require_once $trait_file;
	}
}

spl_autoload_register( 'dzkom_woo_sync_autoload' );

/**
 * Declare compatibility with WooCommerce HPOS (custom order tables)
 * and the Cart/Checkout blocks. The plugin has no cart/checkout UI
 * and sends Checkout-block orders via the Store API hook, so both
 * declarations are accurate.
 *
 * WooCommerce Docs (D5) / WooCommerce REST API doc (D4): HPOS is the
 * modern order storage. This plugin only uses WooCommerce CRUD
 * (wc_get_order(), $order->update_meta_data(), $product->save()), so it
 * works with both legacy posts storage and HPOS.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', DZKOM_WOO_SYNC_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', DZKOM_WOO_SYNC_FILE, true );
		}
	}
);

/**
 * Activation: make sure WooCommerce is active, then set defaults.
 *
 * Plugin Handbook (D1) — activation hooks run once, on activation.
 */
register_activation_hook(
	DZKOM_WOO_SYNC_FILE,
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			deactivate_plugins( plugin_basename( DZKOM_WOO_SYNC_FILE ) );
			wp_die(
				esc_html__( 'Product and Order Sync for DZKOM needs WooCommerce to be installed and active.', 'product-and-order-sync-for-dzkom' )
			);
		}

		if ( false === get_option( DZKOM_WOO_SYNC_OPTION ) ) {
			// F-13: autoload=false — the settings hold the API key and
			// are only needed in wp-admin / at checkout.
			add_option(
				DZKOM_WOO_SYNC_OPTION,
				array(
					'base_url' => '',
					'shop_id'  => '',
					'api_key'  => '',
				),
				'',
				false
			);
		}
	}
);

// No load_plugin_textdomain() call: translations for plugins hosted
// on WordPress.org are loaded automatically by WordPress core
// (Plugin Handbook, D1 — Internationalization). The languages/*.pot
// template is shipped for translators only; no .mo files are bundled.

// Boot the plugin once every plugin is loaded.
//
// The bootstrap must NOT run at file-load time: plugins load in the
// order stored in the active_plugins option, and this plugin can load
// before WooCommerce — class_exists( 'WooCommerce' ) would then be
// false and the hooks would never register. plugins_loaded fires
// after all plugins are loaded (Plugin Handbook, D1 — Hooks), so
// WooCommerce is available by then.
add_action(
	'plugins_loaded',
	function () {
		DZKOM_WooCommerce_Sync\Plugin::instance()->run();
	}
);
