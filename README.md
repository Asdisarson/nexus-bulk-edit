# Bulk Edit - Nexus

A fast bulk editor for WooCommerce products and variations.

- Filter products with nested "all / any" rules, then edit cells one at a time or change every checked row at once.
- Nothing is written to the shop until you click **Save Changes**; undo, redo and discard work until then.
- Saved filters, views (which columns show), CSV export, up-sells and cross-sells, and columns for Yoast SEO and YITH Barcodes when those plugins are active.
- Built for large catalogues: the search returns only IDs, rows load as you scroll with only the columns on screen, and each product is saved once through WooCommerce's own save.
- Works with High-Performance Order Storage (it only touches products).

## Requirements

WordPress with WooCommerce 8.2 or later, PHP 8.2 or later.

## Install

Copy `nexus-bulk-edit.php`, `src/` and `assets/` into `wp-content/plugins/nexus-bulk-edit/` and activate the plugin. The editor appears as **Bulk Edit** in the admin menu, below Posts. `tests/` is for development and should not be copied to a live site.

If the site used PW WooCommerce Bulk Edit before, its saved filters, views and settings are copied the first time the page is opened. The old records are left as they are.

## Development

Tests run inside a WordPress site with WP-CLI: `tests/run.sh`. They create and delete throwaway products, so run them on a development copy only.

## Credits and licence

By Egill Sæborg Ásdísarson. Licensed under GPL-2.0-or-later. Icons: Font Awesome 4.6.3 by Dave Gandy (font SIL OFL 1.1, CSS MIT), in `assets/vendor/font-awesome`.
