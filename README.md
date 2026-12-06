# Kishkin Stocker – Materials & Recipe Inventory for WooCommerce

[Kishkin Stocker](https://stocker.kishkin.dev/) tracks the materials your WooCommerce products are made from: ingredients,
parts and packaging. Give each product a recipe (bill of materials), and its stock is counted from the materials on hand
and deducted automatically when orders come in.

**Website:** [stocker.kishkin.dev](https://stocker.kishkin.dev/) · **Download:** [WordPress.org](https://wordpress.org/plugins/kishkin-stocker/) · **Guides:** [Learn](https://stocker.kishkin.dev/learn/) · **Help:** [Support](https://stocker.kishkin.dev/support/)

## Features

- Materials with SKU, unit, low stock threshold and notes.
- Recipes on simple products and variations (inherit, extend or override per variation).
- Product stock computed from materials; order consumption that follows WooCommerce's own stock rules.
- Checkout holds and whole-cart validation for classic and block Cart/Checkout.
- Full stock history, CSV import/export, low/out-of-stock emails, REST API and WP-CLI tools.

See the [feature tour](https://stocker.kishkin.dev/#tour) and [how it works](https://stocker.kishkin.dev/#how).

## Getting started

1. Install from [WordPress.org](https://wordpress.org/plugins/kishkin-stocker/) or download a zip from
   [Releases](https://github.com/atlantdak/kishkin-stocker/releases).
2. [Add materials, units and thresholds](https://stocker.kishkin.dev/add-materials-units-thresholds-stock/).
3. [Add your first recipe](https://stocker.kishkin.dev/add-materials-and-your-first-recipe/), then
   [build recipes with variations](https://stocker.kishkin.dev/build-a-product-recipe-with-variations/).

## Add-ons

Costs, Purchasing and Production extend the free plugin: see [Kishkin Stocker add-ons and pricing](https://stocker.kishkin.dev/#addons).

## About this repository

This is the **public release mirror** of the plugin. Each commit here is exactly the code published to the
WordPress.org SVN for that version (one commit and one tag per release). The JavaScript in `build/` is compiled from
the readable sources in `client/` with `webpack.config.js`.

Day-to-day development happens in a separate repository, so:

- **Bug reports and feature requests** are welcome in [Issues](https://github.com/atlantdak/kishkin-stocker/issues),
  on the [support page](https://stocker.kishkin.dev/support/?topic=bug) or the
  [WordPress.org forum](https://wordpress.org/support/plugin/kishkin-stocker/).
- **Pull requests** are read and appreciated, but are not merged here directly: a useful change is re-applied upstream
  and ships in the next release, with credit.

## Requirements

WordPress 7.0+, WooCommerce 11.0+, PHP 8.1+.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
