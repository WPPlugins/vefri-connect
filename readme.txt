=== Vefri Connect ===
Contributors: vefri
Tags: woocommerce, returns, orders, integration, vefri
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect WooCommerce to Vefri — sync orders, customers, and return requests.

== Description ==

Vefri Connect links your WooCommerce store to the [Vefri](https://vefri.io) platform so you can:

* Push **orders** on create/update
* Push **customers** on create/update
* Collect **return requests** from My Account (and the WooCommerce admin returns screen) and sync status changes

A free Vefri account is required for cloud sync. On Connect, the plugin creates WooCommerce REST API keys (read/write), registers store webhooks, and performs a handshake with the Vefri API. Local return requests can still be created in WordPress when the API is temporarily unavailable; outbound sync resumes once the handshake succeeds.

This plugin does not artificially disable its built-in return tools behind a paid unlock. Cloud features run on Vefri’s service after you connect.

== Installation ==

1. Upload the `vefri-connect` folder to `/wp-content/plugins/` (archive root must contain `vefri-connect.php`), or install via Plugins → Add New → Upload Plugin.
2. Activate the plugin through the Plugins menu (WooCommerce must already be active).
3. Go to WooCommerce → Vefri Connect, enter your Vefri API URL if needed, then click Connect.
4. Complete any pairing steps shown in your Vefri dashboard.

== Frequently Asked Questions ==

= Does this require WooCommerce? =

Yes. The plugin will not activate without WooCommerce.

= Do I need a Vefri account? =

Yes, for order/customer/return sync to the Vefri dashboard. Sign up at https://vefri.io. Local return capture in WordPress still works without a live handshake; pushes to Vefri wait until the store is connected.

= What if the Vefri handshake endpoint is not ready? =

The plugin keeps local API keys and webhooks, marks status as local-only, and continues plugin-side pushes once the API is available.

= What data leaves my site? =

When you Connect and when sync runs, the plugin sends store metadata and commerce data to your configured Vefri API endpoint. See **External services** below.

== External services ==

This plugin connects to the **Vefri** cloud API so merchants can manage orders, customers, and returns in the Vefri dashboard.

* **Service:** Vefri
* **Default endpoint:** `https://api.vefri.io` (merchants may set a different API base URL in the plugin settings)
* **Website:** https://vefri.io
* **Terms of Service:** https://vefri.io/terms
* **Privacy Policy:** https://vefri.io/privacy

**When data is sent**

* On **Connect / handshake** — registers the store with Vefri
* On **Disconnect** — notifies Vefri that the store is unlinking (when reachable)
* On WooCommerce **order** and **customer** create/update (webhooks / hooks)
* When a **return request** is created or its status changes in WordPress
* When Vefri updates a return decision (approve/reject), the plugin may receive a narrowly scoped write-back over HTTPS that updates only plugin return rows (no WordPress user login)

**Data that may be transmitted**

* Store URL, site name, WordPress/WooCommerce/plugin versions
* Store admin email (used for account/store association)
* WooCommerce REST API consumer key and secret created for this integration (used for standard WooCommerce REST order/customer access)
* Webhook / write-back signing secret (used for inbound webhooks and return-status write-backs)
* Order, customer, and return request fields needed for sync (for example order IDs, line items, customer name/email/phone, return reason and status)

No analytics or advertising trackers are bundled in this plugin. Sync only runs after you explicitly Connect (or when already connected and WooCommerce events fire).

== Changelog ==

= 1.0.1 =
* Return write-backs authenticate with the shared webhook secret over HTTPS headers only (no WordPress user impersonation, no secrets in query strings).
* Enqueue My Account returns script via wp_enqueue_script; remove load_plugin_textdomain for directory hosting.
* Limit WooCommerce-missing admin notice to relevant screens.

= 1.0.0 =
* Initial release: connect/disconnect, order & customer push, built-in returns module.
* Documentation for external Vefri API services and privacy links.
