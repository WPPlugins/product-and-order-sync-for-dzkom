<?php
/**
 * Plugin bootstrap — one class per responsibility.
 *
 * Professional WordPress Plugin Development, Ch. 2 (Plugin Framework):
 * a single bootstrap class that wires the pieces together. Each
 * feature class registers its own hooks.
 *
 * @package Product_And_Order_Sync_For_DZKOM
 */

namespace DZKOM_WooCommerce_Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Plugin.
 */
class Plugin {

	/**
	 * Single instance (singleton).
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Settings handler.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Product importer.
	 *
	 * @var ProductImporter
	 */
	private $importer;

	/**
	 * Order sync handler.
	 *
	 * @var OrderSync
	 */
	private $order_sync;

	/**
	 * Orders-list column + Retry.
	 *
	 * @var OrderColumns
	 */
	private $order_columns;

	/**
	 * Get the single instance.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor. Private — use instance().
	 */
	private function __construct() {
		$this->settings      = new Settings();
		$this->importer      = new ProductImporter();
		$this->order_sync    = new OrderSync();
		$this->order_columns = new OrderColumns();
	}

	/**
	 * Wire everything up.
	 */
	public function run() {
		// No WooCommerce, no sync — admin notice instead of fatal errors.
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				function () {
					printf(
						'<div class="notice notice-error"><p>%s</p></div>',
						esc_html__( 'Product and Order Sync for DZKOM needs WooCommerce to be installed and active.', 'product-and-order-sync-for-dzkom' )
					);
				}
			);
			return;
		}

		$this->settings->register_hooks();
		$this->importer->register_hooks();
		$this->order_sync->register_hooks();
		$this->order_columns->register_hooks();
	}
}
