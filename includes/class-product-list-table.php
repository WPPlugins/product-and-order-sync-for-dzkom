<?php
/**
 * DZKOM product list table.
 *
 * WordPress default table (WP_List_Table) — Plugin Handbook (D1),
 * Admin Menus / List Tables. 20 products per page, WordPress
 * pagination, search box (keyword sent to the API as q). The table
 * keeps WP_List_Table behaviour, but its cells are rendered with
 * DZKOM-style markup (pills, bold prices, name + slug) and the
 * stylesheet (assets/css/dzkom-admin.css) restyles it to look like
 * the DZKOM dashboard table.
 *
 * @package Product_And_Order_Sync_For_DZKOM
 */

namespace DZKOM_WooCommerce_Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ProductListTable.
 */
class ProductListTable extends \WP_List_Table {

	use HasApiClient;
	use LogsErrors;

	/**
	 * Products per page.
	 *
	 * @var int
	 */
	const PER_PAGE = 20;

	/**
	 * DZKOM product IDs already imported into WooCommerce.
	 *
	 * @var array<int, bool>
	 */
	private $imported_ids = array();

	/**
	 * Last API error message, if the list could not be loaded.
	 *
	 * @var string
	 */
	private $load_error = '';

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'dzkom_product',
				'plural'   => 'dzkom_products',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Columns.
	 *
	 * @return array
	 */
	public function get_columns() {
		return array(
			'cb'       => '<input type="checkbox" />',
			'image'    => __( 'Image', 'product-and-order-sync-for-dzkom' ),
			'name'     => __( 'Product', 'product-and-order-sync-for-dzkom' ),
			'sku'      => __( 'SKU', 'product-and-order-sync-for-dzkom' ),
			'category' => __( 'Category', 'product-and-order-sync-for-dzkom' ),
			'brand'    => __( 'Brand', 'product-and-order-sync-for-dzkom' ),
			'price'    => __( 'Price', 'product-and-order-sync-for-dzkom' ),
			'stock'    => __( 'Stock', 'product-and-order-sync-for-dzkom' ),
			'type'     => __( 'Type', 'product-and-order-sync-for-dzkom' ),
			'actions'  => __( 'Actions', 'product-and-order-sync-for-dzkom' ),
		);
	}

	/**
	 * Checkbox column (bulk add). WordPress core renders the
	 * select-all checkbox in the header for the `cb` column, and the
	 * bulk "Add Products" button (above the table) is enabled by
	 * JavaScript only while at least one box is checked.
	 *
	 * @param array $item Product data from the API.
	 * @return string
	 */
	public function column_cb( $item ) {
		$product_id = isset( $item['id'] ) ? (int) $item['id'] : 0;
		$name       = isset( $item['name'] ) && is_scalar( $item['name'] ) ? (string) $item['name'] : '';
		$slug       = isset( $item['slug'] ) && is_scalar( $item['slug'] ) ? (string) $item['slug'] : '';
		$sku        = isset( $item['sku'] ) && is_scalar( $item['sku'] ) ? (string) $item['sku'] : '';

		return sprintf(
			'<input type="checkbox" name="dzkom_products[]" value="%1$d" class="dzkom-bulk-checkbox" data-product-name="%2$s" data-product-slug="%3$s" data-product-sku="%4$s" />',
			$product_id,
			esc_attr( $name ),
			esc_attr( $slug ),
			esc_attr( $sku )
		);
	}

	/**
	 * No sortable columns in v1 — the API documents no sort parameter.
	 *
	 * @return array
	 */
	public function get_sortable_columns() {
		return array();
	}

	/**
	 * Load the current page of products from the API.
	 */
	public function prepare_items() {
		$columns  = $this->get_columns();
		$hidden   = array();
		$sortable = $this->get_sortable_columns();

		$this->_column_headers = array( $columns, $hidden, $sortable );

		$page   = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list pagination.
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list search.

		$result = $this->api()->get_products( $page, self::PER_PAGE, $search );

		if ( is_wp_error( $result ) ) {
			$this->load_error = $this->api()->error_message( $result );
			$this->items      = array();
			$this->set_pagination_args(
				array(
					'total_items' => 0,
					'per_page'    => self::PER_PAGE,
				)
			);
			$this->log_error( 'connection', $this->load_error );
			return;
		}

		$this->items = isset( $result['items'] ) && is_array( $result['items'] ) ? $result['items'] : array();
		$total       = isset( $result['total'] ) ? (int) $result['total'] : count( $this->items );

		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => self::PER_PAGE,
				'total_pages' => max( 1, (int) ceil( $total / self::PER_PAGE ) ),
			)
		);

		$this->imported_ids = $this->find_imported_ids( $this->items );
	}

	/**
	 * Last load error, if any.
	 *
	 * @return string
	 */
	public function get_load_error() {
		return $this->load_error;
	}

	/**
	 * Text shown when the list is empty.
	 */
	public function no_items() {
		esc_html_e( 'No products found. Check the connection settings above, or add products in the DZKOM dashboard.', 'product-and-order-sync-for-dzkom' );
	}

	/**
	 * Image column.
	 *
	 * @param array $item Product data from the API.
	 * @return string
	 */
	public function column_image( $item ) {
		$images = isset( $item['images'] ) && is_array( $item['images'] ) ? $item['images'] : array();
		$first  = isset( $images[0] ) ? $images[0] : '';
		if ( is_array( $first ) ) {
			$first = $first['url'] ?? ( $first['src'] ?? ( $first['path'] ?? '' ) );
		}
		$first = is_string( $first ) ? $first : '';

		if ( '' === $first ) {
			return '&mdash;';
		}

		$url = $this->api()->image_url( $first );

		return sprintf(
			'<img src="%1$s" alt="" width="48" height="48" class="dzkom-thumb" />',
			esc_url( $url )
		);
	}

	/**
	 * Name column.
	 *
	 * @param array $item Product data from the API.
	 * @return string
	 */
	public function column_name( $item ) {
		$name = isset( $item['name'] ) ? (string) $item['name'] : '';
		$slug = isset( $item['slug'] ) ? (string) $item['slug'] : '';

		$html = '<span class="dzkom-name">' . esc_html( $name ) . '</span>';

		if ( '' !== $slug ) {
			$html .= '<br /><span class="dzkom-slug">' . esc_html( $slug ) . '</span>';
		}

		return $html;
	}

	/**
	 * Default column renderer (sku, category, brand, price, stock, type).
	 *
	 * @param array  $item        Product data from the API.
	 * @param string $column_name Column key.
	 * @return string
	 */
	public function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'sku':
				return esc_html( isset( $item['sku'] ) ? (string) $item['sku'] : '&mdash;' );

			case 'category':
				$category    = isset( $item['category'] ) ? (string) $item['category'] : '';
				$subcategory = isset( $item['subcategory'] ) ? (string) $item['subcategory'] : '';
				$text        = $category;
				if ( '' !== $subcategory ) {
					$text .= ' / ' . $subcategory;
				}
				return '' !== $text ? esc_html( $text ) : '&mdash;';

			case 'brand':
				return esc_html( isset( $item['brandName'] ) ? (string) $item['brandName'] : '&mdash;' );

			case 'price':
				return $this->format_price( $item );

			case 'stock':
				$in_stock = ! empty( $item['inStock'] );
				$quantity = isset( $item['stockQuantity'] ) ? (int) $item['stockQuantity'] : 0;
				if ( $in_stock ) {
					return sprintf(
						'<span class="dzkom-pill dzkom-pill-green"><span class="dzkom-dot"></span>%1$s</span>',
						sprintf(
							/* translators: %d: stock quantity. */
							esc_html__( 'In stock (%d)', 'product-and-order-sync-for-dzkom' ),
							$quantity
						)
					);
				}
				return sprintf(
					'<span class="dzkom-pill dzkom-pill-red"><span class="dzkom-dot"></span>%1$s</span>',
					esc_html__( 'Out of stock', 'product-and-order-sync-for-dzkom' )
				);

			case 'type':
				$type     = isset( $item['productType'] ) ? (string) $item['productType'] : '';
				$variants = isset( $item['variants'] ) && is_array( $item['variants'] ) ? count( $item['variants'] ) : 0;
				if ( $variants > 0 ) {
					$type .= sprintf(
						/* translators: %d: number of variants. */
						__( ' (%d variants)', 'product-and-order-sync-for-dzkom' ),
						$variants
					);
				}
				return '' !== $type ? '<span class="dzkom-type">' . esc_html( $type ) . '</span>' : '&mdash;';

			default:
				return '&mdash;';
		}
	}

	/**
	 * Actions column: Add Product button, or Already Added.
	 *
	 * The button is a plain button, not a link — JavaScript asks for
	 * confirmation in a modal and imports over AJAX, so the page never
	 * reloads. The button carries the row slug/SKU so the importer
	 * can narrow its API search (F-22).
	 *
	 * @param array $item Product data from the API.
	 * @return string
	 */
	public function column_actions( $item ) {
		$product_id = isset( $item['id'] ) ? (int) $item['id'] : 0;

		if ( 0 === $product_id ) {
			return '&mdash;';
		}

		if ( isset( $this->imported_ids[ $product_id ] ) ) {
			return sprintf(
				'<span class="dzkom-pill dzkom-pill-green"><span class="dzkom-dot"></span>%s</span>',
				esc_html__( 'Already Added', 'product-and-order-sync-for-dzkom' )
			);
		}

		$name = isset( $item['name'] ) && is_scalar( $item['name'] ) ? (string) $item['name'] : '';
		$slug = isset( $item['slug'] ) && is_scalar( $item['slug'] ) ? (string) $item['slug'] : '';
		$sku  = isset( $item['sku'] ) && is_scalar( $item['sku'] ) ? (string) $item['sku'] : '';

		return sprintf(
			'<button type="button" class="button button-primary button-small dzkom-add-product" data-product-id="%1$d" data-product-name="%2$s" data-product-slug="%3$s" data-product-sku="%4$s">%5$s</button>',
			$product_id,
			esc_attr( $name ),
			esc_attr( $slug ),
			esc_attr( $sku ),
			esc_html__( 'Add Product', 'product-and-order-sync-for-dzkom' )
		);
	}

	/**
	 * Format the price cell: current price, regular price struck through
	 * and discount percent where present. Prices are integer BDT.
	 *
	 * @param array $item Product data from the API.
	 * @return string
	 */
	private function format_price( $item ) {
		$current  = isset( $item['currentPrice'] ) ? (int) $item['currentPrice'] : 0;
		$regular  = isset( $item['regularPrice'] ) ? (int) $item['regularPrice'] : 0;
		$discount = isset( $item['discountPercent'] ) ? (int) $item['discountPercent'] : 0;

		$html = sprintf( '<span class="dzkom-price-current">&#2547;%s</span>', number_format_i18n( $current ) );

		if ( $regular > $current ) {
			$html .= sprintf( ' <del>&#2547;%s</del>', number_format_i18n( $regular ) );
		}

		if ( $discount > 0 ) {
			$html .= sprintf( ' <span class="dzkom-pill dzkom-pill-amber">-%d%%</span>', $discount );
		}

		return $html;
	}

	/**
	 * Which of the listed DZKOM products are already in WooCommerce?
	 *
	 * One meta query for the whole page, not one per row.
	 *
	 * @param array $items Products from the API.
	 * @return array<int, bool> DZKOM product IDs already imported.
	 */
	private function find_imported_ids( $items ) {
		$ids = array();

		foreach ( $items as $item ) {
			if ( isset( $item['id'] ) ) {
				$ids[] = (int) $item['id'];
			}
		}

		if ( empty( $ids ) ) {
			return array();
		}

		$query = new \WP_Query(
			array(
				'post_type'      => 'product',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One bounded query per list page.
					array(
						'key'     => '_dzkom_product_id',
						'value'   => $ids,
						'compare' => 'IN',
						'type'    => 'NUMERIC',
					),
				),
			)
		);

		$found = array();
		foreach ( $query->posts as $post_id ) {
			$dzkom_id = (int) get_post_meta( $post_id, '_dzkom_product_id', true );
			if ( $dzkom_id > 0 ) {
				$found[ $dzkom_id ] = true;
			}
		}

		return $found;
	}
}
