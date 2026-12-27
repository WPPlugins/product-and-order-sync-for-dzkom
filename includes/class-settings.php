<?php
/**
 * Admin menu, Settings API, the Sync Products action and Reset.
 *
 * Plugin Handbook (D1) — Admin Menus (add_menu_page) and Settings
 * (register_setting); Professional WordPress Plugin Development,
 * Ch. 3 (Dashboard & Settings — add_menu_page, Settings API).
 *
 * @package Product_And_Order_Sync_For_DZKOM
 */

namespace DZKOM_WooCommerce_Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Settings.
 */
class Settings {

	use LogsErrors;

	/**
	 * Settings option group.
	 *
	 * @var string
	 */
	const OPTION_GROUP = 'dzkom_woocommerce_sync_options';

	/**
	 * Admin menu slug.
	 *
	 * @var string
	 */
	const MENU_SLUG = 'product-and-order-sync-for-dzkom';

	/**
	 * Transient prefix that carries the last Sync Products / Reset
	 * result to the page. The full key is suffixed with the current
	 * user ID (F-15) so administrators never see each other's result.
	 *
	 * @var string
	 */
	const TEST_TRANSIENT = 'dzkom_woo_sync_test_result';

	/**
	 * The masked placeholder shown in the API key field.
	 *
	 * When the saved form contains exactly this value, the stored key is
	 * kept unchanged.
	 *
	 * @var string
	 */
	const MASKED_KEY_PLACEHOLDER = '••••••••••••';

	/**
	 * Register WordPress hooks.
	 *
	 * Save and Sync Products are separate actions: Save only stores the
	 * settings (no API call), Sync Products tests the saved connection
	 * and re-fetches the product list without saving anything. Reset
	 * unlinks imported products so they can be added again.
	 */
	public function register_hooks() {
		add_action( 'admin_menu', array( $this, 'add_menu_page' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_init', array( $this, 'handle_sync_products' ) );
		add_action( 'admin_init', array( $this, 'handle_reset_imported' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
	}

	/**
	 * Enqueue the admin script + styles (tabs, modal, AJAX import,
	 * bulk add, order Retry) — only on this plugin's page and on the
	 * WooCommerce orders list.
	 *
	 * Plugin Handbook (D1), AJAX in Plugins / Server Side PHP and
	 * Enqueuing: scripts are enqueued from the admin_enqueue_scripts
	 * hook (never printed directly); the AJAX URL and a fresh nonce
	 * are passed with wp_localize_script(); all AJAX goes through
	 * wp-admin/admin-ajax.php.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 */
	public function enqueue_admin_assets( $hook_suffix ) {
		$screen    = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$screen_id = $screen ? $screen->id : '';

		$is_sync_page   = 'toplevel_page_' . self::MENU_SLUG === $hook_suffix || 'toplevel_page_' . self::MENU_SLUG === $screen_id;
		$is_orders_page = 'woocommerce_page_wc-orders' === $hook_suffix || 'woocommerce_page_wc-orders' === $screen_id || 'edit-shop_order' === $screen_id;

		if ( ! $is_sync_page && ! $is_orders_page ) {
			return;
		}

		if ( $is_sync_page && ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( $is_orders_page && ! $is_sync_page && ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}

		wp_enqueue_script(
			'dzkom-woo-sync-admin',
			plugins_url( 'assets/js/dzkom-admin.js', DZKOM_WOO_SYNC_FILE ),
			array( 'jquery' ),
			DZKOM_WOO_SYNC_VERSION,
			true
		);

		wp_localize_script(
			'dzkom-woo-sync-admin',
			'dzkomSync',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'dzkom_ajax' ),
				'i18n'    => array(
					'confirmAddTitle'   => __( 'Add this product?', 'product-and-order-sync-for-dzkom' ),
					'confirmAddBody'    => __( 'Are you sure you want to add this product?', 'product-and-order-sync-for-dzkom' ),
					'yes'               => __( 'Yes', 'product-and-order-sync-for-dzkom' ),
					'no'                => __( 'No', 'product-and-order-sync-for-dzkom' ),
					'close'             => __( 'Close', 'product-and-order-sync-for-dzkom' ),
					'adding'            => __( 'Adding…', 'product-and-order-sync-for-dzkom' ),
					'addedTitle'        => __( 'Product added', 'product-and-order-sync-for-dzkom' ),
					'updatedTitle'      => __( 'Product updated', 'product-and-order-sync-for-dzkom' ),
					'alreadyAdded'      => __( 'Already Added', 'product-and-order-sync-for-dzkom' ),
					'view'              => __( 'View', 'product-and-order-sync-for-dzkom' ),
					'edit'              => __( 'Edit', 'product-and-order-sync-for-dzkom' ),
					'failedTitle'       => __( 'Could not add product', 'product-and-order-sync-for-dzkom' ),
					'bulkProgressTitle' => __( 'Adding products…', 'product-and-order-sync-for-dzkom' ),
					'bulkDoneTitle'     => __( 'Products added', 'product-and-order-sync-for-dzkom' ),
					/* translators: %1$d: number of products added, %2$d: number that failed. */
					'bulkSummary'       => __( '%1$d product(s) added, %2$d failed.', 'product-and-order-sync-for-dzkom' ),
					'retrying'          => __( 'Retrying…', 'product-and-order-sync-for-dzkom' ),
					'retry'             => __( 'Retry', 'product-and-order-sync-for-dzkom' ),
					'retryFailedTitle'  => __( 'DZKOM sync failed', 'product-and-order-sync-for-dzkom' ),
					'selectProducts'    => __( 'Select at least one product first.', 'product-and-order-sync-for-dzkom' ),
					/* translators: %d: number of products selected. */
					'productsSelected'  => __( '%d product(s) selected', 'product-and-order-sync-for-dzkom' ),
				),
			)
		);

		wp_enqueue_style(
			'dzkom-woo-sync-admin',
			plugins_url( 'assets/css/dzkom-admin.css', DZKOM_WOO_SYNC_FILE ),
			array(),
			DZKOM_WOO_SYNC_VERSION
		);
	}

	/**
	 * Current tab of the Sync page: "settings" (default) or "products".
	 *
	 * @return string
	 */
	private function current_tab() {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'settings'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab switch.

		if ( ! in_array( $tab, array( 'settings', 'products' ), true ) ) {
			$tab = 'settings';
		}

		return $tab;
	}

	/**
	 * Read the saved settings.
	 *
	 * @return array{base_url: string, shop_id: string, api_key: string}
	 */
	public static function get_settings() {
		$defaults = array(
			'base_url' => '',
			'shop_id'  => '',
			'api_key'  => '',
		);

		$saved = get_option( DZKOM_WOO_SYNC_OPTION, array() );

		if ( ! is_array( $saved ) ) {
			return $defaults;
		}

		return array_merge( $defaults, $saved );
	}

	/**
	 * Is the connection set up? Base URL (with the shop ID in it, e.g.
	 * https://www.dzkom.com/s/23) plus API Key. No separate Shop ID
	 * field is needed any more — it is taken from the Base URL.
	 *
	 * @param array|null $settings Settings to check. Defaults to saved settings.
	 * @return bool
	 */
	public static function is_configured( $settings = null ) {
		if ( null === $settings ) {
			$settings = self::get_settings();
		}

		return ! empty( $settings['base_url'] )
			&& ! empty( $settings['api_key'] )
			&& ( ! empty( $settings['shop_id'] ) || '' !== self::shop_id_from_url( $settings['base_url'] ) );
	}

	/**
	 * Shop slug/ID taken from a shop URL such as https://www.dzkom.com/s/my-shop (numeric IDs from older installs still work).
	 *
	 * @param string $url Base URL.
	 * @return string Shop ID, or '' when the URL has no /s/{id} part.
	 */
	public static function shop_id_from_url( $url ) {
		if ( preg_match( '#/s/([A-Za-z0-9][A-Za-z0-9_-]*)#', (string) $url, $matches ) ) {
			return $matches[1];
		}

		return '';
	}

	/**
	 * Validate + normalize an API Base URL (F-01).
	 *
	 * The Base URL is administrator-configured and may be any public
	 * https host (there is deliberately no hardcoded host allowlist,
	 * so DZKOM shops on custom domains keep working). It must use
	 * the https scheme and must not contain userinfo, a query string
	 * or a fragment. The trailing slash is normalized away.
	 *
	 * @param string $url Raw URL.
	 * @return string|null Normalized URL ('' for empty input), or
	 *                     null when the URL is not acceptable.
	 */
	public static function validate_base_url( $url ) {
		$url = trim( (string) $url );

		if ( '' === $url ) {
			return '';
		}

		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts )
			|| 'https' !== strtolower( isset( $parts['scheme'] ) ? (string) $parts['scheme'] : '' )
			|| empty( $parts['host'] )
			|| isset( $parts['user'] ) || isset( $parts['pass'] )
			|| isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return null;
		}

		$normalized = 'https://' . strtolower( (string) $parts['host'] );

		if ( ! empty( $parts['port'] ) ) {
			$normalized .= ':' . (int) $parts['port'];
		}

		if ( ! empty( $parts['path'] ) ) {
			$normalized .= '/' . trim( (string) $parts['path'], '/' );
		}

		return rtrim( $normalized, '/' );
	}

	/**
	 * Per-user transient key for the Sync/Reset result (F-15).
	 *
	 * @return string
	 */
	public static function result_transient_key() {
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		return self::TEST_TRANSIENT . '_' . $user_id;
	}

	/**
	 * Mask an API key for display (F-04).
	 *
	 * Only the last 4 characters are shown (••••1234); no prefix is
	 * ever printed. Short keys show a generic placeholder so the
	 * whole key can never be revealed by the mask.
	 *
	 * @param string $key The API key.
	 * @return string Masked key, or a generic placeholder for short keys.
	 */
	public static function mask_key( $key ) {
		$key = (string) $key;

		if ( strlen( $key ) <= 8 ) {
			return self::MASKED_KEY_PLACEHOLDER;
		}

		return '••••' . substr( $key, -4 );
	}

	/**
	 * Add the plugin menu page.
	 */
	public function add_menu_page() {
		add_menu_page(
			__( 'DZKOM Sync', 'product-and-order-sync-for-dzkom' ),
			__( 'DZKOM Sync', 'product-and-order-sync-for-dzkom' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render_page' ),
			'dashicons-update',
			56
		);
	}

	/**
	 * Register the settings, section and fields (Settings API).
	 */
	public function register_settings() {
		register_setting(
			self::OPTION_GROUP,
			DZKOM_WOO_SYNC_OPTION,
			array(
				'type'              => 'array',
				// F-13: never autoload the option holding the API key.
				'autoload'          => false,
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
				'default'           => array(
					'base_url' => '',
					'shop_id'  => '',
					'api_key'  => '',
				),
			)
		);

		add_settings_section(
			'dzkom_connection',
			__( 'DZKOM Connection', 'product-and-order-sync-for-dzkom' ),
			array( $this, 'render_section_intro' ),
			self::MENU_SLUG
		);

		add_settings_field(
			'dzkom_base_url',
			__( 'API Base URL', 'product-and-order-sync-for-dzkom' ),
			array( $this, 'render_base_url_field' ),
			self::MENU_SLUG,
			'dzkom_connection'
		);

		add_settings_field(
			'dzkom_api_key',
			__( 'API Key', 'product-and-order-sync-for-dzkom' ),
			array( $this, 'render_api_key_field' ),
			self::MENU_SLUG,
			'dzkom_connection'
		);
	}

	/**
	 * Section intro text.
	 */
	public function render_section_intro() {
		echo '<p>' . esc_html__( 'Enter the DZKOM shop details. The product list is on the Products tab once the connection works.', 'product-and-order-sync-for-dzkom' ) . '</p>';
	}

	/**
	 * Base URL field.
	 */
	public function render_base_url_field() {
		$settings = self::get_settings();
		printf(
			'<input type="url" id="dzkom_base_url" name="%1$s[base_url]" value="%2$s" class="regular-text" placeholder="https://www.dzkom.com/s/my-shop" />',
			esc_attr( DZKOM_WOO_SYNC_OPTION ),
			esc_attr( $settings['base_url'] )
		);
		echo '<p class="description">' . esc_html__( 'Your DZKOM shop URL, e.g. https://www.dzkom.com/s/23 — the shop ID is taken from this URL, so no separate Shop ID is needed. The URL must start with https://.', 'product-and-order-sync-for-dzkom' ) . '</p>';
	}

	/**
	 * API key field. Shows the masked key, never the full key.
	 */
	public function render_api_key_field() {
		$settings = self::get_settings();
		$value    = ! empty( $settings['api_key'] ) ? self::mask_key( $settings['api_key'] ) : '';
		printf(
			'<input type="password" id="dzkom_api_key" name="%1$s[api_key]" value="%2$s" class="regular-text" autocomplete="new-password" />',
			esc_attr( DZKOM_WOO_SYNC_OPTION ),
			esc_attr( $value )
		);
		echo '<p class="description">' . esc_html__( 'Only the last 4 characters of the saved key are shown, and the key is never logged. Leave the masked value as it is to keep the saved key, or paste a new key to replace it.', 'product-and-order-sync-for-dzkom' ) . '</p>';
		// F-13: explicit way to remove the saved key.
		printf(
			'<p><label><input type="checkbox" name="%1$s[clear_api_key]" value="1" /> %2$s</label></p>',
			esc_attr( DZKOM_WOO_SYNC_OPTION ),
			esc_html__( 'Clear the saved API key when saving', 'product-and-order-sync-for-dzkom' )
		);
	}

	/**
	 * Sanitize the settings array.
	 *
	 * A submitted API key that equals the masked display value (or is
	 * empty) keeps the previously saved key.
	 *
	 * @param array $input Raw submitted values.
	 * @return array Sanitized values.
	 */
	public function sanitize_settings( $input ) {
		$old = self::get_settings();

		$output = array(
			'base_url' => '',
			'shop_id'  => '',
			'api_key'  => $old['api_key'],
		);

		if ( isset( $input['base_url'] ) ) {
			// F-01: https only, no userinfo/query/fragment. An
			// invalid URL is not saved (the previously saved URL is
			// kept) and the administrator is told why.
			$validated = self::validate_base_url( (string) $input['base_url'] );
			if ( null === $validated ) {
				$output['base_url'] = $old['base_url'];
				if ( function_exists( 'add_settings_error' ) ) {
					add_settings_error(
						DZKOM_WOO_SYNC_OPTION,
						'dzkom_base_url_invalid',
						__( 'The API Base URL was not saved: it must be an https URL with no username, password, query string or fragment (e.g. https://www.dzkom.com/s/23). The previously saved URL was kept.', 'product-and-order-sync-for-dzkom' )
					);
				}
			} else {
				$output['base_url'] = esc_url_raw( $validated );
			}
		}

		if ( isset( $input['shop_id'] ) ) {
			$output['shop_id'] = (string) absint( $input['shop_id'] );
		}

		// No Shop ID field on the form any more: take it from the Base URL.
		if ( '' === $output['shop_id'] ) {
			$output['shop_id'] = self::shop_id_from_url( $output['base_url'] );
		}

		if ( isset( $input['api_key'] ) ) {
			$submitted = trim( (string) $input['api_key'] );

			if ( '' !== $submitted && self::mask_key( $old['api_key'] ) !== $submitted && self::MASKED_KEY_PLACEHOLDER !== $submitted ) {
				$output['api_key'] = sanitize_text_field( $submitted );
			}
		}

		// F-13: the explicit clear checkbox wins over everything.
		if ( ! empty( $input['clear_api_key'] ) ) {
			$output['api_key'] = '';
		}

		return $output;
	}

	/**
	 * Handle the "Sync Products" button.
	 *
	 * A POST action (F-05: nonce + manage_options, no state-changing
	 * GET) that tests the SAVED
	 * connection and re-fetches the product list — nothing is saved
	 * here, so the connection can be tested without saving the form.
	 * The result is stored in a transient and shown as a notice after
	 * redirecting back to this page, where the product list below is
	 * reloaded live from the API.
	 */
	public function handle_sync_products() {
		if ( ! isset( $_POST['dzkom_sync_products'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified below before any action.
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'product-and-order-sync-for-dzkom' ) );
		}

		check_admin_referer( 'dzkom_sync_products' );

		$settings = self::get_settings();

		if ( ! self::is_configured( $settings ) ) {
			set_transient(
				self::result_transient_key(),
				array(
					'ok'      => false,
					'message' => __( 'Save your API Base URL (your shop URL, e.g. https://www.dzkom.com/s/23) and API Key first, then use Sync Products to test the connection.', 'product-and-order-sync-for-dzkom' ),
				),
				60
			);
		} else {
			$this->run_connection_test( $settings );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=products' ) );
		exit;
	}

	/**
	 * Handle the "Reset" button.
	 *
	 * A POST action (F-05: nonce + manage_options) that unlinks every imported
	 * product so it can be added again: it deletes the
	 * `_dzkom_product_id` link meta from all WooCommerce products.
	 * Nothing else is touched — no product, variation, image, order or
	 * setting is deleted, and the `_dzkom_variant_id` meta on variations
	 * is kept, so re-importing a product that still exists updates it
	 * (matched by SKU) with its variations intact, instead of creating
	 * a duplicate.
	 *
	 * Why this exists: the product list shows "Already Added" for a
	 * product whose `_dzkom_product_id` meta is present. If the client
	 * removed the WooCommerce product (e.g. moved it to Trash, where the
	 * meta still exists), the row stays "Already Added" and the product
	 * cannot be added again. Reset clears the link, so every row shows
	 * "Add Product" again. delete_post_meta_by_key() (F-11) covers
	 * every post status, including Trash, and cleans the meta cache.
	 */
	public function handle_reset_imported() {
		if ( ! isset( $_POST['dzkom_reset_imported'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified below before any action.
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'product-and-order-sync-for-dzkom' ) );
		}

		check_admin_referer( 'dzkom_reset_imported' );

		// F-11: bulk delete with cache cleaning, no direct query.
		$count = (int) delete_post_meta_by_key( '_dzkom_product_id' );

		$this->log_error(
			'reset',
			sprintf(
				/* translators: %d: number of products unlinked by Reset. */
				__( 'Reset: unlinked %d product(s). Previously added products can be added again.', 'product-and-order-sync-for-dzkom' ),
				$count
			)
		);

		set_transient(
			self::result_transient_key(),
			array(
				'ok'      => true,
				'message' => sprintf(
					/* translators: %d: number of products unlinked by Reset. */
					__( 'Reset done. %d product(s) unlinked — previously added products can be added again. No WooCommerce products were deleted.', 'product-and-order-sync-for-dzkom' ),
					$count
				),
			),
			60
		);

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=products' ) );
		exit;
	}

	/**
	 * Test the connection against the given settings.
	 *
	 * Calls GET /s/{shopId}/api/products?page=1&limit=1 and stores the
	 * result in a transient so the settings page can show it as a notice.
	 *
	 * @param array $settings Settings to test with (saved settings).
	 */
	public function run_connection_test( $settings ) {
		$client = new ApiClient( $settings );
		$result = $client->get_products( 1, 1, '' );

		if ( is_wp_error( $result ) ) {
			set_transient(
				self::result_transient_key(),
				array(
					'ok'      => false,
					'message' => $client->error_message( $result ),
				),
				60
			);
			$this->log_error( 'connection', $client->error_message( $result ) );
			return;
		}

		set_transient(
			self::result_transient_key(),
			array(
				'ok'      => true,
				'message' => sprintf(
					/* translators: %d: total number of products in the DZKOM shop. */
					__( 'Connection OK. The DZKOM shop has %d active product(s).', 'product-and-order-sync-for-dzkom' ),
					isset( $result['total'] ) ? absint( $result['total'] ) : 0
				),
			),
			60
		);
	}

	/**
	 * Render the whole admin page: two tabs — Settings and Products.
	 *
	 * Tab links are plain GET links; the tabs, cards, table and
	 * buttons are styled to look like the DZKOM dashboard
	 * (assets/css/dzkom-admin.css). The default tab is Settings, so
	 * the old page URL keeps working. Sync Products and Reset redirect
	 * to the Products tab, where their effect is visible.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'product-and-order-sync-for-dzkom' ) );
		}

		$this->render_notices();

		$tab = $this->current_tab();

		echo '<div class="wrap dzkom-wrap">';
		echo '<h1>' . esc_html__( 'DZKOM Sync', 'product-and-order-sync-for-dzkom' ) . '</h1>';

		echo '<h2 class="nav-tab-wrapper">';
		printf(
			'<a href="%1$s" class="nav-tab%2$s">%3$s</a>',
			esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=settings' ) ),
			'settings' === $tab ? ' nav-tab-active' : '',
			esc_html__( 'Settings', 'product-and-order-sync-for-dzkom' )
		);
		printf(
			'<a href="%1$s" class="nav-tab%2$s">%3$s</a>',
			esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=products' ) ),
			'products' === $tab ? ' nav-tab-active' : '',
			esc_html__( 'Products', 'product-and-order-sync-for-dzkom' )
		);
		echo '</h2>';

		if ( 'products' === $tab ) {
			$this->render_products_tab();
		} else {
			$this->render_settings_tab();
		}

		echo '</div>';
	}

	/**
	 * Settings tab: the DZKOM connection form + recent log.
	 */
	private function render_settings_tab() {
		// Settings form (WordPress Settings API). Only the connection
		// settings live here, with the Save button: Save stores the
		// settings only. Sync Products and Reset are product actions,
		// so they live on the Products tab.
		// The form sits in a DZKOM-style white card.
		echo '<div class="dzkom-card dzkom-settings-card">';
		echo '<form method="post" action="options.php">';
		settings_fields( self::OPTION_GROUP );
		do_settings_sections( self::MENU_SLUG );
		echo '<div class="dzkom-settings-actions">';
		submit_button( __( 'Save', 'product-and-order-sync-for-dzkom' ), 'primary dzkom-save-button', 'submit', false );
		echo '</div>';
		echo '</form>';
		echo '</div>';

		// Recent log.
		$this->render_log_section();
	}

	/**
	 * Products tab: the DZKOM product list + bulk add.
	 *
	 * The "Add Products" button stays disabled until at least one
	 * product checkbox is checked (JavaScript enables it). Clicking it
	 * imports the selected products one by one over AJAX and shows
	 * per-product progress, then a confirmation popup. No step reloads
	 * the page. Sync Products and Reset sit in the same toolbar:
	 * they are product actions, not settings. The search form keeps
	 * the tab (hidden tab field) so a search stays on the Products tab.
	 */
	private function render_products_tab() {
		echo '<h2>' . esc_html__( 'DZKOM Products', 'product-and-order-sync-for-dzkom' ) . '</h2>';

		if ( ! self::is_configured() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Enter your API Base URL and API Key on the Settings tab and save to load the product list.', 'product-and-order-sync-for-dzkom' ) . '</p></div>';
			return;
		}

		echo '<div class="dzkom-card dzkom-products-card">';

		if ( ! class_exists( 'WP_List_Table' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
		}

		$table = new ProductListTable();
		$table->prepare_items();

		if ( '' !== $table->get_load_error() ) {
			printf(
				'<div class="notice notice-error inline"><p>%s</p></div>',
				esc_html( $table->get_load_error() )
			);
		}

		echo '<div class="dzkom-products-toolbar">';
		printf(
			'<button type="button" id="dzkom-bulk-add" class="button button-primary" disabled>%s</button>',
			esc_html__( 'Add Products', 'product-and-order-sync-for-dzkom' )
		);
		echo ' <span id="dzkom-bulk-count" class="description"></span>';
		echo ' ';
		// Sync Products and Reset are product actions, so they live
		// here on the Products tab: Sync tests the saved connection
		// and re-fetches the list without saving; Reset unlinks
		// imported products so they can be added again.
		// F-05: Sync and Reset are POST forms (nonce + capability),
		// never state-changing GET links.
		printf(
			'<form method="post" action="%1$s" class="dzkom-inline-form">',
			esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=products' ) )
		);
		wp_nonce_field( 'dzkom_sync_products' );
		echo '<input type="hidden" name="dzkom_sync_products" value="1" />';
		printf(
			'<button type="submit" class="button button-secondary">%s</button>',
			esc_html__( 'Sync Products', 'product-and-order-sync-for-dzkom' )
		);
		echo '</form> ';
		printf(
			'<form method="post" action="%1$s" class="dzkom-inline-form" onsubmit="return confirm(\'%2$s\');">',
			esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=products' ) ),
			esc_js( __( 'Reset will unlink all imported products so they can be added again. No WooCommerce products will be deleted. Continue?', 'product-and-order-sync-for-dzkom' ) )
		);
		wp_nonce_field( 'dzkom_reset_imported' );
		echo '<input type="hidden" name="dzkom_reset_imported" value="1" />';
		printf(
			'<button type="submit" class="button button-secondary">%s</button>',
			esc_html__( 'Reset', 'product-and-order-sync-for-dzkom' )
		);
		echo '</form>';
		echo '</div>';

		echo '<div id="dzkom-bulk-progress" class="dzkom-bulk-progress" hidden>';
		echo '<h3>' . esc_html__( 'Adding products…', 'product-and-order-sync-for-dzkom' ) . '</h3>';
		echo '<ul id="dzkom-bulk-progress-list"></ul>';
		echo '</div>';

		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::MENU_SLUG ) . '" />';
		echo '<input type="hidden" name="tab" value="products" />';
		$table->search_box( __( 'Search products', 'product-and-order-sync-for-dzkom' ), 'dzkom-product' );
		$table->display();
		echo '</form>';
		echo '</div>';
	}

	/**
	 * Show the connection-test / Reset result notice.
	 */
	private function render_notices() {
		// Sync Products / Reset result (set by the POST action, shown
		// after redirect). Keyed per user (F-15). No request
		// parameters are reflected here (F-06).
		$test = get_transient( self::result_transient_key() );
		if ( is_array( $test ) && isset( $test['message'] ) ) {
			delete_transient( self::result_transient_key() );
			$class = ! empty( $test['ok'] ) ? 'notice-success' : 'notice-error';
			printf(
				'<div class="notice %1$s is-dismissible"><p>%2$s</p></div>',
				esc_attr( $class ),
				esc_html( $test['message'] )
			);
		}

		settings_errors();
	}

	/**
	 * Render the recent plugin log (read-only).
	 */
	private function render_log_section() {
		$entries = $this->get_log_entries();

		echo '<div class="dzkom-card">';
		echo '<h2>' . esc_html__( 'Recent Log', 'product-and-order-sync-for-dzkom' ) . '</h2>';

		if ( empty( $entries ) ) {
			echo '<p>' . esc_html__( 'No log entries yet. Failed order syncs and connection errors will appear here.', 'product-and-order-sync-for-dzkom' ) . '</p>';
			echo '</div>';
			return;
		}

		echo '<table class="widefat striped dzkom-log-table"><thead><tr>';
		echo '<th>' . esc_html__( 'Time', 'product-and-order-sync-for-dzkom' ) . '</th>';
		echo '<th>' . esc_html__( 'Type', 'product-and-order-sync-for-dzkom' ) . '</th>';
		echo '<th>' . esc_html__( 'Message', 'product-and-order-sync-for-dzkom' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $entries as $entry ) {
			printf(
				'<tr><td>%1$s</td><td>%2$s</td><td>%3$s</td></tr>',
				esc_html( isset( $entry['time'] ) ? $entry['time'] : '' ),
				esc_html( isset( $entry['type'] ) ? $entry['type'] : '' ),
				esc_html( isset( $entry['message'] ) ? $entry['message'] : '' )
			);
		}

		echo '</tbody></table>';
		echo '</div>';
	}
}
