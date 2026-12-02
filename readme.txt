=== LeoCore Connector for WooCommerce ===
Contributors: souqekamil
Tags: woocommerce, stock, inventory, sync, excel
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.20
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Keep WooCommerce stock and prices in step with the Excel or CSV export of your stock system, with preview, history and one-click undo.

== Description ==

LeoCore Connector is the store side of **LeoCore Sync**, an app for Windows and Mac that reads the stock file your stock or accounting system exports (Excel or CSV) and updates your WooCommerce store from it.

The app shows every change before it goes live. This plugin receives only the changes you approved, applies them in the background, records each one, and can undo any run.

**What the plugin does**

* **Pairing without API keys.** Create a one-time pairing code under WooCommerce → LeoCore Connector and enter it in the app. No WooCommerce API keys or passwords change hands.
* **Signed requests only.** Each paired device has its own key. The store accepts a request only when it is signed by a device you paired, and each request can be used once.
* **Safe updates.** Stock, prices, sale prices and the other fields you map are checked against what the app saw when you previewed. A product someone has edited on the site since is skipped, not overwritten.
* **New products as drafts.** New items from your file can be created as draft products for you to finish and publish.
* **History and undo.** Every run is recorded with the value before and after each change. Undo puts the old values back and skips products edited since.
* **SEO fields.** With Yoast SEO or Rank Math active, the app can fill in empty meta descriptions (from the product's own description) and focus keyphrases (the product name). What is already written is never changed, and it can be undone.
* **Never deletes products.** Products that are no longer in your file are reported in the app, never deleted.
* **Background processing.** Large runs are applied in small batches with WooCommerce's Action Scheduler, so they never time out.
* **Manage devices.** See every paired device and when it was last seen, and remove any of them. A removed device can no longer change the store.

Works with HPOS (custom order tables) and the cart and checkout blocks.

**LeoCore Sync, the app**

The plugin does nothing on its own: it needs LeoCore Sync on a Windows PC or a Mac. The app is free for one store with up to 300 products; larger stores and more stores need a paid edition. Get it at [leocore.app/sync](https://leocore.app/sync/).

== Installation ==

1. Install and activate **WooCommerce** (8.0 or later).
2. Install this plugin from Plugins → Add New, or upload the zip, and activate it.
3. Go to **WooCommerce → LeoCore Connector** and click **Create pairing code**.
4. In LeoCore Sync, enter your store's address (starting with https://) and the code. The code works once and expires after 10 minutes.
5. Map the columns of your stock file in the app, preview the changes, and publish.

The store needs an https address. Step-by-step help is at [leocore.app/sync/support](https://leocore.app/sync/support/).

== External services ==

This plugin does not contact any outside service by itself.

The LeoCore Sync app, on your own computer, connects to this plugin's REST API on your store (under `/wp-json/leocore/v1/`). It does this only when you sync or when an automatic sync you set up runs, and only from devices you paired.

* **Sent to your store by the app:** the changes you approved (product codes, stock, prices and the other fields you mapped), product pictures you chose to upload, and the device's name when it is paired.
* **Sent by your store to the app:** your product catalogue (ids, names, codes, barcodes, stock, prices, categories, attributes and picture ids) so the app can compare it with your file, and, if you turn on the online-orders adjustment, the quantities in recent orders. Order lines carry product quantities only: never customer names, addresses, emails or phone numbers.

All of this travels directly between your computer and your store. It is not sent to LeoCore or to anyone else. Cost prices and columns you did not map never leave your computer.

LeoCore Sync is made by Souq E Kamil Trading and Solutions WLL. Privacy policy: [leocore.app/sync/privacy](https://leocore.app/sync/privacy/).

== Frequently Asked Questions ==

= Do I need the LeoCore Sync app? =

Yes. The plugin is the secure receiving end; the app reads your stock file and decides what to change. It is free for one store with up to 300 products.

= Will it delete products? =

No. Products that are no longer in your file are reported in the app, never deleted.

= Can I undo a sync? =

Yes, from History in the app. Undo puts back the old values. Products someone has edited on the site since the sync are skipped, so later work is never overwritten. Runs are kept for 180 days by default; you can change that under WooCommerce → LeoCore Connector.

= Can two computers sync the same store? =

Yes. Pair each one separately. Only one sync runs on a store at a time: if another computer is in the middle of one, the app tells you to try again when it has finished.

= What happens to my data when I delete the plugin? =

Paired devices are always revoked, so installing the plugin again never lets old devices back in. History, links and settings are removed only if you tick "Delete all LeoCore data" under WooCommerce → LeoCore Connector before deleting the plugin.

= Why does pairing need https? =

The pairing code and the device's key are exchanged when you pair. Over plain http anyone on the network could read them. Local test sites are the exception.

== Screenshots ==

1. Pair a device with a one-time code, and see the paired devices.
2. Recent runs, the store's status checks and the settings.

== Changelog ==

= 1.0.20 =
* The LeoCore Sync logo on the plugin's page (WooCommerce → LeoCore Connector).

= 1.0.19 =
* Works with Yoast SEO and Rank Math: the app can fill in empty meta descriptions and focus keyphrases (written only while still empty; undoable). The SEO check reports which SEO plugin is active and which products have none.

= 1.0.18 =
* The plugin's database tables are now named wp_leocore_connector_* (they were wp_lcs_*). Existing tables, with their run history, links and paired devices, are renamed automatically on update.
* Every database query passes table names and values as placeholders.

= 1.0.17 =
* Paired devices shows the version of LeoCore Sync each device uses now, not the one it was paired with.
* Pictures LeoCore Sync puts on a product get the product's name as alt text, where they have none.
* For the app's SEO check: description lengths, pictures without alt text and product web addresses (read-only).
* The app can give pictures already on products their product's name as alt text, where they have none (undoable).

= 1.0.16 =
* Prepared for WordPress.org: the plugin's tables are named the way WordPress names its own, and a readme.
* Recent runs counts items as applied, skipped or failed; the reasons are in the app's History.
* Tested with WooCommerce 11.3.

= 1.0.15 =
* Dashboard → Updates → Check again finds a new release with one click.

= 1.0.14 =
* An open run's status names the products being applied right now, so the app can show what is taking long.

= 1.0.13 =
* A product left half-way by a stopped background worker is checked again after 2 minutes and finished or retried once, so runs no longer wait 10 minutes.

= 1.0.11 =
* Stricter limits on pairing-code attempts per address.
* A run sent by a device that was removed meanwhile stops.
