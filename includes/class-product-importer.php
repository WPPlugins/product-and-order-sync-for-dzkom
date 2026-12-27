<?php
/**
 * Imports one DZKOM product into WooCommerce.
 *
 * WooCommerce Docs (D5) — products, variable products and variations;
 * Professional WordPress Plugin Development, Ch. 8 (Content) for
 * post/meta handling via CRUD. All product data comes from the DZKOM
 * API; prices are never set by the store.
 *
 * @package Product_And_Order_Sync_For_DZKOM
 */

namespace DZKOM_WooCommerce_Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ProductImporter.
 */
class ProductImporter {

	use HasApiClient;
	use LogsErrors;

	/**
	 * Register WordPress hooks.
	 *
	 * AJAX only (single import + bulk import, one product per
	 * request) so the page never reloads. The old admin-post import
	 * handler was removed in 1.1.0 (F-06): it was dead UI surface
	 * with divergent logic and reflected notice parameters.
	 */
	public function register_hooks() {
		add_action( 'wp_ajax_dzkom_import_product', array( $this, 'handle_ajax_import_product' ) );
	}

	/**
	 * Handle one product import over AJAX (single add + bulk add).
	 *
	 * Plugin Handbook (D1), AJAX in Plugins: logged-in-only
	 * `wp_ajax_` action; the nonce is verified first with
	 * check_ajax_referer(), then the manage_options capability, then
	 * the answer goes out with wp_send_json_success/error.
	 */
	public function handle_ajax_import_product() {
		if ( ! check_ajax_referer( 'dzkom_ajax', 'nonce', false ) ) {
			wp_send_json_error(
				array( 'message' => __( 'Security check failed. Reload the page and try again.', 'product-and-order-sync-for-dzkom' ) ),
				403
			);
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error(
				array( 'message' => __( 'You do not have permission to import products.', 'product-and-order-sync-for-dzkom' ) ),
				403
			);
		}

		$product_id = isset( $_POST['dzkom_product_id'] ) ? absint( wp_unslash( $_POST['dzkom_product_id'] ) ) : 0;
		// F-22 hints from the list row, used to narrow the API search.
		$hints = array(
			'slug' => isset( $_POST['dzkom_product_slug'] ) ? sanitize_title( wp_unslash( $_POST['dzkom_product_slug'] ) ) : '',
			'sku'  => isset( $_POST['dzkom_product_sku'] ) ? sanitize_text_field( wp_unslash( $_POST['dzkom_product_sku'] ) ) : '',
		);

		if ( 0 === $product_id ) {
			wp_send_json_error(
				array( 'message' => __( 'Missing product ID.', 'product-and-order-sync-for-dzkom' ) ),
				400
			);
		}

		try {
			$result = $this->import_by_id( $product_id, $hints );
		} catch ( \Throwable $e ) {
			// Never let a WooCommerce data exception (e.g. duplicate SKU)
			// bubble up as an opaque HTTP 500. F-08: the raw exception
			// body is neither stored nor returned — a sanitized summary
			// goes to the log, a generic message to the user.
			$this->log_error( 'import', 'Import failed: ' . $this->exception_summary( $e ) );
			wp_send_json_error( array( 'message' => __( 'The product could not be imported. Check the DZKOM Sync log for details.', 'product-and-order-sync-for-dzkom' ) ) );
		}

		if ( is_wp_error( $result ) ) {
			// Redacted at the source: API errors may echo the key/PII.
			$message = $this->api()->error_message( $result );
			$this->log_error( 'import', $message );
			wp_send_json_error( array( 'message' => $message ) );
		}

		wp_send_json_success( $result );
	}

	/**
	 * Import one DZKOM product by its API ID.
	 *
	 * The product is re-fetched from the API first (the list the row
	 * came from may be stale).
	 *
	 * @param int   $product_id DZKOM product ID.
	 * @param array $hints      Optional slug/sku from the list row,
	 *                          used to narrow the API search (F-22).
	 * @return array|\WP_Error Array with product_id, updated flag, name
	 *                        and View/Edit links — or WP_Error.
	 */
	public function import_by_id( $product_id, $hints = array() ) {
		$product_id = (int) $product_id;

		if ( $product_id <= 0 ) {
			return new \WP_Error(
				'dzkom_import_no_id',
				__( 'Missing product ID.', 'product-and-order-sync-for-dzkom' )
			);
		}

		$product = $this->find_product_by_id( $product_id, is_array( $hints ) ? $hints : array() );

		if ( is_wp_error( $product ) ) {
			return $product;
		}

		if ( null === $product ) {
			return new \WP_Error(
				'dzkom_import_not_found',
				sprintf(
					/* translators: %d: DZKOM product ID. */
					__( 'Product %d could not be found in the DZKOM catalog. It may have been removed or deactivated in DZKOM; click Sync Products to refresh the list.', 'product-and-order-sync-for-dzkom' ),
					$product_id
				)
			);
		}

		$imported = $this->import( $product );

		if ( is_wp_error( $imported ) ) {
			return $imported;
		}

		$wc_product = wc_get_product( $imported['product_id'] );

		return array(
			'product_id' => (int) $imported['product_id'],
			'updated'    => (bool) $imported['updated'],
			'name'       => $wc_product ? $wc_product->get_name() : '',
			'view_url'   => $wc_product ? $wc_product->get_permalink() : '',
			'edit_url'   => $wc_product ? get_edit_post_link( $imported['product_id'], '' ) : '',
		);
	}

	/**
	 * Find one product in the API by ID (F-22).
	 *
	 * The API has no single-product endpoint, so the product is
	 * located in the list endpoint: first narrowed with the `q`
	 * search using the row's SKU/slug when available, then by paging
	 * the full catalog (100 per page) until the ID is found or the
	 * catalog total is exhausted, with a sane cap of 100 pages
	 * (10,000 products). There is no silent 500-product ceiling: if
	 * the cap is reached the administrator gets a clear error.
	 *
	 * @param int   $product_id DZKOM product ID.
	 * @param array $hints      Optional slug/sku search hints.
	 * @return array|null|\WP_Error Product data, null when the whole
	 *                             catalog was searched without a
	 *                             match, or WP_Error on API failure
	 *                             / search cap.
	 */
	private function find_product_by_id( $product_id, $hints = array() ) {
		$searches = array();
		foreach ( array( 'sku', 'slug' ) as $key ) {
			if ( ! empty( $hints[ $key ] ) && is_string( $hints[ $key ] ) ) {
				$term = trim( $hints[ $key ] );
				if ( '' !== $term && ! in_array( $term, $searches, true ) ) {
					$searches[] = $term;
				}
			}
		}
		$searches[] = '';

		foreach ( $searches as $search ) {
			$found = $this->scan_products_for_id( $product_id, $search );
			if ( is_wp_error( $found ) || is_array( $found ) ) {
				return $found;
			}
			// null: this search was exhausted without a match; a
			// stale hint must not hide the product, so fall through
			// to the next (finally unfiltered) scan.
		}

		return null;
	}

	/**
	 * Page one product-list query looking for an ID (F-22).
	 *
	 * @param int    $product_id DZKOM product ID.
	 * @param string $search     `q` search term, '' for the full list.
	 * @return array|null|\WP_Error Product, null when exhausted, or
	 *                             WP_Error on API failure / cap.
	 */
	private function scan_products_for_id( $product_id, $search ) {
		$per_page  = 100;
		$max_pages = 100;

		for ( $page = 1; $page <= $max_pages; $page++ ) {
			$result = $this->api()->get_products( $page, $per_page, $search );

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			$items = isset( $result['items'] ) && is_array( $result['items'] ) ? $result['items'] : array();

			foreach ( $items as $item ) {
				if ( is_array( $item ) && isset( $item['id'] ) && (int) $item['id'] === (int) $product_id ) {
					return $item;
				}
			}

			$total = isset( $result['total'] ) ? (int) $result['total'] : count( $items );

			if ( empty( $items ) || $page * $per_page >= $total ) {
				return null;
			}

			if ( $page === $max_pages ) {
				return new \WP_Error(
					'dzkom_import_search_cap',
					sprintf(
						/* translators: 1: DZKOM product ID, 2: number of products searched. */
						__( 'Product %1$d could not be located within the first %2$d products returned by DZKOM. Search for it on the Products tab and add it from the search results.', 'product-and-order-sync-for-dzkom' ),
						(int) $product_id,
						$max_pages * $per_page
					)
				);
			}
		}

		return null;
	}

	/**
	 * Import (or update) one DZKOM product.
	 *
	 * @param array $product Product data from the DZKOM API.
	 * @return array|\WP_Error Array with product_id and updated flag — or WP_Error.
	 */
	public function import( array $product ) {
		$dzkom_id = isset( $product['id'] ) ? (int) $product['id'] : 0;

		if ( 0 === $dzkom_id ) {
			return new \WP_Error(
				'dzkom_import_no_id',
				__( 'The DZKOM product has no ID, so it cannot be imported.', 'product-and-order-sync-for-dzkom' )
			);
		}

		$sku         = isset( $product['sku'] ) ? sanitize_text_field( (string) $product['sku'] ) : '';
		$variants    = isset( $product['variants'] ) && is_array( $product['variants'] ) ? $product['variants'] : array();
		$is_variable = count( $variants ) > 0;
		$slug        = isset( $product['slug'] ) ? sanitize_title( (string) $product['slug'] ) : '';
		$name        = isset( $product['name'] ) ? sanitize_text_field( (string) $product['name'] ) : '';
		$existing_id = $this->find_existing_product_id( $dzkom_id, $sku, $slug, $name );
		$updated     = $existing_id > 0;
		$wc_product  = null;

		if ( $updated ) {
			$wc_product = wc_get_product( $existing_id );

			if ( ! $wc_product ) {
				return new \WP_Error(
					'dzkom_import_not_found',
					__( 'The existing WooCommerce product could not be loaded.', 'product-and-order-sync-for-dzkom' )
				);
			}

			// A simple product cannot become variable (or the reverse)
			// through CRUD alone. Ask the admin to delete it first.
			$existing_is_variable = $wc_product->is_type( 'variable' );
			if ( $existing_is_variable !== $is_variable ) {
				return new \WP_Error(
					'dzkom_import_type_mismatch',
					sprintf(
						/* translators: %s: product name. */
						__( '"%s" already exists in WooCommerce as a different product type. Delete it first, then import again.', 'product-and-order-sync-for-dzkom' ),
						$wc_product->get_name()
					)
				);
			}
		} else {
			$wc_product = $is_variable ? new \WC_Product_Variable() : new \WC_Product_Simple();
		}

		try {
			$this->fill_common_fields( $wc_product, $product, $dzkom_id, $sku );

			if ( $is_variable && $wc_product instanceof \WC_Product_Variable ) {
				$this->fill_variable_attributes( $wc_product, $variants, $product );
			}

			$wc_product->save();
			$product_id = $wc_product->get_id();

			$this->maybe_sideload_images( $wc_product, $product );

			// Persist image IDs before variation sync, so a variation
			// problem can never lose the featured/gallery images.
			$wc_product->save();

			$this->apply_brand_taxonomy( $product_id, $product );

			if ( $is_variable && $wc_product instanceof \WC_Product_Variable ) {
				$parent_current_price = isset( $product['currentPrice'] ) ? (int) $product['currentPrice'] : 0;
				$failed_variations    = $this->sync_variations( $wc_product, $variants, $parent_current_price );

				if ( $failed_variations > 0 ) {
					return new \WP_Error(
						'dzkom_import_variation_failed',
						sprintf(
							/* translators: %d: number of variations that failed. */
							__( '%d variation(s) could not be saved. Check the DZKOM Sync log for details.', 'product-and-order-sync-for-dzkom' ),
							$failed_variations
						)
					);
				}
			}

			// Save again so (for variables) variation data persists.
			$wc_product->save();
		} catch ( \Throwable $e ) {
			// F-08: sanitized summary in the log, generic message out.
			$this->log_error( 'import', 'Import failed: ' . $this->exception_summary( $e ) );
			return new \WP_Error(
				'dzkom_import_failed',
				__( 'The product could not be imported. Check the DZKOM Sync log for details.', 'product-and-order-sync-for-dzkom' )
			);
		}

		return array(
			'product_id' => $product_id,
			'updated'    => $updated,
		);
	}

	/**
	 * Fill the fields shared by simple and variable products.
	 *
	 * @param \WC_Product $wc_product WooCommerce product object.
	 * @param array       $product    DZKOM product data.
	 * @param int         $dzkom_id   DZKOM product ID.
	 * @param string      $sku        Product SKU.
	 */
	private function fill_common_fields( \WC_Product $wc_product, array $product, $dzkom_id, $sku ) {
		$name = isset( $product['name'] ) ? sanitize_text_field( (string) $product['name'] ) : '';

		$wc_product->set_name( $name );

		if ( ! empty( $product['slug'] ) ) {
			$wc_product->set_slug( sanitize_title( (string) $product['slug'] ) );
		}

		$description = '';
		if ( ! empty( $product['description'] ) ) {
			$description = wp_kses_post( (string) $product['description'] );
		}
		$wc_product->set_description( $description );

		// Short description; the snake_case spelling is also
		// accepted as a fallback.
		$short_description = $this->pick_first_string( $product, array( 'shortDescription', 'short_description' ) );
		if ( '' !== $short_description ) {
			$wc_product->set_short_description( wp_kses_post( $short_description ) );
		}

		$wc_product->set_status( 'publish' );
		$wc_product->set_catalog_visibility( 'visible' );

		if ( '' !== $sku ) {
			// WooCommerce throws on a duplicate SKU. If another product
			// already owns this SKU (e.g. an unlinked duplicate left by
			// Reset + re-add), skip the SKU instead of failing the import.
			$sku_owner = function_exists( 'wc_get_product_id_by_sku' ) ? (int) wc_get_product_id_by_sku( $sku ) : 0;
			if ( 0 === $sku_owner || $sku_owner === (int) $wc_product->get_id() ) {
				$wc_product->set_sku( $sku );
			} else {
				$this->log_error( 'import', sprintf( 'SKU %s already belongs to product %d; imported without SKU.', $sku, $sku_owner ) );
			}
		}

		// Prices come from DZKOM only (integer BDT).
		$current = isset( $product['currentPrice'] ) ? (int) $product['currentPrice'] : 0;
		$regular = isset( $product['regularPrice'] ) ? (int) $product['regularPrice'] : 0;

		if ( $regular <= 0 ) {
			$regular = $current;
		}

		if ( ! $wc_product->is_type( 'variable' ) ) {
			$wc_product->set_regular_price( (string) $regular );
			if ( $current > 0 && $current < $regular ) {
				$wc_product->set_sale_price( (string) $current );
			} else {
				$wc_product->set_sale_price( '' );
			}
		}

		// Stock.
		$in_stock = ! empty( $product['inStock'] );
		$quantity = isset( $product['stockQuantity'] ) ? (int) $product['stockQuantity'] : 0;
		$wc_product->set_manage_stock( true );
		$wc_product->set_stock_quantity( $quantity );
		$wc_product->set_stock_status( $in_stock ? 'instock' : 'outofstock' );

		// Categories (created when missing).
		$category_ids = $this->resolve_category_ids( $product );
		if ( ! empty( $category_ids ) ) {
			$wc_product->set_category_ids( $category_ids );
		}

		// Brand as a visible product attribute (WooCommerce has no
		// built-in brand taxonomy).
		$attributes      = array();
		$attribute_names = array();
		if ( ! empty( $product['brandName'] ) ) {
			$brand_attribute = new \WC_Product_Attribute();
			$brand_attribute->set_name( 'Brand' ); /* F-26: fixed untranslated attribute name — stable key across locales. */
			$brand_attribute->set_options( array( sanitize_text_field( (string) $product['brandName'] ) ) );
			$brand_attribute->set_visible( true );
			$brand_attribute->set_variation( false );
			$attributes[]      = $brand_attribute;
			$attribute_names[] = 'brand';
		}

		// Specifications as visible custom attributes. An array of
		// {name|key|label, value} objects and a {"Name": "Value"}
		// map are both accepted.
		// Custom attributes only — no global pa_ taxonomies are created.
		// Missing / wrong-typed data no-ops.
		foreach ( $this->normalize_specifications( $product ) as $spec ) {
			$spec_key = strtolower( $spec['name'] );
			if ( in_array( $spec_key, $attribute_names, true ) ) {
				continue;
			}
			$spec_attribute = new \WC_Product_Attribute();
			$spec_attribute->set_name( sanitize_text_field( $spec['name'] ) );
			$spec_attribute->set_options( array( sanitize_text_field( $spec['value'] ) ) );
			$spec_attribute->set_visible( true );
			$spec_attribute->set_variation( false );
			$attributes[]      = $spec_attribute;
			$attribute_names[] = $spec_key;
		}

		// Usage / how-to-use as a visible "How to Use"
		// attribute. Never appended to the description.
		$how_to_use = $this->pick_first_string( $product, array( 'howToUse', 'how_to_use', 'usage', 'usageInstructions' ) );
		if ( '' !== $how_to_use && ! in_array( 'how to use', $attribute_names, true ) ) {
			$how_attribute = new \WC_Product_Attribute();
			$how_attribute->set_name( 'How to Use' ); /* F-26: fixed untranslated attribute name — stable key across locales. */
			$how_attribute->set_options( array( sanitize_text_field( $how_to_use ) ) );
			$how_attribute->set_visible( true );
			$how_attribute->set_variation( false );
			$attributes[] = $how_attribute;
		}

		// Badge + section (API doc fields, e.g.
		// badge "Best Seller", section "New Arrivals"). Stored as
		// _dzkom_* meta for themes/plugins to use, and shown as
		// visible attributes so they are not lost on import.
		$badge = $this->pick_first_string( $product, array( 'badge' ) );
		if ( '' !== $badge ) {
			$wc_product->update_meta_data( '_dzkom_badge', sanitize_text_field( $badge ) );
			if ( ! in_array( 'badge', $attribute_names, true ) ) {
				$badge_attribute = new \WC_Product_Attribute();
				$badge_attribute->set_name( 'Badge' ); /* F-26: fixed untranslated attribute name — stable key across locales. */
				$badge_attribute->set_options( array( sanitize_text_field( $badge ) ) );
				$badge_attribute->set_visible( true );
				$badge_attribute->set_variation( false );
				$attributes[]      = $badge_attribute;
				$attribute_names[] = 'badge';
			}
		}

		$section = $this->pick_first_string( $product, array( 'section' ) );
		if ( '' !== $section ) {
			$wc_product->update_meta_data( '_dzkom_section', sanitize_text_field( $section ) );
			if ( ! in_array( 'section', $attribute_names, true ) ) {
				$section_attribute = new \WC_Product_Attribute();
				$section_attribute->set_name( 'Section' ); /* F-26: fixed untranslated attribute name — stable key across locales. */
				$section_attribute->set_options( array( sanitize_text_field( $section ) ) );
				$section_attribute->set_visible( true );
				$section_attribute->set_variation( false );
				$attributes[]      = $section_attribute;
				$attribute_names[] = 'section';
			}
		}

		$wc_product->set_attributes( $attributes );

		// Weight (kg) and dimensions (cm, as sent by the API).
		$weight = $this->pick_first_number( $product, array( 'weight', 'weightKg', 'weight_kg' ) );
		if ( null !== $weight ) {
			$wc_product->set_weight( (string) $weight );
		}
		$dimensions = $this->normalize_dimensions( $product );
		if ( '' !== $dimensions['length'] ) {
			$wc_product->set_length( (string) $dimensions['length'] );
		}
		if ( '' !== $dimensions['width'] ) {
			$wc_product->set_width( (string) $dimensions['width'] );
		}
		if ( '' !== $dimensions['height'] ) {
			$wc_product->set_height( (string) $dimensions['height'] );
		}

		// Tags (product_tag terms, created when missing).
		$tag_ids = array();
		foreach ( $this->normalize_tag_names( $product ) as $tag_name ) {
			$tag_id = $this->ensure_tag( $tag_name );
			if ( $tag_id > 0 ) {
				$tag_ids[] = $tag_id;
			}
		}
		if ( ! empty( $tag_ids ) ) {
			$wc_product->set_tag_ids( $tag_ids );
		}

		// Related products become cross-sells, upsells become
		// upsells. DZKOM IDs resolve to WooCommerce IDs through the
		// _dzkom_product_id link; IDs with no linked product are
		// silently skipped (never created, never fatal).
		$cross_sell_ids = $this->resolve_dzkom_product_ids(
			$this->normalize_linked_ids( $product, array( 'relatedProducts', 'related', 'related_products' ) )
		);
		if ( ! empty( $cross_sell_ids ) ) {
			$wc_product->set_cross_sell_ids( $cross_sell_ids );
		}
		$upsell_ids = $this->resolve_dzkom_product_ids(
			$this->normalize_linked_ids( $product, array( 'upsellProducts', 'upsells', 'upsell_products' ) )
		);
		if ( ! empty( $upsell_ids ) ) {
			$wc_product->set_upsell_ids( $upsell_ids );
		}

		// SEO. Raw values are always kept in _dzkom_seo_*
		// meta; Yoast / Rank Math meta is written only when that
		// plugin is active.
		$this->apply_seo_fields( $wc_product, $product );

		// Remaining API-doc fields (featured, menu
		// order, low-stock threshold, free-shipping flag, max order
		// quantity, buying price, timestamps).
		$this->apply_doc_fields( $wc_product, $product );

		// Link back to DZKOM.
		$wc_product->update_meta_data( '_dzkom_product_id', (string) $dzkom_id );
	}

	/**
	 * Set Size / Color variation attributes on a variable product.
	 *
	 * Option values come from the variants themselves, unioned with
	 * the doc's sizeOptions / colorOptions lists so an
	 * option DZKOM lists but no variant uses yet still appears.
	 * Existing Size/Color attributes are replaced, not appended to,
	 * so re-imports never duplicate them.
	 *
	 * @param \WC_Product_Variable $wc_product WooCommerce product object.
	 * @param array                $variants   API variants.
	 * @param array                $product    DZKOM product data.
	 */
	private function fill_variable_attributes( \WC_Product_Variable $wc_product, array $variants, array $product = array() ) {
		$sizes  = array();
		$colors = array();

		foreach ( $variants as $variant ) {
			if ( ! empty( $variant['size'] ) ) {
				$sizes[] = sanitize_text_field( (string) $variant['size'] );
			}
			if ( ! empty( $variant['color'] ) ) {
				$colors[] = sanitize_text_field( (string) $variant['color'] );
			}
		}

		foreach ( $this->pick_first_array( $product, array( 'sizeOptions' ) ) as $size ) {
			if ( is_scalar( $size ) && '' !== trim( (string) $size ) ) {
				$sizes[] = sanitize_text_field( (string) $size );
			}
		}

		foreach ( $this->pick_first_array( $product, array( 'colorOptions' ) ) as $color ) {
			if ( is_scalar( $color ) && '' !== trim( (string) $color ) ) {
				$colors[] = sanitize_text_field( (string) $color );
			}
		}

		$sizes  = array_values( array_unique( $sizes ) );
		$colors = array_values( array_unique( $colors ) );

		$attributes = $wc_product->get_attributes();
		if ( ! is_array( $attributes ) ) {
			$attributes = array();
		}

		// Drop any Size/Color attributes already present (re-import)
		// so fresh ones replace them instead of duplicating.
		$attributes = array_values(
			array_filter(
				$attributes,
				static function ( $attribute ) {
					if ( ! $attribute instanceof \WC_Product_Attribute ) {
						return true;
					}
					return ! in_array(
						strtolower( (string) $attribute->get_name() ),
						array( 'size', 'color' ),
						true
					);
				}
			)
		);

		if ( ! empty( $sizes ) ) {
			$size_attribute = new \WC_Product_Attribute();
			$size_attribute->set_name( 'Size' ); /* F-26: fixed untranslated attribute name — stable key across locales. */
			$size_attribute->set_options( $sizes );
			$size_attribute->set_visible( true );
			$size_attribute->set_variation( true );
			$attributes[] = $size_attribute;
		}

		if ( ! empty( $colors ) ) {
			$color_attribute = new \WC_Product_Attribute();
			$color_attribute->set_name( 'Color' ); /* F-26: fixed untranslated attribute name — stable key across locales. */
			$color_attribute->set_options( $colors );
			$color_attribute->set_visible( true );
			$color_attribute->set_variation( true );
			$attributes[] = $color_attribute;
		}

		$wc_product->set_attributes( $attributes );

		// Default to the first variant.
		$first    = isset( $variants[0] ) ? $variants[0] : array();
		$defaults = array();
		if ( ! empty( $first['size'] ) ) {
			$defaults['size'] = sanitize_text_field( (string) $first['size'] );
		}
		if ( ! empty( $first['color'] ) ) {
			$defaults['color'] = sanitize_text_field( (string) $first['color'] );
		}
		if ( ! empty( $defaults ) ) {
			$wc_product->set_default_attributes( $defaults );
		}
	}

	/**
	 * Create / update / remove variations so they match the API variants.
	 *
	 * Variations are matched by the DZKOM variant ID stored in variation
	 * meta (_dzkom_variant_id), so re-imports update instead of duplicating.
	 *
	 * Variant price rule (official API doc): variants[].price === 0
	 * means "inherit the parent currentPrice"; only a non-zero variant
	 * price is an override.
	 *
	 * @param \WC_Product_Variable $wc_product           WooCommerce product object.
	 * @param array                $variants             API variants.
	 * @param int                  $parent_current_price Parent currentPrice (BDT).
	 * @return int Number of variations that could not be saved.
	 */
	private function sync_variations( \WC_Product_Variable $wc_product, array $variants, $parent_current_price = 0 ) {
		$existing     = array();
		$by_attribute = array();
		foreach ( $wc_product->get_children() as $child_id ) {
			$variant_dzkom_id = (int) get_post_meta( $child_id, '_dzkom_variant_id', true );
			if ( $variant_dzkom_id > 0 ) {
				$existing[ $variant_dzkom_id ] = (int) $child_id;
			}
			$child = wc_get_product( $child_id );
			if ( $child && $child->is_type( 'variation' ) ) {
				$child_attributes = $child->get_attributes();
				$key              = strtolower( (string) ( $child_attributes['size'] ?? '' ) ) . '|' . strtolower( (string) ( $child_attributes['color'] ?? '' ) );
				if ( '|' !== $key ) {
					$by_attribute[ $key ] = (int) $child_id;
				}
			}
		}

		$kept   = array();
		$failed = 0;

		foreach ( $variants as $variant ) {
			$variant_dzkom_id = isset( $variant['id'] ) ? (int) $variant['id'] : 0;
			$variation        = null;

			if ( $variant_dzkom_id > 0 && isset( $existing[ $variant_dzkom_id ] ) ) {
				$variation = wc_get_product( $existing[ $variant_dzkom_id ] );
			}

			// Fallback: match an existing child by size/colour when the
			// variant meta is missing (e.g. variations created before
			// _dzkom_variant_id was stored, or after Reset unlinked the
			// parent but kept the variations).
			if ( ! $variation ) {
				$key = strtolower( sanitize_text_field( (string) ( $variant['size'] ?? '' ) ) ) . '|' . strtolower( sanitize_text_field( (string) ( $variant['color'] ?? '' ) ) );
				if ( '|' !== $key && isset( $by_attribute[ $key ] ) && ! in_array( $by_attribute[ $key ], $kept, true ) ) {
					$variation = wc_get_product( $by_attribute[ $key ] );
				}
			}

			if ( ! $variation || ! $variation->is_type( 'variation' ) ) {
				$variation = new \WC_Product_Variation();
				$variation->set_parent_id( $wc_product->get_id() );
			}

			$attributes = array();
			if ( ! empty( $variant['size'] ) ) {
				$attributes['size'] = sanitize_text_field( (string) $variant['size'] );
			}
			if ( ! empty( $variant['color'] ) ) {
				$attributes['color'] = sanitize_text_field( (string) $variant['color'] );
			}
			$variation->set_attributes( $attributes );

			if ( ! empty( $variant['sku'] ) ) {
				$variant_sku = sanitize_text_field( (string) $variant['sku'] );
				// Duplicate-SKU guard: WooCommerce throws WC_Data_Exception
				// when saving a variation whose SKU belongs to another
				// product/variation (for example after Reset unlinked
				// an older import and re-adding created a new parent
				// whose variations collide with the old SKUs).
				$sku_owner = function_exists( 'wc_get_product_id_by_sku' ) ? (int) wc_get_product_id_by_sku( $variant_sku ) : 0;
				if ( 0 === $sku_owner || $sku_owner === (int) $variation->get_id() ) {
					$variation->set_sku( $variant_sku );
				} else {
					$this->log_error( 'import', sprintf( 'Variation SKU %s already belongs to product %d; variation imported without SKU.', $variant_sku, $sku_owner ) );
				}
			}

			// Doc rule: variant price 0 inherits the parent
			// currentPrice; a non-zero price is an override.
			$price = isset( $variant['price'] ) ? (int) $variant['price'] : 0;
			if ( $price <= 0 ) {
				$price = (int) $parent_current_price;
			}
			$variation->set_regular_price( (string) $price );

			$stock = isset( $variant['stock'] ) ? (int) $variant['stock'] : 0;
			$variation->set_manage_stock( true );
			$variation->set_stock_quantity( $stock );
			$variation->set_stock_status( $stock > 0 ? 'instock' : 'outofstock' );

			if ( $variant_dzkom_id > 0 ) {
				$variation->update_meta_data( '_dzkom_variant_id', (string) $variant_dzkom_id );
			}

			// Variant image as the variation featured image
			// (sideloaded once; left alone on re-import). Variation
			// matching by _dzkom_variant_id is unchanged.
			if ( $variation instanceof \WC_Product_Variation ) {
				$this->maybe_sideload_variant_image( $variation, $variant );
			}

			try {
				$variation->save();
			} catch ( \Throwable $e ) {
				// Last-resort retry without SKU (duplicate SKU is the
				// known WooCommerce data exception here).
				try {
					$variation->set_sku( '' );
					$variation->save();
					$this->log_error( 'import', 'Variation saved without SKU after error: ' . $this->exception_summary( $e ) );
				} catch ( \Throwable $retry_error ) {
					++$failed;
					$this->log_error( 'import', 'Variation could not be saved: ' . $this->exception_summary( $retry_error ) );
					continue;
				}
			}
			$kept[] = $variation->get_id();
		}

		// Remove variations that are no longer in the API list.
		foreach ( $wc_product->get_children() as $child_id ) {
			if ( ! in_array( (int) $child_id, $kept, true ) ) {
				wp_delete_post( (int) $child_id, true );
			}
		}

		return $failed;
	}

	/**
	 * Download API images into the Media Library (first import only).
	 *
	 * The first image becomes the featured image, the rest the gallery.
	 * On re-import, images are left alone so the library is not filled
	 * with duplicates.
	 *
	 * @param \WC_Product $wc_product WooCommerce product object.
	 * @param array       $product    DZKOM product data.
	 */
	private function maybe_sideload_images( \WC_Product $wc_product, array $product ) {
		$images = isset( $product['images'] ) && is_array( $product['images'] ) ? $product['images'] : array();

		if ( empty( $images ) ) {
			return;
		}

		// F-03: at most 10 images per product.
		if ( count( $images ) > 10 ) {
			$this->log_error(
				'import',
				sprintf(
					/* translators: %d: number of images skipped. */
					__( 'Skipped %d product image(s): at most 10 images are imported per product.', 'product-and-order-sync-for-dzkom' ),
					count( $images ) - 10
				)
			);
			$images = array_slice( $images, 0, 10 );
		}

		// Already has images (re-import) — leave them alone.
		if ( $wc_product->get_image_id() ) {
			return;
		}

		if ( ! function_exists( 'media_sideload_image' ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		$attachment_ids = array();
		$name           = $wc_product->get_name();

		foreach ( $images as $index => $path ) {
			// Doc shape is a list of relative path strings; accept
			// {url|src|path} objects defensively too.
			if ( is_array( $path ) ) {
				$path = $path['url'] ?? ( $path['src'] ?? ( $path['path'] ?? '' ) );
			}
			if ( ! is_string( $path ) || '' === trim( $path ) ) {
				continue;
			}
			$url = $this->api()->image_url( $path );

			if ( '' === $url ) {
				// F-03: non-https / invalid absolute image URL.
				$this->log_error( 'import', __( 'Skipped a product image: only https image URLs are imported.', 'product-and-order-sync-for-dzkom' ) );
				continue;
			}

			$attachment_id = $this->sideload_validated_image( $url, $wc_product->get_id(), $name );

			if ( $attachment_id <= 0 ) {
				continue;
			}

			$attachment_ids[] = $attachment_id;
		}

		if ( ! empty( $attachment_ids ) ) {
			$wc_product->set_image_id( array_shift( $attachment_ids ) );
			if ( ! empty( $attachment_ids ) ) {
				$wc_product->set_gallery_image_ids( $attachment_ids );
			}
		}
	}

	/**
	 * Resolve category + subcategory names to WooCommerce term IDs.
	 *
	 * @param array $product DZKOM product data.
	 * @return int[] Term IDs.
	 */
	private function resolve_category_ids( array $product ) {
		$ids = array();

		$category = isset( $product['category'] ) ? sanitize_text_field( (string) $product['category'] ) : '';
		if ( '' === $category ) {
			return $ids;
		}

		$parent_id = $this->ensure_category( $category, 0 );
		if ( $parent_id > 0 ) {
			$ids[] = $parent_id;
		}

		$subcategory = isset( $product['subcategory'] ) ? sanitize_text_field( (string) $product['subcategory'] ) : '';
		if ( '' !== $subcategory && $parent_id > 0 ) {
			$child_id = $this->ensure_category( $subcategory, $parent_id );
			if ( $child_id > 0 ) {
				$ids[] = $child_id;
			}
		}

		return $ids;
	}

	/**
	 * Find a product category term, creating it when missing.
	 *
	 * @param string $name      Category name.
	 * @param int    $parent_id Parent term ID (0 for top level).
	 * @return int Term ID, or 0 on failure.
	 */
	private function ensure_category( $name, $parent_id ) {
		$existing = term_exists( $name, 'product_cat', $parent_id );

		if ( $existing ) {
			return (int) $existing['term_id'];
		}

		$created = wp_insert_term(
			$name,
			'product_cat',
			array( 'parent' => $parent_id )
		);

		if ( is_wp_error( $created ) ) {
			$this->log_error( 'import', $created->get_error_message() );
			return 0;
		}

		return (int) $created['term_id'];
	}

	/**
	 * First non-empty string among several possible API keys.
	 *
	 * Some DZKOM fields have alternate spellings, so mappings accept
	 * the camelCase name and the common snake_case / alternate names.
	 * Only plain strings count — numbers, booleans and arrays are
	 * treated as the wrong type and skipped, so a malformed field
	 * never lands as a stray "12345" or "Array" value.
	 *
	 * @param array $data API data.
	 * @param array $keys Keys to try, in order.
	 * @return string First non-empty value, or ''.
	 */
	private function pick_first_string( array $data, array $keys ) {
		foreach ( $keys as $key ) {
			if ( ! isset( $data[ $key ] ) ) {
				continue;
			}
			$value = $data[ $key ];
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				return trim( $value );
			}
		}
		return '';
	}

	/**
	 * First non-empty array among several possible API keys.
	 *
	 * @param array $data API data.
	 * @param array $keys Keys to try, in order.
	 * @return array First non-empty array, or an empty array.
	 */
	private function pick_first_array( array $data, array $keys ) {
		foreach ( $keys as $key ) {
			if ( isset( $data[ $key ] ) && is_array( $data[ $key ] ) && ! empty( $data[ $key ] ) ) {
				return $data[ $key ];
			}
		}
		return array();
	}

	/**
	 * First numeric value among several possible API keys.
	 *
	 * @param array $data API data.
	 * @param array $keys Keys to try, in order.
	 * @return int|float|null First numeric value, or null.
	 */
	private function pick_first_number( array $data, array $keys ) {
		foreach ( $keys as $key ) {
			if ( isset( $data[ $key ] ) && is_numeric( $data[ $key ] ) ) {
				return $data[ $key ] + 0;
			}
		}
		return null;
	}

	/**
	 * Normalise the specifications field to name/value pairs.
	 *
	 * Accepts an array of {name|key|label, value} objects, or an object
	 * map {"Material": "Cotton"}. Anything else (string, number, an
	 * entry with no name or no value) is skipped.
	 *
	 * @param array $product DZKOM product data.
	 * @return array[] List of array{name: string, value: string}.
	 */
	private function normalize_specifications( array $product ) {
		$raw = $this->pick_first_array( $product, array( 'specifications', 'specs' ) );

		if ( empty( $raw ) ) {
			return array();
		}

		$specs = array();

		foreach ( $raw as $key => $item ) {
			if ( is_array( $item ) ) {
				$name  = '';
				$value = null;

				foreach ( array( 'name', 'key', 'label', 'title' ) as $name_key ) {
					if ( ! empty( $item[ $name_key ] ) && is_scalar( $item[ $name_key ] ) ) {
						$name = trim( (string) $item[ $name_key ] );
						break;
					}
				}

				foreach ( array( 'value', 'val' ) as $value_key ) {
					if ( isset( $item[ $value_key ] ) ) {
						$value = $item[ $value_key ];
						break;
					}
				}

				if ( '' === $name || null === $value ) {
					continue;
				}

				$specs[] = array(
					'name'  => $name,
					'value' => $this->spec_value_to_string( $value ),
				);
			} elseif ( is_scalar( $item ) && is_string( $key ) && '' !== trim( $key ) ) {
				// Object-map form: { "Material": "Cotton" }.
				$specs[] = array(
					'name'  => trim( $key ),
					'value' => $this->spec_value_to_string( $item ),
				);
			}
		}

		return $specs;
	}

	/**
	 * Turn one specification value into a plain string.
	 *
	 * @param mixed $value API value.
	 * @return string
	 */
	private function spec_value_to_string( $value ) {
		if ( is_bool( $value ) ) {
			return $value ? 'Yes' : 'No';
		}

		if ( is_array( $value ) ) {
			$parts = array();
			foreach ( $value as $part ) {
				if ( is_scalar( $part ) && '' !== trim( (string) $part ) ) {
					$parts[] = trim( (string) $part );
				}
			}
			return implode( ', ', $parts );
		}

		if ( is_scalar( $value ) ) {
			return trim( (string) $value );
		}

		return '';
	}

	/**
	 * Normalise the tags field to a deduped list of tag names.
	 *
	 * Accepts an array of strings, an array of {name|title|label}
	 * objects, a mix of both, or one comma-separated string.
	 *
	 * @param array $product DZKOM product data.
	 * @return string[] Tag names.
	 */
	private function normalize_tag_names( array $product ) {
		if ( isset( $product['tags'] ) && is_string( $product['tags'] ) ) {
			$raw = explode( ',', $product['tags'] );
		} else {
			$raw = $this->pick_first_array( $product, array( 'tags' ) );
		}

		$names = array();

		foreach ( $raw as $tag ) {
			if ( is_string( $tag ) || is_numeric( $tag ) ) {
				$name = trim( (string) $tag );
			} elseif ( is_array( $tag ) ) {
				$name = $this->pick_first_string( $tag, array( 'name', 'title', 'label' ) );
			} else {
				continue;
			}

			if ( '' !== $name ) {
				$names[] = $name;
			}
		}

		// Dedupe case-insensitively, keeping the first spelling.
		$seen = array();
		$out  = array();
		foreach ( $names as $name ) {
			$lower = strtolower( $name );
			if ( ! isset( $seen[ $lower ] ) ) {
				$seen[ $lower ] = true;
				$out[]          = $name;
			}
		}

		return $out;
	}

	/**
	 * Normalise dimensions to length/width/height strings.
	 *
	 * Accepts a {length, width, height} object under `dimensions`, or
	 * flat length/width/height keys on the product. Values are used
	 * as-is (cm). Non-numeric values are dropped.
	 *
	 * @param array $product DZKOM product data.
	 * @return array{length: string, width: string, height: string}
	 */
	private function normalize_dimensions( array $product ) {
		$dimensions = array(
			'length' => '',
			'width'  => '',
			'height' => '',
		);

		$source = $this->pick_first_array( $product, array( 'dimensions' ) );

		if ( empty( $source ) ) {
			$source = $product;
		}

		foreach ( array( 'length', 'width', 'height' ) as $axis ) {
			if ( isset( $source[ $axis ] ) && is_numeric( $source[ $axis ] ) ) {
				$dimensions[ $axis ] = (string) $source[ $axis ];
			}
		}

		return $dimensions;
	}

	/**
	 * Normalise a related/upsell field to a deduped list of DZKOM IDs.
	 *
	 * Accepts an array of numbers, numeric strings, or objects with
	 * an id / productId / product_id key.
	 *
	 * @param array $product DZKOM product data.
	 * @param array $keys    Keys to try, in order.
	 * @return int[] DZKOM product IDs.
	 */
	private function normalize_linked_ids( array $product, array $keys ) {
		$raw = $this->pick_first_array( $product, $keys );

		// A single object ({"id": 301}) is the wrong type — this field
		// must be a list. Without this check the object's values would
		// be read as IDs by accident.
		if ( ! $this->is_list_array( $raw ) ) {
			return array();
		}

		$ids = array();

		foreach ( $raw as $item ) {
			if ( is_numeric( $item ) ) {
				$id = (int) $item;
			} elseif ( is_array( $item ) ) {
				$id = 0;
				foreach ( array( 'id', 'productId', 'product_id' ) as $id_key ) {
					if ( isset( $item[ $id_key ] ) && is_numeric( $item[ $id_key ] ) ) {
						$id = (int) $item[ $id_key ];
						break;
					}
				}
			} else {
				continue;
			}

			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Is this array a plain 0-based list (not an object map)?
	 *
	 * PHP 7.4-compatible (array_is_list() needs PHP 8.1).
	 *
	 * @param array $value Value to check.
	 * @return bool
	 */
	private function is_list_array( array $value ) {
		if ( empty( $value ) ) {
			return true;
		}

		return array_keys( $value ) === range( 0, count( $value ) - 1 );
	}

	/**
	 * Resolve DZKOM product IDs to WooCommerce product IDs.
	 *
	 * Uses the same _dzkom_product_id link the importer itself writes.
	 * IDs with no linked WooCommerce product are silently skipped.
	 *
	 * @param int[] $dzkom_ids DZKOM product IDs.
	 * @return int[] WooCommerce product IDs.
	 */
	private function resolve_dzkom_product_ids( array $dzkom_ids ) {
		$wc_ids = array();

		foreach ( $dzkom_ids as $dzkom_id ) {
			$wc_id = $this->find_existing_product_id( (int) $dzkom_id, '' );
			if ( $wc_id > 0 ) {
				$wc_ids[] = $wc_id;
			}
		}

		return array_values( array_unique( $wc_ids ) );
	}

	/**
	 * Find a product tag term, creating it when missing.
	 *
	 * @param string $name Tag name.
	 * @return int Term ID, or 0 on failure.
	 */
	private function ensure_tag( $name ) {
		$existing = term_exists( $name, 'product_tag' );

		if ( $existing ) {
			return (int) $existing['term_id'];
		}

		$created = wp_insert_term( $name, 'product_tag' );

		if ( is_wp_error( $created ) ) {
			$this->log_error( 'import', $created->get_error_message() );
			return 0;
		}

		return (int) $created['term_id'];
	}

	/**
	 * Write SEO fields to product meta.
	 *
	 * Documented shape: seo { metaTitle, metaDescription,
	 * keywords } — seo may be null. Alternate spellings
	 * (seoTitle/seo_title/metaTitle, nested seo.title/description)
	 * are still accepted as fallbacks.
	 *
	 * Raw values are always stored in _dzkom_seo_title /
	 * _dzkom_seo_description / _dzkom_seo_keywords. Yoast meta
	 * (_yoast_wpseo_title / _yoast_wpseo_metadesc /
	 * _yoast_wpseo_focuskw) is written only when Yoast is active, and
	 * Rank Math meta (rank_math_title / rank_math_description /
	 * rank_math_focus_keyword) only when Rank Math is active.
	 *
	 * @param \WC_Product $wc_product WooCommerce product object.
	 * @param array       $product    DZKOM product data.
	 */
	private function apply_seo_fields( \WC_Product $wc_product, array $product ) {
		$title       = $this->pick_first_string( $product, array( 'seoTitle', 'seo_title', 'metaTitle' ) );
		$description = $this->pick_first_string( $product, array( 'seoDescription', 'seo_description', 'metaDescription' ) );
		$keywords    = $this->pick_first_string( $product, array( 'seoKeywords', 'seo_keywords' ) );

		if ( isset( $product['seo'] ) && is_array( $product['seo'] ) ) {
			if ( '' === $title ) {
				$title = $this->pick_first_string( $product['seo'], array( 'metaTitle', 'title', 'seoTitle' ) );
			}
			if ( '' === $description ) {
				$description = $this->pick_first_string( $product['seo'], array( 'metaDescription', 'description', 'seoDescription' ) );
			}
			if ( '' === $keywords ) {
				$keywords = $this->pick_first_string( $product['seo'], array( 'keywords' ) );
			}
		}

		if ( '' !== $title ) {
			$title = sanitize_text_field( $title );
			$wc_product->update_meta_data( '_dzkom_seo_title', $title );
			if ( defined( 'WPSEO_VERSION' ) ) {
				$wc_product->update_meta_data( '_yoast_wpseo_title', $title );
			}
			if ( defined( 'RANK_MATH_VERSION' ) ) {
				$wc_product->update_meta_data( 'rank_math_title', $title );
			}
		}

		if ( '' !== $description ) {
			$description = sanitize_text_field( $description );
			$wc_product->update_meta_data( '_dzkom_seo_description', $description );
			if ( defined( 'WPSEO_VERSION' ) ) {
				$wc_product->update_meta_data( '_yoast_wpseo_metadesc', $description );
			}
			if ( defined( 'RANK_MATH_VERSION' ) ) {
				$wc_product->update_meta_data( 'rank_math_description', $description );
			}
		}

		if ( '' !== $keywords ) {
			$keywords = sanitize_text_field( $keywords );
			$wc_product->update_meta_data( '_dzkom_seo_keywords', $keywords );
			if ( defined( 'WPSEO_VERSION' ) ) {
				$wc_product->update_meta_data( '_yoast_wpseo_focuskw', $keywords );
			}
			if ( defined( 'RANK_MATH_VERSION' ) ) {
				$wc_product->update_meta_data( 'rank_math_focus_keyword', $keywords );
			}
		}
	}

	/**
	 * Map the remaining documented product fields.
	 *
	 * Field names are exactly as in the DZKOM API documentation.
	 * Every field no-ops when absent
	 * or wrongly typed, so older API responses import unchanged.
	 *
	 * - isFeatured        → WooCommerce featured flag.
	 * - rank              → menu order (catalogue sorting).
	 * - enableStockAlert + stockAlertQty → low-stock threshold
	 *   (only when the alert is enabled; otherwise left to the
	 *   store-wide WooCommerce setting).
	 * - isFreeShipping    → _dzkom_free_shipping meta ('yes'/'no').
	 *   WooCommerce has no per-product free-shipping flag, so the
	 *   value is stored for the store/theme to act on.
	 * - maxOrderQty       → _dzkom_max_order_qty meta (stored;
	 *   cart enforcement is out of scope for the sync plugin).
	 * - buyingPrice       → _dzkom_buying_price PRIVATE meta only.
	 *   The doc is explicit: buyingPrice is server-side only and
	 *   must never reach public frontend HTML. The underscore meta
	 *   key keeps it out of the Custom Fields UI and unregistered
	 *   REST responses; nothing in this plugin ever prints it.
	 * - createdAt/updatedAt → _dzkom_created_at / _dzkom_updated_at
	 *   meta (sync bookkeeping).
	 *
	 * @param \WC_Product $wc_product WooCommerce product object.
	 * @param array       $product    DZKOM product data.
	 */
	private function apply_doc_fields( \WC_Product $wc_product, array $product ) {
		if ( array_key_exists( 'isFeatured', $product ) ) {
			$wc_product->set_featured( ! empty( $product['isFeatured'] ) );
		}

		if ( isset( $product['rank'] ) && is_numeric( $product['rank'] ) ) {
			$wc_product->set_menu_order( (int) $product['rank'] );
		}

		if ( ! empty( $product['enableStockAlert'] )
			&& isset( $product['stockAlertQty'] )
			&& is_numeric( $product['stockAlertQty'] )
		) {
			$wc_product->set_low_stock_amount( (int) $product['stockAlertQty'] );
		}

		if ( array_key_exists( 'isFreeShipping', $product ) ) {
			$wc_product->update_meta_data(
				'_dzkom_free_shipping',
				! empty( $product['isFreeShipping'] ) ? 'yes' : 'no'
			);
		}

		if ( isset( $product['maxOrderQty'] ) && is_numeric( $product['maxOrderQty'] ) ) {
			$wc_product->update_meta_data( '_dzkom_max_order_qty', (string) (int) $product['maxOrderQty'] );
		}

		if ( isset( $product['buyingPrice'] ) && is_numeric( $product['buyingPrice'] ) ) {
			$wc_product->update_meta_data( '_dzkom_buying_price', (string) (int) $product['buyingPrice'] );
		}

		foreach ( array(
			'createdAt' => '_dzkom_created_at',
			'updatedAt' => '_dzkom_updated_at',
		) as $api_key => $meta_key ) {
			if ( ! empty( $product[ $api_key ] ) && is_string( $product[ $api_key ] ) ) {
				$wc_product->update_meta_data( $meta_key, sanitize_text_field( $product[ $api_key ] ) );
			}
		}
	}

	/**
	 * Sideload one image after validating its file type (F-03).
	 *
	 * The URL must already be https (see ApiClient::image_url()).
	 * wp_check_filetype() must recognise it as an image before
	 * media_sideload_image() is called; anything else is skipped
	 * with a log entry instead of being fetched.
	 *
	 * @param string $url     Absolute https image URL.
	 * @param int    $post_id Product the attachment belongs to.
	 * @param string $desc    Attachment description.
	 * @return int Attachment ID, or 0 when skipped/failed.
	 */
	private function sideload_validated_image( $url, $post_id, $desc ) {
		$path      = wp_parse_url( $url, PHP_URL_PATH );
		$file_name = is_string( $path ) ? basename( $path ) : '';
		$check     = function_exists( 'wp_check_filetype' ) ? wp_check_filetype( $file_name ) : array();

		if ( empty( $check['ext'] ) || empty( $check['type'] ) || 0 !== strpos( (string) $check['type'], 'image/' ) ) {
			$this->log_error(
				'import',
				sprintf(
					/* translators: %s: image file name. */
					__( 'Skipped an image with an unsupported file type: %s', 'product-and-order-sync-for-dzkom' ),
					sanitize_file_name( $file_name )
				)
			);
			return 0;
		}

		if ( ! function_exists( 'media_sideload_image' ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		$attachment_id = media_sideload_image( $url, (int) $post_id, $desc, 'id' );

		if ( is_wp_error( $attachment_id ) ) {
			$this->log_error( 'import', $attachment_id->get_error_message() );
			return 0;
		}

		return (int) $attachment_id;
	}

	/**
	 * Sideload one variant image as the variation featured image.
	 *
	 * Accepts variant.image, variant.imageUrl, variant.thumbnail, or
	 * the first entry of variant.images[]. Relative paths go through
	 * the API client's image_url(), exactly like main product images.
	 * On re-import a variation that already has an image is left
	 * alone, so the Media Library is not filled with duplicates.
	 *
	 * @param \WC_Product_Variation $variation WooCommerce variation.
	 * @param array                 $variant   API variant data.
	 */
	private function maybe_sideload_variant_image( \WC_Product_Variation $variation, array $variant ) {
		// Already has an image (re-import) — leave it alone.
		if ( $variation->get_image_id() ) {
			return;
		}

		$url = '';
		foreach ( array( 'image', 'imageUrl', 'thumbnail' ) as $key ) {
			if ( ! empty( $variant[ $key ] ) && is_string( $variant[ $key ] ) ) {
				$url = trim( $variant[ $key ] );
				break;
			}
		}

		if ( '' === $url && isset( $variant['images'] ) && is_array( $variant['images'] ) ) {
			$first = reset( $variant['images'] );
			if ( is_string( $first ) && '' !== trim( $first ) ) {
				$url = trim( $first );
			} elseif ( is_array( $first ) && ! empty( $first['url'] ) && is_string( $first['url'] ) ) {
				$url = trim( $first['url'] );
			}
		}

		if ( '' === $url ) {
			return;
		}

		$url = $this->api()->image_url( $url );

		if ( '' === $url ) {
			// F-03: non-https / invalid absolute image URL.
			$this->log_error( 'import', __( 'Skipped a variation image: only https image URLs are imported.', 'product-and-order-sync-for-dzkom' ) );
			return;
		}

		$attachment_id = $this->sideload_validated_image( $url, $variation->get_parent_id(), $variation->get_name() );

		if ( $attachment_id > 0 ) {
			$variation->set_image_id( $attachment_id );
		}
	}

	/**
	 * Set the WooCommerce brand taxonomy term when it exists.
	 *
	 * WooCommerce 11 ships a product_brand taxonomy; older versions do
	 * not. The visible "Brand" attribute is always set in
	 * fill_common_fields(); this additionally files the product under
	 * Brands so the admin Brands column / filters work.
	 *
	 * @param int   $product_id WooCommerce product ID.
	 * @param array $product    DZKOM product data.
	 */
	private function apply_brand_taxonomy( $product_id, array $product ) {
		if ( empty( $product['brandName'] ) || ! function_exists( 'taxonomy_exists' ) || ! taxonomy_exists( 'product_brand' ) ) {
			return;
		}
		if ( function_exists( 'wp_set_object_terms' ) ) {
			wp_set_object_terms( (int) $product_id, array( sanitize_text_field( (string) $product['brandName'] ) ), 'product_brand', false );
		}
	}

	/**
	 * Find an existing WooCommerce product by DZKOM ID, then by SKU.
	 *
	 * @param int    $dzkom_id DZKOM product ID.
	 * @param string $sku      Product SKU.
	 * @param string $slug     Product slug (fallback match).
	 * @param string $name     Product name (must match for slug match).
	 * @return int WooCommerce product ID, or 0.
	 */
	private function find_existing_product_id( $dzkom_id, $sku, $slug = '', $name = '' ) {
		$query = new \WP_Query(
			array(
				'post_type'      => 'product',
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Single lookup by the plugin's own meta key.
					array(
						'key'     => '_dzkom_product_id',
						'value'   => $dzkom_id,
						'compare' => '=',
						'type'    => 'NUMERIC',
					),
				),
			)
		);

		if ( ! empty( $query->posts ) ) {
			return (int) $query->posts[0];
		}

		if ( '' !== $sku && function_exists( 'wc_get_product_id_by_sku' ) ) {
			$by_sku = (int) wc_get_product_id_by_sku( $sku );
			if ( $by_sku > 0 ) {
				// Adopt by SKU only when it is plausibly the same
				// product (same name or slug). A SKU owned by a
				// different product is a collision: create the new
				// product without that SKU instead of hijacking /
				// type-mismatching the owner.
				$owner = wc_get_product( $by_sku );
				if ( $owner && ( '' === $name
					|| 0 === strcasecmp( trim( $owner->get_name() ), trim( $name ) )
					|| ( '' !== $slug && $owner->get_slug() === $slug ) ) ) {
					return $by_sku;
				}
			}
		}

		// Slug fallback: after Reset unlinks a product, re-adding it
		// must update/re-link the SAME WooCommerce product (so existing
		// orders keep a valid DZKOM link), not create a duplicate.
		// Parent SKUs are often empty in DZKOM, so slug + exact name
		// is the identity check. Trashed products are never adopted.
		if ( '' !== $slug && function_exists( 'get_page_by_path' ) ) {
			$post = get_page_by_path( $slug, OBJECT, 'product' );
			if ( $post && 'trash' !== $post->post_status ) {
				if ( '' === $name || 0 === strcasecmp( trim( (string) $post->post_title ), trim( $name ) ) ) {
					return (int) $post->ID;
				}
			}
		}

		return 0;
	}
}
