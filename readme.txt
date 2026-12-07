=== Kishkin Stocker – Materials & Recipe Inventory for WooCommerce ===
Contributors: atlantdak
Tags: inventory, raw materials, bill of materials, recipe, stock management
Requires at least: 7.0
Tested up to: 7.1
Requires PHP: 8.1
WC requires at least: 11.0
WC tested up to: 11.3
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Track raw materials, define what each product is made of, and let WooCommerce stock update itself as orders use materials up.

== Description ==

https://www.youtube.com/watch?v=DmXksdF2H9s

Kishkin Stocker adds a materials-and-recipes stock layer to WooCommerce. Instead of tracking each product's own
quantity, you track the materials a product is made from (ingredients, parts, packaging) and let the plugin compute
how many units of the product can actually be made right now.

Guides, videos and add-ons: [stocker.kishkin.dev](https://stocker.kishkin.dev/).

**Materials** — name, optional unique SKU, unit (pieces, grams, kilograms, millilitres, litres, metres or a
custom unit), a low stock threshold, active/archived status and free-text notes.

**Recipes** — attach a list of materials and quantities per unit to a simple product or
to individual variations. Variations can inherit the parent product's recipe, extend it with extra
requirements, or override it entirely.

**Can make** — a product or variation with at least one requirement is, by default, counted from its materials.
Its WooCommerce stock quantity and stock status are computed automatically as the largest number of units that can
be built from current material availability, and the native WooCommerce stock fields become read-only for that
product. In the product panel you choose how its stock is counted: "WooCommerce stock" (Kishkin Stocker does not
manage the quantity), "Materials" (the quantity you can make from materials) or "Ready units + materials" (ready units plus
the quantity you can make). Choosing "WooCommerce stock" keeps the recipe but leaves the stock quantity to
WooCommerce.

**Order consumption** — placing, paying, cancelling, refunding or manually editing an order consumes or restores
material stock in lock-step with WooCommerce's own product-stock changes for that order.

**Checkout holds and cart validation** — while an order is awaiting payment, the materials it needs are held
alongside WooCommerce's own stock reservations, and the cart (classic checkout and the block-based Cart/Checkout
blocks) is validated as a whole so two customers cannot both check out with more of a shared material than is
actually available.

**Full stock history** — every stock change (adjustment, order consumption, restoration, import, reconciliation)
is recorded with its delta, the resulting stock level, a reason, the user or order responsible and an optional
note.

**Admin app** — a dashboard with key numbers and low/out-of-stock lists, a materials screen, an item detail view
with history and "where used", a combined history screen, and settings.

**Product edit panel** — a panel on the simple product and variation edit screens showing a live can-make
preview while you edit the recipe.

**CSV import and export** — bulk import and export materials and their recipes.

**Low/out-of-stock email** — an optional notification when a material crosses its low stock threshold or runs
out.

**Repair tools** — WP-CLI commands (`wp stocker reconcile <order>`, `wp stocker recalc [--all]`) and a
matching admin "Tools" screen to recompute consumption or can-make quantity after a data problem, without
guesswork.

= Video tutorials =

Step-by-step videos for every feature (materials, recipes, orders, history, overview, CSV import, settings):
[Kishkin Stocker video tutorials](https://www.youtube.com/playlist?list=PLHNgBOYhv7Ng) on YouTube.

= Credits =

The Add-ons screen uses two fonts shipped inside the plugin, both under the SIL Open Font License 1.1 (see
`assets/fonts/OFL.txt`): Lilita One by Juan Montoreano, and the Cyrillic ExtraBold subset of Rubik by The Rubik
Project Authors. No font is loaded from a remote server.

= Requirements =

* WordPress 7.0 or newer (tested up to 7.1).
* WooCommerce 11.0 or newer (tested up to 11.3).
* PHP 8.1 or newer.

== Installation ==

1. Upload the plugin to `/wp-content/plugins/kishkin-stocker`, or install it through the WordPress plugin
   directory/uploader.
2. Activate the plugin through the "Plugins" screen.
3. Open the plugin's new admin menu to add your first materials and, on a product's edit screen, attach a
   recipe so the product's stock is counted from its materials.

== Frequently Asked Questions ==

= What does Kishkin Stocker actually manage? =

Kishkin Stocker manages the stock of *materials* (such as ingredients, parts and packaging) that you attach to a
product or variation as a recipe. A product with at least one such requirement is counted from its materials by
default: the plugin takes over its WooCommerce stock quantity and stock status, computing them from material
availability. If you set a product's stock mode to "WooCommerce stock", the plugin keeps the recipe but does not
manage the quantity or stock status, and WooCommerce handles them as usual. Products with no recipe are left entirely to WooCommerce and
are unaffected by this plugin.

= Where is the source code of the compressed JavaScript and CSS? =

The compressed scripts and styles in the plugin's `build/` folder are generated from the uncompiled source in the
plugin's `client/` folder, which ships in the same zip. They are built with `@wordpress/scripts`: install
the pinned dependencies from the plugin's `package.json` with `npm install` and run `npm run build`; the build
configuration is the plugin's `webpack.config.js`.

= If a CSV import fails partway through, what happens to the rows that were already applied? =

Import of materials and recipes is not transactional across rows: rows are applied one at a time, and each
applied row is a real, saved change. If a later row fails, the import stops there — the rows already applied stay
applied, they are **not** rolled back. The import report reflects this honestly: its status is `failed` and it
reports how many rows were `applied` before the failure. Re-running the import after fixing the offending row(s)
is safe; already-applied rows that no longer differ from the CSV are simply skipped. This is a known limitation of
version 1.0.

= Is the WooCommerce "stock quantity" shown on a product counted from materials exact? =

It is a close approximation, refreshed automatically whenever anything that affects it changes (material levels,
recipe changes, order activity, reconciliation). WooCommerce's native `_stock` field, which Kishkin Stocker
writes for display and for third-party code that reads it, does not account for checkout holds — materials
currently reserved by orders awaiting payment. The two places that *do* account for holds, and are authoritative
for whether an order can actually go through, are the checkout hold mechanism (which reserves materials for an
order awaiting payment, alongside WooCommerce's own reservations, and releases them when the order is paid,
cancelled, completed or fails) and whole-cart validation (which checks a cart's combined requirements against real
availability at checkout time, for both classic checkout and the block-based Cart/Checkout). In short: trust the
displayed stock quantity for browsing and merchandising; trust the hold/cart-validation checks for whether a sale
can actually complete.

= Does trashing or permanently deleting a product restore or remove material stock? =

No, by design — Kishkin Stocker mirrors WooCommerce's own behaviour exactly. WooCommerce does not change a
product's stock quantity when the product is trashed, permanently deleted, or untrashed, so the plugin does not change any
material's quantity in those cases either: no material stock is restored, and none is deducted again. The
stock history for the order that originally consumed the stock is left untouched. If an order's consumption ever
needs re-checking (for example after restoring a product from trash and wanting to confirm everything reconciles),
use the reconciliation tool (`wp stocker reconcile <order>` or the matching admin "Tools" action).

= What is the difference between the "soft" and "strict" backorder policy? =

This setting controls how Kishkin Stocker's own out-of-stock computation interacts with a product's WooCommerce
"Allow backorders?" setting, for products counted from materials only.

* **Soft (default)** — a product's own backorder setting is respected exactly as WooCommerce would
  normally use it: if the product allows backorders, customers can keep ordering it once can-make quantity reaches
  zero, the same as any other WooCommerce product with backorders enabled.
* **Strict** — for products counted from materials, the plugin reports backorders as disabled everywhere WooCommerce reads
  the live setting (stock status, cart checks, reservations, the lookup table used for "hide out of stock"
  queries), regardless of what is actually saved on the product. The value you saved on the product is left
  untouched and is used again if you later switch the policy back to soft — strict only changes what WooCommerce
  sees while it is active, not your stored setting.

= What happens when I delete (uninstall) the plugin? Is my WooCommerce stock data affected? =

**WooCommerce's own product stock data is never touched by uninstalling Kishkin Stocker**, at any point. Only the
plugin's own data — its material tables, stock history, settings and the couple of product meta keys it
writes — can be removed, and only when you explicitly opt in.

Deleting the plugin through the ordinary "Delete" action in wp-admin's Plugins screen, by itself, removes nothing:
your materials, recipes and history all stay in the database, ready for the plugin to pick back up if it is
reinstalled. To have that data removed instead, **both** of the following must be true at the time of deletion:

* a server administrator has defined `STOCKER_REMOVE_ALL_DATA` as `true` in `wp-config.php` (a
  file-system-level permission, deliberately outside any WordPress user role), and
* the setting that deletes all of the plugin's data on uninstall is turned on in the plugin's own settings.

This double gate means a shop manager alone — who can turn the setting on but cannot edit `wp-config.php` — can
never trigger data deletion by themselves, and a server administrator who only sets the constant does not delete
anything on sites where the setting is left off. The plugin's own scheduled background tasks are always cancelled
on uninstall, independent of these gates.

= Are there add-ons? =

Yes. Kishkin Stocker is complete on its own; optional add-ons are separate plugins you install from a zip. They add Costs (what each product costs and how much margin is left), Purchasing (what to buy before a material runs out) and Production (make a batch and every material is counted). Details are on [stocker.kishkin.dev](https://stocker.kishkin.dev/). When one is installed, Settings > Modules marks it as active. The plugin never downloads or installs code by itself.

== Screenshots ==

1. Overview - stock counts, movement chart, materials that need restocking, products limited by materials and recent changes.
2. Materials - a sortable, filterable list of ingredients, parts and packaging with their units, stock and low-stock status.
3. Material details - edit a material, see its stock, the products that use it and its stock history.
4. Product edit panel - choose WooCommerce stock, Materials, or Ready units + materials, and see a live "Can make" number while you edit the recipe.
5. Settings - backorder policy, holds for unpaid orders, low-stock email alerts and data removal.

== Changelog ==

= 1.0.2 =
* New: the Add-ons screen is redesigned as part of Stocker: add-on cards with what each one adds, a bundle offer, details panels, and links to docs, support and the refund policy.
* New: licence status in the Add-ons header. Installed add-ons report their own licence ("Enter license key", "My account", "Bundle license"); Stocker itself never contacts a sales platform.
* New: add-on licence screens open inside the Stocker menu, with a way back to Stocker › Add-ons.
* New: one dismissible hint per add-on, only on the matching Stocker screen and only while that add-on is not installed. Dismissed hints stay hidden for that user.
* New: the brand display font (Lilita One, Rubik for Cyrillic) is bundled under the SIL Open Font License. No fonts load from external servers.
* Tweak: brand-style buttons on Stocker screens instead of the default WordPress blue.
* Tweak: "Delete all data" on uninstall also removes the dismissed-hint setting stored for each user.
* Dev: new `stocker_addon_license` filter, which add-ons use to report their licence state, and `stocker_addons_links` filter for site link paths.

= 1.0.1 =
* Fix: the Overview movement chart failed on SQLite databases (WordPress Playground and the Live Preview).

= 1.0.0 =
* Initial release.
* Materials (such as ingredients, parts and packaging) with SKU, unit, low stock threshold and notes.
* Recipes on simple products and variations, with inherit/extend/override modes for
  variations.
* Products counted from materials, with their stock quantity and status computed automatically.
* Order consumption that mirrors WooCommerce's own product-stock semantics, including trash/permanent-delete
  behaviour.
* Checkout holds and whole-cart validation, for both classic checkout and the block-based Cart/Checkout.
* Full stock history.
* Admin app: dashboard, materials, item details, history and settings.
* Product edit panel with a live can-make preview.
* REST API and WP-CLI repair tools (`wp stocker reconcile`, `wp stocker recalc`).
* CSV import and export of materials and recipes.
* Low/out-of-stock email notifications.
* HPOS and cart_checkout_blocks compatibility declarations, multisite-safe tables.
* The Overview shows the products that need restocking and the latest changes.
* The Overview reads their product totals from stock figures that are already stored on the products, so they stay fast on shops with many products.
* Saving a product's materials locks that product while it saves, so two simultaneous saves (the product editor, the REST API, a CSV import) cannot overwrite each other.
* An index on the stock history table, created automatically.
* Settings > Modules lists the optional add-ons and marks the installed ones as active.
* For developers: a versioned PHP API (`Stocker\Api`), a shared admin UI kit, and extension points for table columns, Overview cards, Settings tabs, material form fields, product edit panel sections and REST additional fields.

== Upgrade Notice ==

= 1.0.2 =
New Add-ons screen and licence status for Stocker add-ons. No data changes.

= 1.0.0 =
Initial release.
