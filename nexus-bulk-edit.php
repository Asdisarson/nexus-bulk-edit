<?php
/**
 * Plugin Name: Bulk Edit - Nexus
 * Plugin URI: https://github.com/Asdisarson/nexus-bulk-edit
 * Description: Fast bulk editor for WooCommerce products and variations.
 * Version: 1.0.1
 * Author: Egill Sæborg Ásdísarson
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires PHP: 8.2
 * Requires Plugins: woocommerce
 * WC requires at least: 8.2
 * WC tested up to: 11.3
 * Text Domain: nexus-bulk-edit
 */

defined( 'ABSPATH' ) || exit;

define( 'NBE_VERSION', '1.0.1' );
define( 'NBE_FILE', __FILE__ );
define( 'NBE_DIR', __DIR__ );

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'NexusBulkEdit\\';
		if ( ! str_starts_with( $class, $prefix ) ) {
			return;
		}
		$path = NBE_DIR . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $path ) ) {
			require $path;
		}
	}
);

// This plugin only reads and writes products, never orders, so it works the same with
// WooCommerce's High-Performance Order Storage switched on or off.
add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', NBE_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function (): void {
		if ( class_exists( 'WooCommerce' ) ) {
			NexusBulkEdit\Plugin::boot();
		}
	}
);
