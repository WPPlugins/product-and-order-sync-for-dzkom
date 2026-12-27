=== Product and Order Sync for DZKOM ===
Contributors: dilouarbd
Tags: woocommerce, crm, sync, products, orders
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: woocommerce
WC requires at least: 8.0
WC tested up to: 11.3
Stable tag: 1.1.6
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Import DZKOM products into WooCommerce and send checkout orders containing them to DZKOM, with a Delivered/Retry status column.

== Description ==

Product and Order Sync for DZKOM connects a WooCommerce store to a DZKOM shop through the DZKOM API. It does two jobs:

1. **Import products** — After entering your DZKOM shop URL and API key under **DZKOM Sync** in wp-admin, the **Products** tab lists the shop's products (20 per page, with search). Add products one by one or in bulk, without a page reload. Variants become WooCommerce variations, with price, stock, images (up to 10 per product), categories, brand, specifications and SEO fields where DZKOM provides them. Re-importing updates the existing product instead of duplicating it.
2. **Send orders** — When a customer checks out (classic checkout or Checkout block) with DZKOM-imported products, the order is sent to DZKOM once, at checkout. Prices and delivery charge are not sent (DZKOM calculates both); variation size/colour travels in the order notes. The orders list gains a **DZKOM Sent** column with a green **Delivered** badge and DZKOM order number, or a **Retry** button. A failed send never blocks checkout; it is recorded as an order note and in the plugin log.

No storefront display; nothing is sent until an administrator configures a DZKOM shop URL and API key. See **External Services** below.

== Features ==

* One-click single and bulk product import (simple and variable products).
* Re-import updates in place — no duplicates; **Reset** unlinks imported products so they can be added again.
* Automatic order sync on classic checkout and the Checkout block; HPOS compatible.
* Never-partial guarantee: an unmappable line (unlinked or deleted product) blocks the whole send with a clear order note.
* Delivered badge + Retry button; a per-order send lock prevents duplicate sends.
* HTTPS-only connection; the API key is masked (last 4 characters), never logged, and can be cleared in settings.
* Recent Log for connection, import and order failures.

== Installation ==

1. Install and activate WooCommerce first.
2. Upload the `product-and-order-sync-for-dzkom` folder to `/wp-content/plugins/`, or install the ZIP via **Plugins > Add New > Upload Plugin**, then activate **Product and Order Sync for DZKOM**.
3. Go to **DZKOM Sync > Settings** and enter the API Base URL (your DZKOM shop URL, e.g. `https://www.dzkom.com/s/23` — it must start with `https://`, and the shop ID is taken from the URL) and the API Key from the DZKOM dashboard (**Settings > Store > WordPress & External API**).
4. Click **Save**. Then open the **Products** tab and click **Sync Products** to test the saved connection and load the product list.
5. Click **Add Product** on a row, or tick several products and click **Add Products**.

== Frequently Asked Questions ==

= Where do I find the API Key? =

In the DZKOM dashboard: **Settings > Store > WordPress & External API**. The key is shown in full only once, when generated — copy it then. Your shop URL (e.g. `https://www.dzkom.com/s/23`) is the API Base URL.

= When exactly is an order sent, and what about payment? =

Orders are sent at checkout, when created — before payment is processed — with advance always 0. This suits cash-on-delivery stores. If you take online prepayment, DZKOM will still show the order as unpaid, so check payment in WooCommerce before fulfilling. Only checkout orders containing DZKOM-imported products are sent; manual orders and status changes are never sent.

= What happens when I import a product again? =

Re-import overwrites the product with current DZKOM data (name, slug, description, price, stock, categories, attributes, published status, visibility) and removes variations that no longer exist in DZKOM. Local edits to those fields are lost — treat DZKOM as the source of truth. Images are imported once and left alone on re-import.

= I removed a product from WooCommerce but it still says "Already Added". =

Click **Reset** on the Products tab. Reset unlinks all imported products so every row shows **Add Product** again; it deletes no WooCommerce products. Re-adding a product that still exists updates and re-links it.

= An order did not reach DZKOM. What happened? =

Check the order notes and the **Recent Log** (Settings tab). Common causes: connection not configured, DZKOM rejection (e.g. missing customer phone), or an unlinked/deleted line product blocking the send. Fix the cause, then click **Retry**. The Delivered badge appears only when DZKOM confirms success.

= What is removed when I uninstall the plugin? =

Settings (including the API key), the log, and private buying-price data are deleted. Imported products, orders and link data are kept, so uninstalling never deletes store content and a reinstall recognises already-imported products.

= Does changing an order's status send anything to DZKOM? =

No. Only checkout order creation (and manual Retry) sends data; there is no status sync.

== External Services ==

This plugin connects to **DZKOM** (https://www.dzkom.com), an external order-management/CRM service by **Creative Software** (https://creativesoftware.com.bd), only at the https shop API address and API key an administrator enters on **DZKOM Sync > Settings** (any public https host serving the API, e.g. a custom domain). Nothing is sent before that — entering them is the consent point.

When the connection is configured:

* **Product catalog requests** are sent to the configured shop API when an administrator opens or searches the Products tab, clicks **Sync Products**, or adds a product. They include the API key (authentication), the requested page, and any search terms. During import, product images are downloaded over https from the image URLs DZKOM returns (at most 10 per product).
* **Order requests** are sent when a customer checks out with DZKOM-imported products, or on **Retry**. They include the API key and: customer name, phone number, billing address (shipping as fallback), delivery area, DZKOM product IDs and quantities, variation size/colour in the notes, discount, advance (0), the WooCommerce order number as external order ID, a remark naming the payment method, the customer note, and source `woocommerce`. The customer email is not sent.

The DZKOM buying price, when provided, is stored only as private product meta, never displayed, and deleted on uninstall. A short local log (last 50 entries) is kept in wp-admin. No data is sent to the plugin author; there is no analytics or tracking. Mention DZKOM in your store privacy policy, since order details are shared with the shop you configure.

DZKOM website: https://www.dzkom.com
Creative Software website: https://creativesoftware.com.bd
Privacy Policy: https://amvines.blogspot.com/2026/12/zkom-smart-order-system-privacy-policy.html

== Screenshots ==

1. Connect your DZKOM shop — paste the shop URL and API key (shown masked after saving), then check the Recent Log.
2. Browse your DZKOM products with price, stock and type, and select products for bulk import or add them one by one.
3. Bulk import progress with a per-product checklist and an added/failed summary.
4. Every WooCommerce order shows its DZKOM delivery status in the orders list, with a Retry button if a send ever fails.
5. Imported products arrive as full WooCommerce products — description, image, price, stock and variations included.

== Changelog ==

= 1.1.6 =
* Order items now send variantId for variation lines (required by DZKOM for variant products; never sent for single products). Shop slug URLs (/s/my-shop) supported; numeric shop URLs still work. Re-import variable products once if an order reports a missing variant ID.

= 1.1.5 =
* API errors redacted (key/echoed customer details removed) before storage/display. Author site: creativesoftware.com.bd.

= 1.1.4 =
* Privacy Policy link updated. No behaviour change.

= 1.1.3 =
* Author: Creative Software; privacy-policy link added. No behaviour change.

= 1.1.2 =
* Documentation/asset refresh; screenshots retaken with demo data. No behaviour change.

= 1.1.1 =
* Renamed from "DZKOM WooCommerce Sync" to "Product and Order Sync for DZKOM" (new slug/text domain). No behaviour change; settings, API key, log, product links and order history are preserved.

= 1.1.0 =
* Security hardening: https-only Base URL, masked API key, capped/sanitized log, validated images.
* Large catalogs: search + paging import. Order integrity: never-partial sends, send lock, pre-send validation.

= 1.0.13 =
* Author information and external-service documentation updated for the plugin directory. No behaviour change.

== Upgrade Notice ==

= 1.1.6 =
Sends variantId for variations. If an order is blocked for a missing variant ID, re-import that variable product once, then Retry.

= 1.1.5 =
Error-message hardening; nothing to reconfigure.

= 1.1.4 =
Documentation update only; nothing to reconfigure.

= 1.1.3 =
Documentation update only; nothing to reconfigure.

= 1.1.2 =
Documentation refresh only. No settings or behaviour change; nothing to reconfigure.

= 1.1.1 =
Rename only. Settings, API key, product links and order history carry over — nothing to reconfigure.

= 1.1.0 =
Security and robustness update. If your saved API Base URL does not start with https://, update it in DZKOM Sync settings after upgrading — non-https URLs are no longer called. Re-import variable products once if your site language previously created translated Size/Color attribute names.
