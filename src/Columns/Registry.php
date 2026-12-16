<?php
namespace NexusBulkEdit\Columns;

defined( 'ABSPATH' ) || exit;

/**
 * The single list of grid columns. Search, row loading, saving and export all
 * read field names from here, so nothing outside this list ever reaches SQL.
 *
 * Column shape:
 *   key       unique id used by the browser and the REST routes
 *   label     header text
 *   type      text|textarea|number|currency|date|datetime|checkbox|select|multiselect|image|images
 *   src       post|meta|tax|special   where the value lives
 *   ref       posts column, meta key, taxonomy, or attribute name
 *   scope     both|parent|variation|parent_variation   which rows may edit it
 *   options   name of the option set for select and multiselect
 *   sortable, standard (in the "Standard columns" view), readonly, filterable
 */
final class Registry {

	/** @var array<string,array<string,mixed>>|null */
	private static ?array $columns = null;

	/** @return array<string,array<string,mixed>> keyed by column key, in display order */
	public static function all(): array {
		if ( null === self::$columns ) {
			self::$columns = self::build();
		}
		return self::$columns;
	}

	public static function get( string $key ): ?array {
		return self::all()[ $key ] ?? null;
	}

	public static function reset(): void {
		self::$columns = null;
	}

	/** Product type slugs whose children are variations. */
	public static function variable_types(): array {
		$types = array( 'variable', 'variable-subscription' );
		// PW Gift Cards only announces its type inside wp-admin; this editor talks to the server
		// through the REST API, where that hook is not attached, so the type is added here.
		if ( defined( 'PWGC_PRODUCT_TYPE_SLUG' ) ) {
			$types[] = PWGC_PRODUCT_TYPE_SLUG;
		}
		// The old plugin's filter name is honoured so PW Gift Cards keeps registering its type.
		$types = (array) apply_filters( 'pwbe_variable_product_types', $types, null ); // PW Gift Cards' callback takes two arguments
		$types = (array) apply_filters( 'nbe_variable_product_types', $types );
		return array_values( array_unique( array_map( 'sanitize_key', $types ) ) );
	}

	private static function col( string $key, string $label, string $type, string $src, string $ref, array $extra = array() ): array {
		return array_merge(
			array(
				'key'        => $key,
				'label'      => $label,
				'type'       => $type,
				'src'        => $src,
				'ref'        => $ref,
				'scope'      => 'both',
				'options'    => null,
				'sortable'   => 'tax' !== $src,
				'standard'   => false,
				'readonly'   => false,
				'filterable' => true,
			),
			$extra
		);
	}

	private static function build(): array {
		$c    = array();
		$add  = static function ( array $col ) use ( &$c ): void {
			$c[ $col['key'] ] = $col;
		};
		$std  = array( 'standard' => true );
		$par  = array( 'scope' => 'parent' );
		$pv   = array( 'scope' => 'parent_variation' );
		$nos  = array( 'sortable' => false );
		$nof  = array( 'filterable' => false );

		$add( self::col( 'image', __( 'Image', 'nexus-bulk-edit' ), 'image', 'meta', '_thumbnail_id', $std + $nos ) );
		$add( self::col( 'gallery', __( 'Product gallery', 'nexus-bulk-edit' ), 'images', 'meta', '_product_image_gallery', $par + $nos + $nof ) );
		$add( self::col( 'name', __( 'Product name', 'nexus-bulk-edit' ), 'text', 'post', 'post_title', $par + $std ) );
		$add( self::col( 'type', __( 'Type', 'nexus-bulk-edit' ), 'select', 'special', 'product_type', $par + array( 'options' => 'product_types' ) ) );
		$add( self::col( 'status', __( 'Status', 'nexus-bulk-edit' ), 'select', 'post', 'post_status', array( 'options' => 'statuses' ) ) );
		$add( self::col( 'regular_price', __( 'Regular price', 'nexus-bulk-edit' ), 'currency', 'meta', '_regular_price', $pv + $std ) );
		$add( self::col( 'sale_price', __( 'Sale price', 'nexus-bulk-edit' ), 'currency', 'meta', '_sale_price', $pv + $std ) );
		$add( self::col( 'sale_from', __( 'Sale start date', 'nexus-bulk-edit' ), 'date', 'meta', '_sale_price_dates_from', $pv + $std + $nof ) );
		$add( self::col( 'sale_to', __( 'Sale end date', 'nexus-bulk-edit' ), 'date', 'meta', '_sale_price_dates_to', $pv + $std + $nof ) );
		$add( self::col( 'description', __( 'Product description', 'nexus-bulk-edit' ), 'textarea', 'post', 'post_content', $par + $std ) );
		$add( self::col( 'short_description', __( 'Short description', 'nexus-bulk-edit' ), 'textarea', 'post', 'post_excerpt', $par ) );
		$add( self::col( 'variation_description', __( 'Variation description', 'nexus-bulk-edit' ), 'textarea', 'meta', '_variation_description', array( 'scope' => 'variation' ) + $std ) );
		$add( self::col( 'sku', __( 'SKU', 'nexus-bulk-edit' ), 'text', 'meta', '_sku' ) );
		$add( self::col( 'categories', __( 'Categories', 'nexus-bulk-edit' ), 'multiselect', 'tax', 'product_cat', $par + $std + array( 'options' => 'tax:product_cat' ) ) );
		$add( self::col( 'tags', __( 'Tags', 'nexus-bulk-edit' ), 'multiselect', 'tax', 'product_tag', $par + $std + array( 'options' => 'tax:product_tag' ) ) );

		// Grouped the way the old editor listed them: all values, then all variation choices, defaults, visibility.
		$attributes = Attributes::all();
		foreach ( $attributes as $name => $attr ) {
			/* translators: %s: attribute name */
			$add( self::col( 'attr:' . $name, sprintf( __( '%s attributes', 'nexus-bulk-edit' ), $attr['label'] ), 'multiselect', 'special', $name, $par + $nos + array( 'options' => 'attr:' . $name, 'attr' => 'values' ) ) );
		}
		foreach ( $attributes as $name => $attr ) {
			/* translators: %s: attribute name */
			$add( self::col( 'var_attr:' . $name, sprintf( __( 'Variation %s', 'nexus-bulk-edit' ), $attr['label'] ), 'select', 'meta', 'attribute_' . $name, array( 'scope' => 'variation', 'options' => 'attr:' . $name, 'attr' => 'variation' ) + $nof ) );
		}
		foreach ( $attributes as $name => $attr ) {
			/* translators: %s: attribute name */
			$add( self::col( 'def_attr:' . $name, sprintf( __( 'Default %s', 'nexus-bulk-edit' ), $attr['label'] ), 'select', 'special', $name, $par + $nos + $nof + array( 'options' => 'attr:' . $name, 'attr' => 'default' ) ) );
		}
		foreach ( $attributes as $name => $attr ) {
			/* translators: %s: attribute name */
			$add( self::col( 'attr_vis:' . $name, sprintf( __( '%s visibility', 'nexus-bulk-edit' ), $attr['label'] ), 'checkbox', 'special', $name, $par + $nos + $nof + array( 'attr' => 'visible' ) ) );
		}

		if ( taxonomy_exists( 'product_brand' ) ) {
			$add( self::col( 'brands', __( 'Brands', 'nexus-bulk-edit' ), 'multiselect', 'tax', 'product_brand', $par + $std + array( 'options' => 'tax:product_brand' ) ) );
		}
		if ( wc_tax_enabled() ) {
			$add( self::col( 'tax_status', __( 'Tax status', 'nexus-bulk-edit' ), 'select', 'meta', '_tax_status', $par + array( 'options' => 'tax_statuses' ) ) );
			$add( self::col( 'tax_class', __( 'Tax class', 'nexus-bulk-edit' ), 'select', 'meta', '_tax_class', array( 'options' => 'tax_classes' ) ) );
		}
		$add( self::col( 'weight', __( 'Weight', 'nexus-bulk-edit' ), 'number', 'meta', '_weight' ) );
		$add( self::col( 'length', __( 'Length', 'nexus-bulk-edit' ), 'number', 'meta', '_length' ) );
		$add( self::col( 'width', __( 'Width', 'nexus-bulk-edit' ), 'number', 'meta', '_width' ) );
		$add( self::col( 'height', __( 'Height', 'nexus-bulk-edit' ), 'number', 'meta', '_height' ) );
		$add( self::col( 'shipping_class', __( 'Shipping class', 'nexus-bulk-edit' ), 'select', 'tax', 'product_shipping_class', array( 'options' => 'shipping_classes', 'sortable' => false ) ) );

		if ( 'yes' === get_option( 'woocommerce_manage_stock' ) ) {
			$add( self::col( 'manage_stock', __( 'Manage stock', 'nexus-bulk-edit' ), 'checkbox', 'meta', '_manage_stock' ) );
			$add( self::col( 'stock', __( 'Stock quantity', 'nexus-bulk-edit' ), 'number', 'meta', '_stock' ) );
			$add( self::col( 'backorders', __( 'Allow backorders', 'nexus-bulk-edit' ), 'select', 'meta', '_backorders', array( 'options' => 'backorders' ) ) );
			$add( self::col( 'low_stock', __( 'Low stock threshold', 'nexus-bulk-edit' ), 'number', 'meta', '_low_stock_amount' ) );
		}
		$add( self::col( 'stock_status', __( 'Stock status', 'nexus-bulk-edit' ), 'select', 'meta', '_stock_status', $pv + array( 'options' => 'stock_statuses' ) ) );
		$add( self::col( 'sold_individually', __( 'Sold individually', 'nexus-bulk-edit' ), 'checkbox', 'meta', '_sold_individually', $par ) );
		$add( self::col( 'product_url', __( 'External/Affiliate Product URL', 'nexus-bulk-edit' ), 'text', 'meta', '_product_url', $par ) );
		$add( self::col( 'button_text', __( 'External/Affiliate Button text', 'nexus-bulk-edit' ), 'text', 'meta', '_button_text', $par ) );
		$add( self::col( 'upsells', __( 'Up-sells', 'nexus-bulk-edit' ), 'text', 'special', 'upsells', $par + $nos + $nof ) );
		$add( self::col( 'cross_sells', __( 'Cross-sells', 'nexus-bulk-edit' ), 'text', 'special', 'cross_sells', $par + $nos + $nof ) );
		$add( self::col( 'virtual', __( 'Virtual', 'nexus-bulk-edit' ), 'checkbox', 'meta', '_virtual' ) );
		$add( self::col( 'downloadable', __( 'Downloadable', 'nexus-bulk-edit' ), 'checkbox', 'meta', '_downloadable' ) );
		$add( self::col( 'download_limit', __( 'Download limit', 'nexus-bulk-edit' ), 'number', 'meta', '_download_limit' ) );
		$add( self::col( 'download_expiry', __( 'Download expiry', 'nexus-bulk-edit' ), 'number', 'meta', '_download_expiry' ) );
		$add( self::col( 'download_name', __( 'Download #1 Name', 'nexus-bulk-edit' ), 'text', 'special', 'download_name', $nos + $nof ) );
		$add( self::col( 'download_file', __( 'Download #1 File URL', 'nexus-bulk-edit' ), 'text', 'special', 'download_file', $nos + $nof ) );
		$add( self::col( 'purchase_note', __( 'Purchase note', 'nexus-bulk-edit' ), 'textarea', 'meta', '_purchase_note', $par ) );
		$add( self::col( 'reviews', __( 'Enable reviews', 'nexus-bulk-edit' ), 'checkbox', 'post', 'comment_status', $par + $nof ) );
		$add( self::col( 'slug', __( 'Slug', 'nexus-bulk-edit' ), 'text', 'post', 'post_name', $par ) );
		$add( self::col( 'menu_order', __( 'Menu order', 'nexus-bulk-edit' ), 'number', 'post', 'menu_order' ) );
		$add( self::col( 'visibility', __( 'Catalog visibility', 'nexus-bulk-edit' ), 'select', 'special', 'visibility', $par + $nos + array( 'options' => 'visibilities' ) ) );
		$add( self::col( 'featured', __( 'Featured', 'nexus-bulk-edit' ), 'checkbox', 'special', 'featured', $par + $nos ) );
		$add( self::col( 'date_created', __( 'Published on', 'nexus-bulk-edit' ), 'datetime', 'post', 'post_date', $par + $nof ) );
		$add( self::col( 'date_modified', __( 'Last edited on', 'nexus-bulk-edit' ), 'datetime', 'post', 'post_modified', $par + $nof + array( 'readonly' => true ) ) );
		$add( self::col( 'id', __( 'ID', 'nexus-bulk-edit' ), 'number', 'post', 'ID', $nof + array( 'readonly' => true ) ) );

		/**
		 * Add or change columns. A meta-backed column needs only key, label, type,
		 * src 'meta' and ref (the meta key) to be searchable, editable and exported.
		 */
		$c = (array) apply_filters( 'nbe_columns', $c );

		$clean = array();
		foreach ( $c as $key => $col ) {
			if ( is_array( $col ) && isset( $col['label'], $col['type'], $col['src'], $col['ref'] ) ) {
				$clean[ (string) $key ] = array_merge( self::col( (string) $key, '', 'text', 'meta', '' ), $col, array( 'key' => (string) $key ) );
			}
		}
		return $clean;
	}
}
