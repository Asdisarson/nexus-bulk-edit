<?php
namespace NexusBulkEdit;

use NexusBulkEdit\Columns\Attributes;
use NexusBulkEdit\Export\Csv;
use NexusBulkEdit\Rest\Controller;
use NexusBulkEdit\Storage\Store;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	public const PAGE = 'nexus-bulk-edit';

	public static function boot(): void {
		Integrations\Yoast::register();
		Integrations\YithBarcodes::register();

		add_action( 'init', array( Store::class, 'register' ) );
		add_action( 'rest_api_init', array( Controller::class, 'register' ) );
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_menu', array( self::class, 'products_menu' ), 999 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'admin_post_nbe_export', array( Csv::class, 'handle' ) );
		// Other plugins' banners (upgrade offers and the like) would push the editor down the page.
		add_action(
			'in_admin_header',
			static function (): void {
				$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
				if ( $screen && str_ends_with( (string) $screen->id, '_page_' . self::PAGE ) ) {
					remove_all_actions( 'admin_notices' );
					remove_all_actions( 'all_admin_notices' );
				}
			},
			PHP_INT_MAX
		);

		// The custom-attribute list is cached; any product save may have changed it.
		foreach ( array( 'woocommerce_new_product', 'woocommerce_update_product', 'woocommerce_attribute_added', 'woocommerce_attribute_updated', 'woocommerce_attribute_deleted' ) as $hook ) {
			add_action( $hook, array( self::class, 'forget_attributes' ) );
		}
		foreach ( array( 'created_term', 'edited_term', 'delete_term' ) as $hook ) {
			add_action( $hook, array( self::class, 'forget_options' ), 10, 3 );
		}
		foreach ( array( 'woocommerce_attribute_added', 'woocommerce_attribute_updated', 'woocommerce_attribute_deleted', 'woocommerce_tax_classes_updated', 'activated_plugin', 'deactivated_plugin' ) as $hook ) {
			add_action( $hook, array( Columns\Options::class, 'flush' ), 10, 0 );
		}
	}

	/** Whether the current user may use the editor at all. */
	public static function allowed(): bool {
		if ( ! current_user_can( self::capability() ) ) {
			return false;
		}
		// The grid searches, counts and sorts the whole catalogue, so it is only for people who may
		// read and edit all of it: other people's products and private ones included.
		foreach ( array( 'edit_products', 'edit_others_products', 'edit_private_products', 'read_private_products' ) as $needed ) {
			if ( ! current_user_can( $needed ) ) {
				return false;
			}
		}
		return true;
	}

	public static function capability(): string {
		$capability = (string) apply_filters( 'nbe_capability', Store::settings()['capability'] );
		// A filter cannot open the editor to everyone either.
		return in_array( $capability, Store::CAPABILITIES, true ) ? $capability : 'manage_woocommerce';
	}

	public static function forget_attributes(): void {
		// The editor's own saves refresh the list once, at the end of the request.
		if ( Save\Saver::$running ) {
			return;
		}
		// A storefront order also "updates" products (stock), but never their attributes.
		if ( ! is_admin() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		delete_transient( 'nbe_custom_attributes' );
		// The choice lists hold the custom attributes' values, so they go with it.
		Columns\Options::flush();
	}

	/** The cached choice lists are built from terms, so any term change drops them. */
	public static function forget_options( $term_id = 0, $tt_id = 0, string $taxonomy = '' ): void {
		if ( '' === $taxonomy || in_array( $taxonomy, array( 'product_cat', 'product_tag', 'product_brand', 'product_shipping_class' ), true ) || str_starts_with( $taxonomy, 'pa_' ) ) {
			Columns\Options::flush();
		}
	}

	public static function menu(): void {
		if ( ! self::allowed() ) {
			return; // no menu item for someone the editor would refuse anyway
		}
		// Its own item directly below Posts (Posts sits at position 5).
		add_menu_page(
			__( 'Bulk Edit - Nexus', 'nexus-bulk-edit' ), // page and browser-tab title
			__( 'Bulk Edit', 'nexus-bulk-edit' ),         // label in the admin menu
			self::capability(),
			self::PAGE,
			static function (): void {
				echo '<div class="wrap nbe-wrap"><div class="nbe-title-container"><span class="nbe-title">' . esc_html__( 'Bulk Edit - Nexus', 'nexus-bulk-edit' ) . '</span> <span class="nbe-version">v' . esc_html( NBE_VERSION ) . '</span></div><hr class="wp-header-end"><div id="nbe-app"></div></div>';
			},
			'dashicons-editor-table',
			5.5
		);
	}

	/**
	 * A second way in, under Products. It is a link to the same page, placed just above
	 * the old bulk editor's entry when that plugin is still installed.
	 */
	public static function products_menu(): void {
		global $submenu;
		if ( ! self::allowed() ) {
			return;
		}
		$parent = 'edit.php?post_type=product';
		$target = 'admin.php?page=' . self::PAGE;
		add_submenu_page( $parent, __( 'Bulk Edit - Nexus', 'nexus-bulk-edit' ), __( 'Bulk Edit', 'nexus-bulk-edit' ), self::capability(), $target );
		if ( empty( $submenu[ $parent ] ) || ! is_array( $submenu[ $parent ] ) ) {
			return;
		}
		$items = array_values( $submenu[ $parent ] );
		$mine  = null;
		$old   = null;
		foreach ( $items as $index => $item ) {
			if ( ( $item[2] ?? '' ) === $target ) {
				$mine = $index;
			} elseif ( ( $item[2] ?? '' ) === 'wc-pw-bulk-edit' ) {
				$old = $index;
			}
		}
		if ( null !== $mine && null !== $old && $mine > $old ) {
			$entry = $items[ $mine ];
			unset( $items[ $mine ] );
			array_splice( $items, $old, 0, array( $entry ) );
			$submenu[ $parent ] = array_values( $items );
		}
	}

	public static function assets( string $hook ): void {
		if ( ! str_ends_with( $hook, '_page_' . self::PAGE ) || ! self::allowed() ) {
			return;
		}
		Import\LegacyImport::maybe_auto();
		wp_enqueue_media();
		wp_enqueue_script( 'heartbeat' );
		$base = plugin_dir_url( NBE_FILE ) . 'assets/';
		$ver  = static fn( string $file ) => (string) @filemtime( NBE_DIR . '/assets/' . $file ) ?: NBE_VERSION;
		wp_enqueue_style( 'nbe-font-awesome', $base . 'vendor/font-awesome/css/font-awesome.min.css', array(), '4.6.3' );
		wp_enqueue_style( 'nbe', $base . 'css/app.css', array( 'nbe-font-awesome' ), $ver( 'css/app.css' ) );
		$previous = array();
		foreach ( array( 'core', 'pickers', 'filters', 'grid', 'editors', 'app' ) as $name ) {
			wp_enqueue_script( 'nbe-' . $name, $base . "js/{$name}.js", $previous, $ver( "js/{$name}.js" ), true );
			$previous = array( 'nbe-' . $name );
		}
		$boot = Controller::schema() + array(
			'rest'        => esc_url_raw( rest_url( Controller::NS ) ),
			'nonce'       => wp_create_nonce( 'wp_rest' ),
			'ajaxUrl'     => esc_url_raw( admin_url( 'admin-ajax.php' ) ),
			'exportUrl'   => esc_url_raw( admin_url( 'admin-post.php' ) ),
			'exportNonce' => wp_create_nonce( 'nbe_export' ),
			'placeholder' => wc_placeholder_img_src( 'thumbnail' ),
		);
		wp_add_inline_script( 'nbe-core', 'window.NBE_BOOT = ' . wp_json_encode( $boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );
	}
}
