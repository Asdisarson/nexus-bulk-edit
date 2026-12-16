<?php
namespace NexusBulkEdit\Columns;

defined( 'ABSPATH' ) || exit;

/** Product attributes: the global (taxonomy) ones and the custom per-product ones. */
final class Attributes {

	private const CACHE = 'nbe_custom_attributes';

	/** @var array<string,array{label:string,taxonomy:bool,values:string[]}>|null */
	private static ?array $all = null;

	/** @return array<string,array{label:string,taxonomy:bool,values:string[]}> keyed by attribute name (pa_x or custom slug) */
	public static function all(): array {
		if ( null !== self::$all ) {
			return self::$all;
		}
		$all = array();
		foreach ( wc_get_attribute_taxonomies() as $tax ) {
			$name = wc_attribute_taxonomy_name( $tax->attribute_name );
			if ( taxonomy_exists( $name ) ) {
				$all[ $name ] = array(
					'label'    => $tax->attribute_label ?: $tax->attribute_name,
					'taxonomy' => true,
					'values'   => array(),
				);
			}
		}
		foreach ( self::custom() as $name => $attr ) {
			if ( ! isset( $all[ $name ] ) ) {
				$all[ $name ] = $attr;
			}
		}
		self::$all = $all;
		return $all;
	}

	public static function get( string $name ): ?array {
		return self::all()[ $name ] ?? null;
	}

	public static function flush(): void {
		self::$all = null;
		delete_transient( self::CACHE );
		Registry::reset();
		Options::flush();
	}

	/**
	 * Custom attributes are stored only inside each product's serialized
	 * `_product_attributes`, so the list is scanned once and cached.
	 */
	private static function custom(): array {
		$cached = get_transient( self::CACHE );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		global $wpdb;
		$found = array();
		$rows  = $wpdb->get_col(
			"SELECT pm.meta_value FROM {$wpdb->postmeta} pm
			 JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type = 'product' AND p.post_status <> 'trash'
			 WHERE pm.meta_key = '_product_attributes' AND pm.meta_value LIKE '%\"is_taxonomy\";i:0%'"
		);
		foreach ( $rows as $raw ) {
			$attrs = maybe_unserialize( $raw );
			if ( ! is_array( $attrs ) ) {
				continue;
			}
			foreach ( $attrs as $slug => $attr ) {
				if ( ! is_array( $attr ) || ! empty( $attr['is_taxonomy'] ) || '' === (string) $slug ) {
					continue;
				}
				$slug = (string) $slug;
				if ( ! isset( $found[ $slug ] ) ) {
					$found[ $slug ] = array(
						'label'    => (string) ( $attr['name'] ?? $slug ),
						'taxonomy' => false,
						'values'   => array(),
					);
				}
				foreach ( self::split( (string) ( $attr['value'] ?? '' ) ) as $value ) {
					$found[ $slug ]['values'][ $value ] = $value;
				}
			}
		}
		foreach ( $found as &$attr ) {
			$attr['values'] = array_values( $attr['values'] );
			natcasesort( $attr['values'] );
			$attr['values'] = array_values( $attr['values'] );
		}
		unset( $attr );
		set_transient( self::CACHE, $found, DAY_IN_SECONDS );
		return $found;
	}

	/** @return string[] */
	public static function split( string $value ): array {
		return array_values( array_filter( array_map( 'trim', explode( WC_DELIMITER, $value ) ), 'strlen' ) );
	}
}
