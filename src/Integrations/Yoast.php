<?php
namespace NexusBulkEdit\Integrations;

defined( 'ABSPATH' ) || exit;

/** Yoast SEO columns, shown only while Yoast is active. */
final class Yoast {

	public static function register(): void {
		add_filter( 'nbe_columns', array( self::class, 'columns' ) );
		add_filter( 'nbe_option_set', array( self::class, 'options' ), 10, 2 );
	}

	public static function columns( array $columns ): array {
		if ( ! defined( 'WPSEO_VERSION' ) ) {
			return $columns;
		}
		$add = static function ( string $key, string $label, string $type, string $meta, array $extra = array() ) use ( &$columns ): void {
			$columns[ $key ] = array( 'label' => $label, 'type' => $type, 'src' => 'meta', 'ref' => $meta, 'scope' => 'parent' ) + $extra;
		};
		$add( 'yoast_title', __( 'SEO title', 'nexus-bulk-edit' ), 'text', '_yoast_wpseo_title' );
		$add( 'yoast_description', __( 'Meta description', 'nexus-bulk-edit' ), 'textarea', '_yoast_wpseo_metadesc' );
		$add( 'yoast_keyphrase', __( 'Focus keyphrase', 'nexus-bulk-edit' ), 'text', '_yoast_wpseo_focuskw' );
		$add( 'yoast_noindex', __( 'Search engines', 'nexus-bulk-edit' ), 'select', '_yoast_wpseo_meta-robots-noindex', array( 'options' => 'yoast_noindex' ) );
		$add( 'yoast_canonical', __( 'Canonical URL', 'nexus-bulk-edit' ), 'text', '_yoast_wpseo_canonical' );
		$add( 'yoast_primary_category', __( 'Primary category', 'nexus-bulk-edit' ), 'select', '_yoast_wpseo_primary_product_cat', array( 'options' => 'yoast_primary_category', 'sortable' => false ) );
		return $columns;
	}

	public static function options( array $set, string $name ): array {
		if ( 'yoast_noindex' === $name ) {
			return array(
				array( '', __( 'Site default', 'nexus-bulk-edit' ) ),
				array( '2', __( 'Show in search results', 'nexus-bulk-edit' ) ),
				array( '1', __( 'Hide from search results', 'nexus-bulk-edit' ) ),
			);
		}
		if ( 'yoast_primary_category' === $name ) {
			$pairs = array( array( '', __( 'None', 'nexus-bulk-edit' ) ) );
			foreach ( \NexusBulkEdit\Columns\Options::set( 'tax:product_cat' ) as $pair ) {
				$pairs[] = array( (string) $pair[0], $pair[1] );
			}
			return $pairs;
		}
		return $set;
	}
}
