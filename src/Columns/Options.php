<?php
namespace NexusBulkEdit\Columns;

defined( 'ABSPATH' ) || exit;

/** Choices for select and multiselect columns, as [value, label] pairs. */
final class Options {

	public const DELETE = 'nbe_delete';
	private const SALT  = 'nbe_options_salt';

	/** @return array<string,array<int,array{0:string|int,1:string}>> every option set the registry refers to */
	public static function all(): array {
		$names = array();
		foreach ( Registry::all() as $col ) {
			if ( $col['options'] ) {
				$names[ $col['options'] ] = true;
			}
		}
		// Built from every term of every taxonomy in use, so it is kept until a term or attribute changes.
		// One entry per language, overwritten when it goes stale, so nothing piles up in the options table.
		$key    = 'nbe_options_' . sanitize_key( get_user_locale() );
		$stamp  = md5( get_option( self::SALT, '' ) . '|' . implode( ',', array_keys( $names ) ) );
		$cached = get_transient( $key );
		if ( ! is_array( $cached ) || ( $cached['stamp'] ?? '' ) !== $stamp || ! is_array( $cached['sets'] ?? null ) ) {
			$sets = array();
			foreach ( array_keys( $names ) as $name ) {
				$sets[ $name ] = self::set( $name );
			}
			$cached = array( 'stamp' => $stamp, 'sets' => $sets );
			set_transient( $key, $cached, DAY_IN_SECONDS );
		}
		return (array) apply_filters( 'nbe_options', $cached['sets'] );
	}

	/** Forget the cached choices; called when a term or attribute is added, changed or removed. */
	public static function flush(): void {
		update_option( self::SALT, (string) microtime( true ), true );
	}

	/** @return array<int,array{0:string|int,1:string}> */
	public static function set( string $name ): array {
		if ( str_starts_with( $name, 'tax:' ) ) {
			return self::terms( substr( $name, 4 ), 'term_id' );
		}
		if ( str_starts_with( $name, 'attr:' ) ) {
			$attr = Attributes::get( substr( $name, 5 ) );
			if ( ! $attr ) {
				return array();
			}
			if ( $attr['taxonomy'] ) {
				return self::terms( substr( $name, 5 ), 'slug' );
			}
			return array_map( static fn( $v ) => array( $v, $v ), $attr['values'] );
		}
		switch ( $name ) {
			case 'product_types':
				return self::pairs( wc_get_product_types() );
			case 'statuses':
				// Product statuses only; get_post_stati() would also list WooCommerce's order statuses.
				$out   = self::pairs( get_post_statuses() );
				// Custom product statuses registered by other plugins or the theme are offered too.
				$known = array_merge( array_keys( get_post_statuses() ), array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft', 'checkout-draft', 'future', 'trash', 'auto-draft', 'inherit', 'request-pending', 'request-confirmed', 'request-failed', 'request-completed' ) );
				foreach ( get_post_stati( array( 'show_in_admin_status_list' => true ), 'objects' ) as $status ) {
					if ( ! in_array( $status->name, $known, true ) && ! str_starts_with( $status->name, 'wc-' ) ) {
						$out[] = array( $status->name, $status->label );
					}
				}
				$out[] = array( 'trash', __( 'Move to trash', 'nexus-bulk-edit' ) );
				$out[] = array( self::DELETE, __( 'Delete permanently', 'nexus-bulk-edit' ) );
				return $out;
			case 'tax_statuses':
				return self::pairs(
					array(
						'taxable'  => __( 'Taxable', 'woocommerce' ),
						'shipping' => __( 'Shipping only', 'woocommerce' ),
						'none'     => _x( 'None', 'Tax status', 'woocommerce' ),
					)
				);
			case 'tax_classes':
				$classes   = self::pairs( wc_get_product_tax_class_options() );
				$classes[] = array( 'parent', __( 'Same as parent', 'woocommerce' ) );
				return $classes;
			case 'stock_statuses':
				return self::pairs( wc_get_product_stock_status_options() );
			case 'backorders':
				return self::pairs( wc_get_product_backorder_options() );
			case 'visibilities':
				return self::pairs( wc_get_product_visibility_options() );
			case 'shipping_classes':
				return array_merge( array( array( 0, __( 'No shipping class', 'woocommerce' ) ) ), self::terms( 'product_shipping_class', 'term_id' ) );
		}
		/** Option sets for columns added by integrations. */
		return (array) apply_filters( 'nbe_option_set', array(), $name );
	}

	/** @return string[] the allowed values of a set, as strings */
	public static function values( string $name ): array {
		return array_map( static fn( $pair ) => (string) $pair[0], self::set( $name ) );
	}

	private static function pairs( array $map ): array {
		$out = array();
		foreach ( $map as $value => $label ) {
			$out[] = array( (string) $value, (string) $label );
		}
		return $out;
	}

	private static function terms( string $taxonomy, string $value_field ): array {
		if ( ! taxonomy_exists( $taxonomy ) ) {
			return array();
		}
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);
		if ( is_wp_error( $terms ) ) {
			return array();
		}
		$by_id = array();
		foreach ( $terms as $term ) {
			$by_id[ $term->term_id ] = $term;
		}
		$out = array();
		foreach ( $terms as $term ) {
			// Hierarchical terms show their path so two "Other" categories can be told apart.
			$label  = $term->name;
			$parent = $term->parent;
			$guard  = 0;
			while ( $parent && isset( $by_id[ $parent ] ) && $guard++ < 10 ) {
				$label  = $by_id[ $parent ]->name . ' › ' . $label;
				$parent = $by_id[ $parent ]->parent;
			}
			$out[] = array( 'term_id' === $value_field ? (int) $term->term_id : (string) $term->slug, html_entity_decode( $label, ENT_QUOTES, 'UTF-8' ) );
		}
		usort( $out, static fn( $a, $b ) => strnatcasecmp( $a[1], $b[1] ) );
		return $out;
	}
}
