=== Kishkin Stocker – Raw Materials, Recipe Inventory & Shared Stock for WooCommerce ===
Contributors: atlantdak
Tags: raw materials, bill of materials, shared stock, ingredient inventory, recipe
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.1
WC requires at least: 11.0
WC tested up to: 11.4
Stable tag: 1.0.6
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Ingredient inventory and shared stock for WooCommerce. Use a recipe (bill of materials) to calculate product stock and deduct materials on orders.

== Description ==

https://www.youtube.com/watch?v=DmXksdF2H9s

Kishkin Stocker calculates each product's WooCommerce stock from a recipe: the raw materials one unit uses.

A lavender candle and a vanilla candle use the same soy wax and the same 7 oz jar. In Kishkin Stocker each candle gets a recipe: 0.18 kg wax, 12 ml fragrance oil, 1 jar, 1 wick, 1 label. Its WooCommerce stock becomes the number you can make from what is on your shelf. When WooCommerce reduces stock for an order, the wax and jars go down too, and every candle that uses them is recounted.

It is built for shops that make, pack or assemble what they sell: candles, soap and cosmetics, food and drink blends, gift boxes and kits. You track raw materials (ingredients, parts, packaging) instead of finished products. A recipe is the bill of materials for one unit. Many products can share one material, and one product can use many materials.

To try it without installing, [open the demo in WordPress Playground](https://playground.wordpress.net/?blueprint-url=https://wordpress.org/plugins/wp-json/plugins/v1/plugin/kishkin-stocker/blueprint.json): a candle and body care shop with materials, recipes, orders and its storefront.

= What the free plugin does =

* **Materials** such as ingredients, components and packaging, in pieces, grams, kilograms, millilitres, litres, metres or your own unit, with up to four decimal places and a low stock threshold.
* **Recipes** on simple products and variations. A variation can use the parent's recipe, add to it, or replace it.
* **Stock from materials.** Per product, choose WooCommerce stock as usual, stock counted from materials, or ready units on the shelf plus what you can make. Orders use ready units first.
* **Orders.** When WooCommerce reduces or restores stock for an order (placing, paying, cancelling, editing, refunding with restock), Stocker deducts or restores the materials too.
* **Checkout checks.** The whole cart is checked against available materials, in classic and block checkout. With holds turned on, unpaid orders hold the materials they need.
* **Where used.** Each material lists the products that use it and how many of each you can make.
* **Stock history** for every change: amount, new level, reason, and the user or order behind it.
* **Copy and apply recipes** to other products, one at a time or as a bulk action.
* **Make units.** Record finished units made from materials, for products that count ready units.
* **CSV import and export** of materials and recipes.
* **Email alerts** when a material runs low or runs out.
* **Repair tools** in wp-admin and WP-CLI (`wp stocker reconcile`, `wp stocker recalc`) to recount stock after a data problem.

Works with HPOS and the block-based Cart and Checkout. Products without a recipe stay fully under WooCommerce.

= Add-ons =

Optional paid add-ons are separate plugins: Costs (what each product costs to make and the margin left), Purchasing (what to buy before a material runs out) and Production (production batches with a preview and a batch history). The free plugin does everything listed above without them. Details are on [stocker.kishkin.dev](https://stocker.kishkin.dev/add-ons/).

= Guides and videos =

* [Step-by-step guides](https://stocker.kishkin.dev/learn/) for materials, recipes, orders, history, CSV import and settings.
* [Video tutorials](https://www.youtube.com/playlist?list=PLHNgBOYhv7Ng) on YouTube.

= Credits =

The Add-ons screen uses two fonts shipped inside the plugin under the SIL Open Font License 1.1 (see `assets/fonts/OFL.txt`): Lilita One by Juan Montoreano, and the Cyrillic ExtraBold subset of Rubik by The Rubik Project Authors. No font is loaded from a remote server.

== Installation ==

1. Install the plugin from Plugins → Add New, or upload it to `/wp-content/plugins/kishkin-stocker`.
2. Activate it. WooCommerce 11.0 or newer with stock management turned on is required.
3. Go to Stocker → Materials and add what you have in stock.
4. Open a product, go to the Stocker recipe tab and add the materials one unit uses.

== Frequently Asked Questions ==

= Can several products share one material? =

Yes. Add the material to each product's recipe. An order for one product lowers the material, and every product that uses it is recounted. This covers the usual shared stock cases: one jar for many scents, a 6-pack that uses six wicks, or 250 g and 1 kg bags filled from one 10 kg sack.

= Can I set stock by attribute, for example every Large variation? =

Not as a rule. Recipes are set per product or variation, and variations can use the parent's recipe. To give many products the same recipe, use "Copy recipe from another product" on the product, or the "Apply recipe from…" bulk action in the products list.

= Does it work with variable products? =

Yes. Each variation can use the parent's recipe, add materials to it (for example a bigger jar), or have a recipe of its own.

= I keep some finished items on the shelf. Can I count both? =

Yes. Choose "Ready units + materials" for the product. Its stock is the ready units plus what you can make, and orders take ready units first.

= Does it stop overselling? =

It limits a product's stock to what its materials allow. At checkout it adds up what the whole cart needs, so two products that share a material cannot together need more than there is. For orders placed at the same time, turn on holds: while an order waits for payment, its materials are held for as long as WooCommerce holds stock. As in WooCommerce, the stock number shown on the product does not subtract held materials, and a product that allows backorders skips these checks. The strict backorder policy in Settings turns backorders off for products counted from materials.

= What happens to materials when an order is cancelled or refunded? =

They follow WooCommerce's product stock. When WooCommerce restores stock on a cancellation, or on a refund with restock, the materials come back. For a product set to Ready units + materials, restocked items come back as ready units. A product set to WooCommerce stock does not use its recipe for orders.

= Is the free plugin limited? =

No license key or paid upgrade is needed for anything listed in the description. The add-ons are separate plugins that add costs, purchasing and production.

= What happens when I delete the plugin? =

Deleting it keeps your data by default: materials, recipes and history stay in the database. Only the plugin's scheduled tasks are removed. Data is removed only when both are set: `STOCKER_REMOVE_ALL_DATA` defined as `true` in `wp-config.php`, and the delete-all-data setting turned on in Stocker. WooCommerce's own product stock is never changed by uninstalling.

= If a CSV import fails partway, are the applied rows rolled back? =

The whole file is checked first, and nothing is saved if a row is invalid. If saving fails partway, rows saved before the failure stay saved and the report shows how many. Run the import again after fixing the problem: rows that already match are skipped.

= Does trashing a product restore its materials? =

No. WooCommerce does not change stock when a product is trashed or deleted, and Stocker does the same. Past orders keep their history.

= Where is the source code of the compressed JavaScript and CSS? =

The files in `build/` are generated from the source in `client/`, which ships in the same zip. Run `npm install` and `npm run build` with the plugin's `package.json` and `webpack.config.js` (`@wordpress/scripts`).

== Screenshots ==

1. Recipe tab on a product: materials per unit, stock counting mode, and how many you can make with the material that limits it.
2. One shared material used by six products: stock on hand, held for orders, each product's can-make number and the history of order deductions.
3. Overview: stock counts, movement chart, materials to restock and products limited by materials.
4. Materials list with units, stock and low stock status.
5. Settings: backorder policy, holds for unpaid orders, low stock emails and data removal.

== Changelog ==

= 1.0.6 =
* New: “Reconcile an order” (Settings → Tools, or `wp stocker reconcile`) puts back materials that 1.0.4 and older took twice when an order was refunded on WooCommerce 11.4. Run it for each order you refunded there. Skip orders whose materials you already corrected by hand.
* Tweak: tested from WordPress 7.0 with WooCommerce 11.0 up to WordPress 7.2 with WooCommerce 11.4.

= 1.0.5 =
* Fix: with WooCommerce 11.4, refunding an order took its materials out of stock a second time.
* Tweak: tested with WordPress 7.2 and WooCommerce 11.4.

= 1.0.4 =
* Fix: on the Overview, long translations no longer overlap: column headers, status labels and the "low at" line stay inside their column and the card.
* Fix: in Materials, Stock history and a material's history, status labels and dates are no longer cut off in long languages.
* Fix: on phones, the Materials list no longer overlaps: the checkbox stays clear of the name, row actions wrap inside the name cell, and long quantities take two lines.

= 1.0.3 =
* Tweak: Add-ons screen buttons keep their shape and pressed edge on hover, click and keyboard focus.
* Tweak: the In and Out toggles on the Overview chart look like WordPress checkboxes.

= 1.0.2 =
* New: redesigned Add-ons screen with add-on cards, a bundle offer, and links to docs, support and the refund policy.
* New: licence status of installed add-ons in the Add-ons header. Stocker itself never contacts a sales platform.
* New: add-on licence screens open inside the Stocker menu.
* New: one dismissible hint per add-on, only on the matching Stocker screen while that add-on is not installed.
* New: the brand display font is bundled under the SIL Open Font License. No fonts load from external servers.
* Tweak: brand-style buttons on Stocker screens.
* Tweak: "Delete all data" on uninstall also removes each user's dismissed hints.
* Dev: new `stocker_addon_license` and `stocker_addons_links` filters.

= 1.0.1 =
* Fix: the Overview movement chart failed on SQLite databases (WordPress Playground and the Live Preview).

= 1.0.0 =
* Initial release: materials, recipes on products and variations, stock counted from materials, order deduction and restore, checkout holds and whole-cart validation, stock history, CSV import and export, low stock emails, REST API, WP-CLI repair tools, HPOS and block checkout support.

== Upgrade Notice ==

= 1.0.6 =
Important on WooCommerce 11.4: refunds no longer take materials twice, and “Reconcile an order” puts back what was taken. Works with WordPress 7.2.

= 1.0.5 =
Important on WooCommerce 11.4: refunds no longer take materials out of stock twice. Tested with WordPress 7.2.

= 1.0.4 =
Layout fixes for translated screens and phones. No data changes.

= 1.0.3 =
Small visual fixes on the Add-ons screen and the Overview chart. No data changes.

= 1.0.2 =
New Add-ons screen and licence status for Stocker add-ons. No data changes.
