<?php
/**
 * "DZKOM Sent" column on the WooCommerce orders list, with Retry.
 *
 * Hook names — WooCommerce Code Reference (woocommerce.github.io, the
 * code reference D4 names as a developer resource), hook reference
 * listing for ListTable.php: `woocommerce_{order_type}_list_table_columns`
 * and `woocommerce_{order_type}_list_table_custom_column` (for regular
 * orders: `woocommerce_shop_order_list_table_columns` /
 * `woocommerce_shop_order_list_table_custom_column`). The legacy
 * posts-screen pair (`manage_edit-shop_order_columns` /
 * `manage_shop_order_posts_custom_column`) is registered as well, so
 * the column also works when HPOS is off.
 *
 * Security — Plugin Handbook (D1), AJAX in Plugins: the Retry action
 * is a logged-in-only `wp_ajax_` action; the handler verifies the
 * nonce with check_ajax_referer() first, then checks the
 * `edit_shop_orders` capability (the capability the orders screen
 * itself requires), and answers with wp_send_json_success/error.
 *
 * @package Product_And_Order_Sync_For_DZKOM
 */

namespace DZKOM_WooCommerce_Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class OrderColumns.
 */
class OrderColumns {

	/**
	 * Column key.
	 *
	 * @var string
	 */
	const COLUMN = 'dzkom_sent';

	/**
	 * Register WordPress hooks.
	 */
	public function register_hooks() {
		// HPOS orders list (WooCommerce 7.3+).
		add_filter( 'woocommerce_shop_order_list_table_columns', array( $this, 'add_column' ) );
		add_action( 'woocommerce_shop_order_list_table_custom_column', array( $this, 'render_column' ), 10, 2 );

		// Legacy posts-based orders list (HPOS off).
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_column' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_column_legacy' ), 10, 2 );

		// Retry (logged-in users only — no nopriv handler).
		add_action( 'wp_ajax_dzkom_retry_order', array( $this, 'handle_ajax_retry_order' ) );
	}

	/**
	 * Add the "DZKOM Sent" column.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public function add_column( $columns ) {
		$columns[ self::COLUMN ] = __( 'DZKOM Sent', 'product-and-order-sync-for-dzkom' );
		return $columns;
	}

	/**
	 * Render the cell on the HPOS orders list.
	 *
	 * @param string    $column Column key.
	 * @param \WC_Order $order  Order object.
	 */
	public function render_column( $column, $order ) {
		if ( self::COLUMN !== $column ) {
			return;
		}

		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		echo $this->cell_html( $order ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- cell_html() escapes everything it prints.
	}

	/**
	 * Render the cell on the legacy (posts) orders list.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Order post ID.
	 */
	public function render_column_legacy( $column, $post_id ) {
		if ( self::COLUMN !== $column ) {
			return;
		}

		$order = wc_get_order( $post_id );

		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		echo $this->cell_html( $order ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- cell_html() escapes everything it prints.
	}

	/**
	 * Cell HTML for one order.
	 *
	 * Sent successfully: a green "Delivered" pill (DZKOM dashboard
	 * style) plus the DZKOM order number when stored. Not sent and the
	 * order has DZKOM products: a "Retry" button. No DZKOM products
	 * in the order: an em dash — there is nothing to send, so no
	 * Retry is offered.
	 *
	 * @param \WC_Order $order Order object.
	 * @return string
	 */
	public function cell_html( \WC_Order $order ) {
		if ( 'yes' === $order->get_meta( '_dzkom_order_synced' ) ) {
			$number = (string) $order->get_meta( '_dzkom_order_number' );
			$id     = (int) $order->get_meta( '_dzkom_order_id' );
			$label  = '' !== $number ? $number : ( $id > 0 ? '#' . $id : '' );

			return sprintf(
				'<span class="dzkom-pill dzkom-pill-green"><span class="dzkom-dot"></span>%1$s%2$s</span>',
				esc_html__( 'Delivered', 'product-and-order-sync-for-dzkom' ),
				'' !== $label ? ' ' . esc_html( $label ) : ''
			);
		}

		if ( ! OrderSync::order_has_dzkom_products( $order ) ) {
			return '&mdash;';
		}

		return sprintf(
			'<button type="button" class="button button-small dzkom-retry-order" data-order-id="%1$d">%2$s</button>',
			$order->get_id(),
			esc_html__( 'Retry', 'product-and-order-sync-for-dzkom' )
		);
	}

	/**
	 * Handle the Retry button (AJAX).
	 *
	 * Re-sends the order to DZKOM through OrderSync::retry_order().
	 * The cell becomes the Delivered badge ONLY when the API answers
	 * success — on failure the button stays and the error is returned.
	 */
	public function handle_ajax_retry_order() {
		if ( ! check_ajax_referer( 'dzkom_ajax', 'nonce', false ) ) {
			wp_send_json_error(
				array( 'message' => __( 'Security check failed. Reload the page and try again.', 'product-and-order-sync-for-dzkom' ) ),
				403
			);
		}

		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_send_json_error(
				array( 'message' => __( 'You do not have permission to retry orders.', 'product-and-order-sync-for-dzkom' ) ),
				403
			);
		}

		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;

		if ( 0 === $order_id ) {
			wp_send_json_error(
				array( 'message' => __( 'Missing order ID.', 'product-and-order-sync-for-dzkom' ) ),
				400
			);
		}

		$order_sync = new OrderSync();
		$result     = $order_sync->retry_order( $order_id );

		if ( empty( $result['success'] ) ) {
			wp_send_json_error(
				array( 'message' => isset( $result['message'] ) ? $result['message'] : __( 'DZKOM sync failed.', 'product-and-order-sync-for-dzkom' ) )
			);
		}

		$order = wc_get_order( $order_id );

		wp_send_json_success(
			array(
				'dzkom_order_number' => isset( $result['dzkom_order_number'] ) ? $result['dzkom_order_number'] : '',
				'dzkom_order_id'     => isset( $result['dzkom_order_id'] ) ? (int) $result['dzkom_order_id'] : 0,
				'cell_html'          => $order instanceof \WC_Order ? $this->cell_html( $order ) : '',
			)
		);
	}
}
