<?php
/**
 * Sends new WooCommerce orders to DZKOM.
 *
 * Hook choice — verified against the official WooCommerce Code
 * Reference (woocommerce.github.io, the code reference D4 names as a
 * developer resource):
 *
 * - Classic (shortcode) checkout runs WC_Checkout::create_order(),
 *   which fires `woocommerce_checkout_order_created` after the order
 *   is saved with its line items. The Store API Checkout route itself
 *   confirms this in a code comment: "In the shortcode based checkout,
 *   when POSTing the checkout form the order would be created and fire
 *   the woocommerce_checkout_order_created action."
 * - The Checkout block never runs that code path. Its Store API
 *   checkout route fires `woocommerce_store_api_checkout_order_processed`
 *   after the order is populated, validated and set to pending, just
 *   before payment is processed. Its docblock: "Fires after the
 *   Checkout Block/Store API request has populated and validated the
 *   order... This is similar to existing core hook
 *   woocommerce_checkout_order_processed." (@since 7.2.0)
 *
 * `woocommerce_store_api_checkout_order_created` was NOT used: its own
 * docblock says it fires when the draft order is first materialised
 * and is "for first-touch logic... (e.g. analytics, abandoned-cart
 * trackers)" — on WooCommerce < 10.8 it fires on the first PATCH,
 * before the shopper places the order, which would sync draft orders
 * that were never placed.
 *
 * `woocommerce_new_order` was NOT used either: it fires in the order
 * data store while the order row is created, before the classic
 * checkout has added the line items, so the items would be missing.
 *
 * Both hooks used here pass a saved WC_Order with line items, and
 * both fire before payment processing — so behaviour is the same on
 * both checkouts: the order is sent once, at creation. A per-order
 * meta flag plus an in-request guard stop any double send.
 *
 * @package Product_And_Order_Sync_For_DZKOM
 */

namespace DZKOM_WooCommerce_Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class OrderSync.
 */
class OrderSync {

	use HasApiClient;
	use LogsErrors;

	/**
	 * Order IDs already synced during this request (double-send guard).
	 *
	 * @var array<int, bool>
	 */
	private static $synced_in_request = array();

	/**
	 * Lines skipped by the last build_payload() call because they look
	 * like DZKOM products but have no _dzkom_product_id link.
	 *
	 * @var string[]
	 */
	private $skipped_dzkom_lines = array();

	/**
	 * Lines skipped by the last build_payload() call because they are
	 * not DZKOM products at all.
	 *
	 * @var string[]
	 */
	private $skipped_other_lines = array();

	/**
	 * Lines skipped by the last build_payload() call because their
	 * WooCommerce product no longer exists (F-19).
	 *
	 * @var string[]
	 */
	private $deleted_product_lines = array();

	/**
	 * Variation lines whose DZKOM variant ID is not stored, so the
	 * required variantId cannot be sent (API doc: variantId is
	 * REQUIRED for variant products, missing/wrong -> 422).
	 *
	 * @var string[]
	 */
	private $missing_variant_lines = array();

	/**
	 * Per-request cache of fallback lookups (F-21), keyed by product
	 * identity fingerprint so the orders list does not repeat the
	 * same queries for every row.
	 *
	 * @var array<string, int>
	 */
	private static $fallback_cache = array();

	/**
	 * Ambiguous exact-name matches waiting to be logged (F-20).
	 *
	 * @var string[]
	 */
	private static $ambiguous_name_logs = array();

	/**
	 * Register WordPress hooks.
	 */
	public function register_hooks() {
		// Classic shortcode checkout.
		add_action( 'woocommerce_checkout_order_created', array( $this, 'sync_order' ) );
		// Checkout block (Store API).
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'sync_order' ) );
	}

	/**
	 * Send one order to DZKOM.
	 *
	 * Never throws and never blocks checkout: every failure is caught,
	 * written as an order note and logged.
	 *
	 * @param int|\WC_Order $order Order ID or order object.
	 */
	public function sync_order( $order ) {
		try {
			$this->do_sync_order( $order );
		} catch ( \Throwable $e ) {
			// Checkout must never break because of the sync.
			// F-08: sanitized summary only, never the raw body.
			$this->log_error( 'order', 'Order sync failed: ' . $this->exception_summary( $e ) );
		}
	}

	/**
	 * Re-send one order to DZKOM (the Retry button in the orders list).
	 *
	 * Runs the same sync as a new order, then reports what happened:
	 * success only when the DZKOM order meta is now stored — the
	 * caller shows the Delivered badge only on success. An order that
	 * is already sent is reported as success without sending again.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return array{success: bool, message: string, dzkom_order_number: string, dzkom_order_id: int}
	 */
	public function retry_order( $order_id ) {
		$order_id = (int) $order_id;

		$failed = static function ( $message ) {
			return array(
				'success'            => false,
				'message'            => $message,
				'dzkom_order_number' => '',
				'dzkom_order_id'     => 0,
			);
		};

		if ( ! $this->api()->is_configured() ) {
			return $failed( __( 'DZKOM is not configured. Save the API Base URL and API Key first.', 'product-and-order-sync-for-dzkom' ) );
		}

		$wc_order = wc_get_order( $order_id );

		if ( ! $wc_order instanceof \WC_Order ) {
			return $failed( __( 'Order not found.', 'product-and-order-sync-for-dzkom' ) );
		}

		// Already sent — report success without sending again.
		if ( 'yes' === $wc_order->get_meta( '_dzkom_order_synced' ) ) {
			return array(
				'success'            => true,
				'message'            => '',
				'dzkom_order_number' => (string) $wc_order->get_meta( '_dzkom_order_number' ),
				'dzkom_order_id'     => (int) $wc_order->get_meta( '_dzkom_order_id' ),
			);
		}

		if ( ! self::order_has_dzkom_products( $wc_order ) ) {
			return $failed( __( 'This order has no DZKOM products, so there is nothing to send.', 'product-and-order-sync-for-dzkom' ) );
		}

		try {
			$status = $this->do_sync_order( $wc_order );
		} catch ( \Throwable $e ) {
			// F-08: generic message to the user, summary in the log.
			$this->log_error( 'order', 'Order retry failed: ' . $this->exception_summary( $e ) );
			return $failed( __( 'DZKOM sync failed. Check the DZKOM Sync log for details.', 'product-and-order-sync-for-dzkom' ) );
		}

		// F-18: another request is already sending this order.
		if ( 'locked' === $status ) {
			return $failed( __( 'This order is already being sent to DZKOM. Wait a few seconds, refresh the orders list, and retry only if it is still not delivered.', 'product-and-order-sync-for-dzkom' ) );
		}

		// Re-read: do_sync_order() stores the meta only on success.
		$wc_order = wc_get_order( $order_id );

		if ( $wc_order instanceof \WC_Order && 'yes' === $wc_order->get_meta( '_dzkom_order_synced' ) ) {
			return array(
				'success'            => true,
				'message'            => '',
				'dzkom_order_number' => (string) $wc_order->get_meta( '_dzkom_order_number' ),
				'dzkom_order_id'     => (int) $wc_order->get_meta( '_dzkom_order_id' ),
			);
		}

		$error = $wc_order instanceof \WC_Order ? $this->api()->error_message( new \WP_Error( 'dzkom_stored_error', (string) $wc_order->get_meta( '_dzkom_sync_error' ) ) ) : '';

		if ( '' === $error ) {
			$error = __( 'DZKOM sync failed.', 'product-and-order-sync-for-dzkom' );
		}

		return $failed( $error );
	}

	/**
	 * Does this order contain at least one DZKOM-imported product?
	 *
	 * Used by the orders-list column: only such orders can be sent,
	 * so only they get a Retry button.
	 *
	 * @param \WC_Order $wc_order WooCommerce order.
	 * @return bool
	 */
	public static function order_has_dzkom_products( \WC_Order $wc_order ) {
		foreach ( $wc_order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}

			$product = $item->get_product();

			if ( ! $product ) {
				// F-19: a deleted-product line blocks the send, so
				// Retry must stay available to surface that block
				// (and to succeed once the product is restored).
				return true;
			}

			if ( self::resolve_dzkom_id( $product ) > 0 || self::is_dzkom_origin( $product ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Resolve the DZKOM product ID for one line-item product.
	 *
	 * Order items carry {productId, quantity, variantId?}: productId
	 * is always the PARENT DZKOM product ID, and variantId (the
	 * stored _dzkom_variant_id) is added for variation lines only —
	 * required for variant products, forbidden for single (422).
	 * Sending the variant ID as productId is rejected with 422.
	 *
	 * @param \WC_Product $product Line-item product.
	 * @return int DZKOM product ID, or 0 when the product is not from DZKOM.
	 */
	private static function resolve_dzkom_id( \WC_Product $product ) {
		if ( $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );

			if ( $parent ) {
				$dzkom_id = (int) $parent->get_meta( '_dzkom_product_id' );

				if ( $dzkom_id > 0 ) {
					return $dzkom_id;
				}
			}
		}

		$dzkom_id = (int) $product->get_meta( '_dzkom_product_id' );

		if ( $dzkom_id > 0 ) {
			return $dzkom_id;
		}

		return self::fallback_linked_id( $product );
	}

	/**
	 * Resolve a DZKOM ID for a line whose own product is unlinked but
	 * which is the same DZKOM product as a currently linked one.
	 *
	 * Old orders can point at variations from a previous import
	 * generation while the current linked product is a newer
	 * import. The partial-send guard
	 * correctly blocked the retry, but the order should still be
	 * sendable: the same variant exists on the linked product.
	 * Matching, in order: same _dzkom_variant_id on another
	 * variation, same SKU, same exact name, same slug (ignoring a
	 * trailing -2/-3 duplicate suffix). Only a match whose product is actually
	 * linked counts; otherwise 0 and the guard blocks as before.
	 *
	 * @param \WC_Product $product Line-item product.
	 * @return int DZKOM product ID, or 0.
	 */
	private static function fallback_linked_id( \WC_Product $product ) {
		// F-21: per-request static cache. The fingerprint covers the
		// identity inputs, so a product changed mid-request is not
		// served a stale result for its own identity.
		$parent_id = $product->is_type( 'variation' ) ? (int) $product->get_parent_id() : 0;
		$cache_key = implode(
			'|',
			array(
				(int) $product->get_id(),
				$parent_id,
				(string) $product->get_name(),
				(string) $product->get_sku(),
				(string) $product->get_slug(),
				(int) $product->get_meta( '_dzkom_variant_id' ),
			)
		);

		if ( isset( self::$fallback_cache[ $cache_key ] ) ) {
			return self::$fallback_cache[ $cache_key ];
		}

		$result                             = self::fallback_linked_id_uncached( $product );
		self::$fallback_cache[ $cache_key ] = $result;
		return $result;
	}

	/**
	 * Uncached fallback lookup; see fallback_linked_id().
	 *
	 * @param \WC_Product $product Line-item product.
	 * @return int DZKOM product ID, or 0.
	 */
	private static function fallback_linked_id_uncached( \WC_Product $product ) {
		// 1. Same DZKOM variant ID on another variation.
		if ( $product->is_type( 'variation' ) ) {
			$variant_id = (int) $product->get_meta( '_dzkom_variant_id' );
			if ( $variant_id > 0 && class_exists( 'WP_Query' ) ) {
				$query = new \WP_Query(
					array(
						'post_type'      => 'product_variation',
						'post_status'    => 'any',
						'posts_per_page' => 5,
						'fields'         => 'ids',
						'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Single lookup by the plugin's own meta key.
							array(
								'key'     => '_dzkom_variant_id',
								'value'   => $variant_id,
								'compare' => '=',
								'type'    => 'NUMERIC',
							),
						),
					)
				);
				foreach ( (array) $query->posts as $other_id ) {
					if ( (int) $other_id === (int) $product->get_id() ) {
						continue;
					}
					$other = wc_get_product( $other_id );
					if ( $other && $other->is_type( 'variation' ) ) {
						$parent = wc_get_product( $other->get_parent_id() );
						if ( $parent && (int) $parent->get_meta( '_dzkom_product_id' ) > 0 ) {
							return (int) $parent->get_meta( '_dzkom_product_id' );
						}
					}
				}
			}
		}

		// 2. Same SKU on a linked product/variation.
		$sku = (string) $product->get_sku();
		if ( '' !== $sku && function_exists( 'wc_get_product_id_by_sku' ) ) {
			$owner_id = (int) wc_get_product_id_by_sku( $sku );
			if ( $owner_id > 0 && $owner_id !== (int) $product->get_id() ) {
				$owner = wc_get_product( $owner_id );
				if ( $owner ) {
					if ( $owner->is_type( 'variation' ) ) {
						$parent = wc_get_product( $owner->get_parent_id() );
						if ( $parent && (int) $parent->get_meta( '_dzkom_product_id' ) > 0 ) {
							return (int) $parent->get_meta( '_dzkom_product_id' );
						}
					} elseif ( (int) $owner->get_meta( '_dzkom_product_id' ) > 0 ) {
						return (int) $owner->get_meta( '_dzkom_product_id' );
					}
				}
			}
		}

		// 3. Same exact name on a linked product. Older-generation
		// lines can have no _dzkom_* meta at all, so without this
		// they would be classified "not DZKOM products" and skipped
		// — a partial order again. In a store whose catalogue is
		// the DZKOM catalogue, an exact-name match to a linked
		// product is the same product. F-20: only when exactly one
		// linked product matches; multiple matches are ambiguous,
		// map to nothing, and are logged.
		$name = (string) $product->get_name();
		if ( $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( $parent ) {
				$name = (string) $parent->get_name();
			}
		}
		if ( '' !== $name && class_exists( 'WP_Query' ) ) {
			$query   = new \WP_Query(
				array(
					'post_type'      => 'product',
					'post_status'    => 'publish',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'title'          => $name,
					'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Exact-title lookup for linked products only.
						array(
							'key'     => '_dzkom_product_id',
							'compare' => 'EXISTS',
						),
					),
				)
			);
			$matches = array();
			foreach ( (array) $query->posts as $other_id ) {
				if ( (int) $other_id === (int) $product->get_id()
					|| ( $product->is_type( 'variation' ) && (int) $other_id === (int) $product->get_parent_id() ) ) {
					continue;
				}
				$other = wc_get_product( $other_id );
				if ( $other && 0 === strcasecmp( trim( $other->get_name() ), trim( $name ) )
					&& (int) $other->get_meta( '_dzkom_product_id' ) > 0 ) {
					$matches[ (int) $other_id ] = (int) $other->get_meta( '_dzkom_product_id' );
				}
			}
			if ( 1 === count( $matches ) ) {
				return (int) reset( $matches );
			}
			if ( count( $matches ) > 1 ) {
				self::$ambiguous_name_logs[] = sprintf(
					/* translators: 1: product name, 2: number of matching linked products. */
					__( 'Exact-name fallback skipped for "%1$s": %2$d linked products share that name, so the line was not mapped to any of them.', 'product-and-order-sync-for-dzkom' ),
					$name,
					count( $matches )
				);
				return 0;
			}
		}

		// 4. Same slug (duplicate -2/-3 suffix ignored) on a linked product.
		$slug = (string) $product->get_slug();
		if ( $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( $parent ) {
				$slug = (string) $parent->get_slug();
			}
		}
		$slug = preg_replace( '/-\d+$/', '', $slug );
		if ( '' !== $slug && function_exists( 'get_page_by_path' ) ) {
			$post = get_page_by_path( $slug, OBJECT, 'product' );
			if ( $post && 'trash' !== $post->post_status ) {
				$linked = wc_get_product( $post->ID );
				if ( $linked && (int) $linked->get_meta( '_dzkom_product_id' ) > 0 ) {
					return (int) $linked->get_meta( '_dzkom_product_id' );
				}
			}
		}

		return 0;
	}

	/**
	 * Write any queued ambiguous exact-name logs (F-20).
	 */
	private function flush_ambiguous_name_logs() {
		foreach ( array_unique( self::$ambiguous_name_logs ) as $message ) {
			$this->log_error( 'order', $message );
		}
		self::$ambiguous_name_logs = array();
	}

	/**
	 * Does this product look like it came from DZKOM, even if its
	 * _dzkom_product_id link is missing?
	 *
	 * Reset deletes only the link meta; the other _dzkom_* meta the
	 * importer wrote (badge, section, buying price, SEO, timestamps)
	 * and _dzkom_variant_id on variations remain. A cart can mix old
	 * Reset-unlinked products with new linked duplicates; sending
	 * only the linked lines would record a smaller order in DZKOM
	 * than the WooCommerce order — silent data loss. A line that
	 * is DZKOM-origin but unlinked must block the send (with a clear
	 * note + Retry), never be silently dropped from a partial order.
	 *
	 * @param \WC_Product $product Line-item product.
	 * @return bool
	 */
	private static function is_dzkom_origin( \WC_Product $product ) {
		if ( (int) $product->get_meta( '_dzkom_variant_id' ) > 0 ) {
			return true;
		}

		$meta_keys = array(
			'_dzkom_product_id',
			'_dzkom_badge',
			'_dzkom_section',
			'_dzkom_buying_price',
			'_dzkom_free_shipping',
			'_dzkom_max_order_qty',
			'_dzkom_seo_title',
			'_dzkom_created_at',
			'_dzkom_updated_at',
		);

		foreach ( $meta_keys as $key ) {
			$value = $product->get_meta( $key );
			if ( '' !== $value && null !== $value && false !== $value ) {
				return true;
			}
		}

		if ( $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( $parent ) {
				return self::is_dzkom_origin( $parent );
			}
		}

		return false;
	}

	/**
	 * The actual sync. Separated so sync_order() can catch everything.
	 *
	 * F-18: a per-order transient lock (60s TTL) is held across the
	 * check-send-mark sequence and the synced flag is re-checked
	 * inside the lock on a freshly read order, so checkout, a second
	 * checkout hook and Retry clicks cannot race each other into a
	 * duplicate DZKOM order. Retry respects the same lock. (A
	 * transient is not a hard atomic primitive in WordPress, so a
	 * residual race window remains; the in-request guard, the synced
	 * flag and this lock together make duplicates very unlikely.
	 * DZKOM's externalOrderId is documented as non-unique, so the
	 * server cannot dedupe for us.)
	 *
	 * @param int|\WC_Order $order Order ID or order object.
	 * @return string Status: sent|already|locked|blocked|failed|skipped.
	 */
	private function do_sync_order( $order ) {
		if ( ! $this->api()->is_configured() ) {
			return 'skipped';
		}

		$wc_order = $order instanceof \WC_Order ? $order : wc_get_order( $order );

		if ( ! $wc_order instanceof \WC_Order ) {
			return 'skipped';
		}

		$order_id = $wc_order->get_id();

		// Already sent (successfully) — never send twice.
		if ( 'yes' === $wc_order->get_meta( '_dzkom_order_synced' ) ) {
			return 'already';
		}

		// Draft orders (Checkout block, before place-order) are not orders.
		if ( 'checkout-draft' === $wc_order->get_status() ) {
			return 'skipped';
		}

		// Already handled in this request (both hooks firing once).
		if ( isset( self::$synced_in_request[ $order_id ] ) ) {
			return 'already';
		}

		$lock_key   = 'dzkom_woo_sync_order_lock_' . $order_id;
		$lock_token = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( 'dzkom_', true );

		if ( false !== get_transient( $lock_key ) ) {
			return 'locked';
		}

		set_transient( $lock_key, $lock_token, 60 );

		try {
			// Re-read and re-check the synced flag inside the lock:
			// another request may have sent the order meanwhile.
			$fresh = wc_get_order( $order_id );
			if ( $fresh instanceof \WC_Order ) {
				$wc_order = $fresh;
				if ( 'yes' === $wc_order->get_meta( '_dzkom_order_synced' ) ) {
					return 'already';
				}
			}

			self::$synced_in_request[ $order_id ] = true;

			return $this->send_order_locked( $wc_order );
		} finally {
			// Release only our own lock.
			if ( get_transient( $lock_key ) === $lock_token ) {
				delete_transient( $lock_key );
			}
		}
	}

	/**
	 * Build, validate and send one order. Caller holds the lock.
	 *
	 * @param \WC_Order $wc_order WooCommerce order.
	 * @return string Status: sent|blocked|failed|skipped.
	 */
	private function send_order_locked( \WC_Order $wc_order ) {
		$order_id = $wc_order->get_id();
		$payload  = $this->build_payload( $wc_order );

		$this->flush_ambiguous_name_logs();

		$blocked = array();

		if ( ! empty( $this->skipped_dzkom_lines ) ) {
			// NEVER send a partial order: some lines are DZKOM
			// products whose link is missing (e.g. after Reset).
			$blocked[] = sprintf(
				/* translators: %s: comma-separated product names. */
				__( 'these lines are DZKOM products but are not linked: %s. Re-import the product(s) to re-link them, then click Retry', 'product-and-order-sync-for-dzkom' ),
				implode( ', ', $this->skipped_dzkom_lines )
			);
		}

		if ( ! empty( $this->deleted_product_lines ) ) {
			// F-19: a line whose product was deleted must never be
			// silently dropped from a partial send.
			$blocked[] = sprintf(
				/* translators: %s: comma-separated product names. */
				__( 'the WooCommerce product for these lines no longer exists: %s. Restore or re-import the product(s), then click Retry', 'product-and-order-sync-for-dzkom' ),
				implode( ', ', $this->deleted_product_lines )
			);
		}

		if ( ! empty( $this->missing_variant_lines ) ) {
			$blocked[] = sprintf(
				/* translators: %s: comma-separated product names. */
				__( 'these variation lines have no stored DZKOM variant ID, so the required variantId cannot be sent: %s. Re-import the product(s) to store the variant ID, then click Retry', 'product-and-order-sync-for-dzkom' ),
				implode( ', ', $this->missing_variant_lines )
			);
		}

		if ( ! empty( $blocked ) ) {
			$message = sprintf(
				/* translators: %s: blocking reasons. */
				__( 'DZKOM sync blocked: %s. Nothing was sent (no partial order).', 'product-and-order-sync-for-dzkom' ),
				implode( '; ', $blocked )
			);
			$wc_order->add_order_note( $message );
			$wc_order->update_meta_data( '_dzkom_sync_error', $message );
			$wc_order->save();
			$this->log_error( 'order', sprintf( 'Order #%d: %s', $order_id, $message ) );
			return 'blocked';
		}

		if ( null === $payload ) {
			// No DZKOM products in this order — nothing to send.
			return 'skipped';
		}

		// Payload pre-validation: fail clearly before any API call.
		$invalid = self::validate_payload( $payload );
		if ( '' !== $invalid ) {
			$wc_order->add_order_note( $invalid );
			$wc_order->update_meta_data( '_dzkom_sync_error', $invalid );
			$wc_order->save();
			$this->log_error( 'order', sprintf( 'Order #%d: %s', $order_id, $invalid ) );
			return 'blocked';
		}

		$result = $this->api()->create_order( $payload );

		if ( is_wp_error( $result ) ) {
			$message = $this->api()->error_message( $result );
			$wc_order->add_order_note(
				sprintf(
					/* translators: %s: the DZKOM error message. */
					__( 'DZKOM sync failed: %s', 'product-and-order-sync-for-dzkom' ),
					$message
				)
			);
			$wc_order->update_meta_data( '_dzkom_sync_error', $message );
			$wc_order->save();
			$this->log_error( 'order', sprintf( 'Order #%d: %s', $order_id, $message ) );
			return 'failed';
		}

		$dzkom_order_number = isset( $result['orderNumber'] ) ? (string) $result['orderNumber'] : '';
		$dzkom_order_id     = isset( $result['id'] ) ? (int) $result['id'] : 0;

		$wc_order->add_order_note(
			sprintf(
				/* translators: %s: the DZKOM order number. */
				__( 'Order sent to DZKOM (DZKOM order %s).', 'product-and-order-sync-for-dzkom' ),
				'' !== $dzkom_order_number ? $dzkom_order_number : '#' . $dzkom_order_id
			)
		);

		// Verify DZKOM recorded the same quantities we sent. A
		// mismatch must be visible, never silent — but the order is
		// still marked synced below so Retry cannot duplicate it.
		$discrepancy = $this->response_discrepancy( $payload['items'], $result );
		if ( '' !== $discrepancy ) {
			$wc_order->add_order_note( $discrepancy );
			$wc_order->update_meta_data( '_dzkom_sync_warning', $discrepancy );
			$this->log_error( 'order', sprintf( 'Order #%d: %s', $order_id, $discrepancy ) );
		}

		if ( ! empty( $this->skipped_other_lines ) ) {
			$wc_order->add_order_note(
				sprintf(
					/* translators: %s: comma-separated product names. */
					__( 'Not sent to DZKOM (not DZKOM products): %s.', 'product-and-order-sync-for-dzkom' ),
					implode( ', ', $this->skipped_other_lines )
				)
			);
		}

		$this->log_error(
			'order',
			sprintf(
				'Order #%d sent to DZKOM %s: items %s.',
				$order_id,
				'' !== $dzkom_order_number ? $dzkom_order_number : '#' . $dzkom_order_id,
				(string) wp_json_encode( $payload['items'] )
			)
		);
		$wc_order->update_meta_data( '_dzkom_order_synced', 'yes' );
		$wc_order->update_meta_data( '_dzkom_order_id', (string) $dzkom_order_id );
		$wc_order->update_meta_data( '_dzkom_order_number', $dzkom_order_number );
		$wc_order->update_meta_data( '_dzkom_sent_items', (string) wp_json_encode( $payload['items'] ) );
		$wc_order->delete_meta_data( '_dzkom_sync_error' );
		$wc_order->save();

		return 'sent';
	}

	/**
	 * Pre-validate a payload before the API call.
	 *
	 * Items must be non-empty, every quantity at least 1, and a
	 * customer phone must be present — otherwise DZKOM would reject
	 * the order and Retry could never succeed until the order data
	 * is fixed, so say so clearly up front.
	 *
	 * @param array $payload Order payload.
	 * @return string '' when valid, otherwise the blocking message.
	 */
	private static function validate_payload( array $payload ) {
		if ( empty( $payload['items'] ) || ! is_array( $payload['items'] ) ) {
			return __( 'DZKOM sync blocked: the order has no DZKOM items to send. Nothing was sent.', 'product-and-order-sync-for-dzkom' );
		}

		foreach ( $payload['items'] as $item ) {
			if ( ! isset( $item['quantity'] ) || (int) $item['quantity'] < 1 ) {
				return __( 'DZKOM sync blocked: an order line has a quantity below 1. Fix the order quantity, then click Retry. Nothing was sent.', 'product-and-order-sync-for-dzkom' );
			}
		}

		if ( empty( $payload['customerPhone'] ) || '' === trim( (string) $payload['customerPhone'] ) ) {
			return __( 'DZKOM sync blocked: the order has no customer phone number, which DZKOM requires. Add a billing phone to the order, then click Retry. Nothing was sent.', 'product-and-order-sync-for-dzkom' );
		}

		return '';
	}

	/**
	 * Build the DZKOM order payload from a WooCommerce order.
	 *
	 * Prices and delivery charge are NOT sent — DZKOM pricing is
	 * server-authoritative and the delivery charge is calculated
	 * server-side when omitted.
	 *
	 * Every DZKOM-mapped line goes into ONE payload under the same
	 * externalOrderId (the WooCommerce order number). Lines with the
	 * same productId (two variations of one parent, or the same
	 * product added twice) are MERGED into one item with the total
	 * quantity: the API has no variant field, and whether DZKOM
	 * dedupes duplicate productIds is undocumented — merging keeps
	 * the total quantity correct either way. Which variations were
	 * ordered stays distinct in the notes (below).
	 *
	 * Variant data (which size/colour) has no field of its own in
	 * the API, so it is written into the order `notes` (doc: max
	 * 500 chars, stored as order notes) in readable form, e.g.
	 * "Variant: Example Product — L/Green ×2".
	 * A customer note, when present, is kept and the variant block
	 * is appended after it.
	 *
	 * @param \WC_Order $wc_order WooCommerce order.
	 * @return array|null Payload, or null when no line has a DZKOM product.
	 */
	private function build_payload( \WC_Order $wc_order ) {
		$items_by_id   = array();
		$variant_lines = array();

		$this->skipped_dzkom_lines   = array();
		$this->skipped_other_lines   = array();
		$this->deleted_product_lines = array();
		$this->missing_variant_lines = array();

		foreach ( $wc_order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}

			$product = $item->get_product();

			if ( ! $product ) {
				// F-19: record the deleted-product line by its order
				// line name so the send can block instead of
				// silently dropping it (never-partial guarantee).
				$this->deleted_product_lines[] = sprintf(
					'%s ×%d',
					$item->get_name(),
					max( 1, (int) $item->get_quantity() )
				);
				continue;
			}

			// Only DZKOM-imported products are sent. Unlinked
			// DZKOM-origin lines are recorded so do_sync_order()
			// can block the partial send instead of dropping them.
			$dzkom_id = self::resolve_dzkom_id( $product );

			if ( $dzkom_id <= 0 ) {
				$label = sprintf( '%s ×%d', $item->get_name(), max( 1, (int) $item->get_quantity() ) );
				if ( self::is_dzkom_origin( $product ) ) {
					$this->skipped_dzkom_lines[] = $label;
				} else {
					$this->skipped_other_lines[] = $label;
				}
				continue;
			}

			// Raw quantity: validate_payload() rejects values below 1
			// instead of silently rounding them up to 1.
			$quantity = (int) $item->get_quantity();

			// API doc: variantId is REQUIRED when the DZKOM product
			// is type "variant" and FORBIDDEN when "single" (422).
			// A WooCommerce variation line therefore sends the
			// stored _dzkom_variant_id; a simple line sends no
			// variantId key at all. A variation without a stored
			// variant ID blocks the whole send (never guess, never
			// drop the line silently).
			$variant_id = 0;
			if ( $product->is_type( 'variation' ) ) {
				$variant_id = (int) $product->get_meta( '_dzkom_variant_id' );
				if ( $variant_id <= 0 ) {
					$this->missing_variant_lines[] = sprintf( '%s ×%d', $item->get_name(), max( 1, $quantity ) );
					continue;
				}
			}

			// Merge duplicates by (productId, variantId) as the API does.
			$merge_key = $dzkom_id . ':' . $variant_id;
			if ( isset( $items_by_id[ $merge_key ] ) ) {
				$items_by_id[ $merge_key ]['quantity'] += $quantity;
			} else {
				$entry = array(
					'productId' => $dzkom_id,
					'quantity'  => $quantity,
				);
				if ( $variant_id > 0 ) {
					$entry['variantId'] = $variant_id;
				}
				$items_by_id[ $merge_key ] = $entry;
			}

			if ( $product->is_type( 'variation' ) ) {
				$variant_lines[] = $this->variant_note_line( $item, $product );
			}
		}

		$items = array_values( $items_by_id );

		if ( empty( $items ) ) {
			return null;
		}

		$billing_name  = trim( $wc_order->get_billing_first_name() . ' ' . $wc_order->get_billing_last_name() );
		$shipping_name = trim( $wc_order->get_shipping_first_name() . ' ' . $wc_order->get_shipping_last_name() );
		$name          = '' !== $billing_name ? $billing_name : $shipping_name;

		$phone = preg_replace( '/[\s\-()]/', '', (string) $wc_order->get_billing_phone() );

		$address = $this->format_address( $wc_order );

		return array(
			'customerName'    => $name,
			'customerPhone'   => $phone,
			'customerAddress' => $address,
			'deliveryArea'    => $this->delivery_area( $wc_order ),
			'items'           => $items,
			'discount'        => (int) round( (float) $wc_order->get_discount_total() ),
			'advance'         => 0,
			'externalOrderId' => (string) $wc_order->get_order_number(),
			'remark'          => $this->remark( $wc_order ),
			'notes'           => $this->order_notes( $wc_order, $variant_lines ),
			'source'          => 'woocommerce',
		);
	}

	/**
	 * Compare sent items with the items DZKOM returned.
	 *
	 * @param array $sent_items   Items sent in the payload.
	 * @param array $result       Decoded DZKOM response data.
	 * @return string '' when they match (or DZKOM returned no items),
	 *                otherwise a human-readable warning.
	 */
	private function response_discrepancy( array $sent_items, array $result ) {
		if ( empty( $result['items'] ) || ! is_array( $result['items'] ) ) {
			return '';
		}

		$sent = array();
		foreach ( $sent_items as $item ) {
			$key          = (int) $item['productId'] . ':' . (int) ( $item['variantId'] ?? 0 );
			$sent[ $key ] = ( $sent[ $key ] ?? 0 ) + (int) $item['quantity'];
		}

		$recorded = array();
		foreach ( $result['items'] as $item ) {
			if ( isset( $item['productId'] ) ) {
				$key              = (int) $item['productId'] . ':' . (int) ( $item['variantId'] ?? 0 );
				$recorded[ $key ] = ( $recorded[ $key ] ?? 0 ) + (int) ( $item['quantity'] ?? 0 );
			}
		}

		if ( $sent === $recorded ) {
			return '';
		}

		return sprintf(
			/* translators: 1: sent items JSON, 2: recorded items JSON. */
			__( 'Warning: DZKOM recorded different items than sent. Sent: %1$s. DZKOM returned: %2$s. Check the DZKOM order before fulfilling.', 'product-and-order-sync-for-dzkom' ),
			(string) wp_json_encode( $sent ),
			(string) wp_json_encode( $recorded )
		);
	}

	/**
	 * One readable variant line for the order notes, e.g.
	 * "Example Product — L/Green ×2".
	 *
	 * @param \WC_Order_Item_Product $item    Order line item.
	 * @param \WC_Product            $product Variation product.
	 * @return string
	 */
	private function variant_note_line( \WC_Order_Item_Product $item, \WC_Product $product ) {
		$parent = wc_get_product( $product->get_parent_id() );
		$name   = $parent ? $parent->get_name() : $item->get_name();

		$attributes = array();
		foreach ( (array) $product->get_attributes() as $value ) {
			$value = trim( (string) $value );
			if ( '' !== $value ) {
				$attributes[] = $value;
			}
		}

		$label = $name;
		if ( ! empty( $attributes ) ) {
			$label .= ' — ' . implode( '/', $attributes );
		}

		return sprintf( '%s ×%d', $label, max( 1, (int) $item->get_quantity() ) );
	}

	/**
	 * Compose the payload `notes` value (doc: max 500 chars).
	 *
	 * The customer's own note is kept; the variant block is appended
	 * after it. When the two together exceed 500 characters the
	 * customer note is shortened first so the variant data — the
	 * part DZKOM staff need to pick the right size/colour — always
	 * survives whole. Only a variant block that alone exceeds the
	 * limit is truncated.
	 *
	 * @param \WC_Order $wc_order      WooCommerce order.
	 * @param string[]  $variant_lines Readable variant lines.
	 * @return string Notes, at most 500 characters.
	 */
	private function order_notes( \WC_Order $wc_order, array $variant_lines ) {
		$customer_note = trim( (string) $wc_order->get_customer_note() );

		if ( empty( $variant_lines ) ) {
			return $this->truncate_notes( $customer_note );
		}

		$variant_block = 'Variant: ' . implode( '; ', $variant_lines );

		if ( '' === $customer_note ) {
			return $this->truncate_notes( $variant_block );
		}

		$separator = "\n";
		$budget    = 500 - $this->notes_length( $separator . $variant_block );

		if ( $budget < 0 ) {
			return $this->truncate_notes( $variant_block );
		}

		if ( $this->notes_length( $customer_note ) > $budget ) {
			$customer_note = rtrim( $this->notes_substr( $customer_note, 0, $budget ) );
		}

		return $customer_note . $separator . $variant_block;
	}

	/**
	 * Truncate notes to the API's 500-character limit.
	 *
	 * @param string $notes Notes text.
	 * @return string
	 */
	private function truncate_notes( $notes ) {
		if ( $this->notes_length( $notes ) <= 500 ) {
			return $notes;
		}

		return rtrim( $this->notes_substr( $notes, 0, 500 ) );
	}

	/**
	 * Character length (multibyte-safe when mbstring is available).
	 *
	 * @param string $text Text.
	 * @return int
	 */
	private function notes_length( $text ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
	}

	/**
	 * Character substring (multibyte-safe when mbstring is available).
	 *
	 * @param string $text   Text.
	 * @param int    $start  Start offset.
	 * @param int    $length Length.
	 * @return string
	 */
	private function notes_substr( $text, $start, $length ) {
		return function_exists( 'mb_substr' )
			? mb_substr( $text, $start, $length, 'UTF-8' )
			: substr( $text, $start, $length );
	}

	/**
	 * "Inside Dhaka" when the shipping/billing city or state is Dhaka,
	 * otherwise "Outside Dhaka".
	 *
	 * Approved rule. Note: DZKOM's courier zones also have a "Sub-Dhaka"
	 * zone (Gazipur, Savar, Narayanganj, Keraniganj, Tongi), but the
	 * orders API example only shows "Inside Dhaka" / "Outside Dhaka",
	 * and the delivery charge is calculated server-side anyway.
	 *
	 * @param \WC_Order $wc_order WooCommerce order.
	 * @return string
	 */
	private function delivery_area( \WC_Order $wc_order ) {
		$places = array(
			$wc_order->get_shipping_city(),
			$wc_order->get_billing_city(),
			$wc_order->get_shipping_state(),
			$wc_order->get_billing_state(),
		);

		foreach ( $places as $place ) {
			if ( false !== stripos( (string) $place, 'dhaka' ) ) {
				return 'Inside Dhaka';
			}
		}

		return 'Outside Dhaka';
	}

	/**
	 * Remark for the DZKOM order.
	 *
	 * @param \WC_Order $wc_order WooCommerce order.
	 * @return string
	 */
	private function remark( \WC_Order $wc_order ) {
		if ( 'cod' === $wc_order->get_payment_method() ) {
			return 'COD from WordPress checkout';
		}

		$method = $wc_order->get_payment_method_title();

		if ( '' !== $method ) {
			return sprintf(
				/* translators: %s: payment method title. */
				__( 'Order from WordPress checkout via %s', 'product-and-order-sync-for-dzkom' ),
				$method
			);
		}

		return 'Order from WordPress checkout';
	}

	/**
	 * One-line address from billing, falling back to shipping.
	 *
	 * @param \WC_Order $wc_order WooCommerce order.
	 * @return string
	 */
	private function format_address( \WC_Order $wc_order ) {
		$parts = array(
			$wc_order->get_billing_address_1(),
			$wc_order->get_billing_address_2(),
			$wc_order->get_billing_city(),
			$wc_order->get_billing_state(),
			$wc_order->get_billing_postcode(),
			$wc_order->get_billing_country(),
		);

		$parts = array_filter( array_map( 'trim', $parts ) );

		if ( empty( $parts ) ) {
			$parts = array_filter(
				array_map(
					'trim',
					array(
						$wc_order->get_shipping_address_1(),
						$wc_order->get_shipping_address_2(),
						$wc_order->get_shipping_city(),
						$wc_order->get_shipping_state(),
						$wc_order->get_shipping_postcode(),
						$wc_order->get_shipping_country(),
					)
				)
			);
		}

		return implode( ', ', $parts );
	}
}
