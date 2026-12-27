<?php
/**
 * Shared API client access for the Product and Order Sync for DZKOM plugin.
 *
 * Any class that talks to DZKOM uses this trait instead of building its
 * own client, so the settings are read in one place only.
 *
 * @package Product_And_Order_Sync_For_DZKOM
 */

namespace DZKOM_WooCommerce_Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Trait HasApiClient.
 */
trait HasApiClient {

	/**
	 * The shared API client instance.
	 *
	 * @var ApiClient|null
	 */
	private $api_client = null;

	/**
	 * Get the API client, built from the saved settings.
	 *
	 * @return ApiClient
	 */
	protected function api() {
		if ( null === $this->api_client ) {
			$this->api_client = new ApiClient( Settings::get_settings() );
		}

		return $this->api_client;
	}
}
