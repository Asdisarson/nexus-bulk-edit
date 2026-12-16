<?php
namespace NexusBulkEdit\Export;

use NexusBulkEdit\Columns\Options;
use NexusBulkEdit\Columns\Registry;
use NexusBulkEdit\Grid\RowLoader;
use NexusBulkEdit\Plugin;
use NexusBulkEdit\Search\QueryBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * Streams the current search as CSV straight to the browser. Nothing is
 * written to disk and no file name or path is read from the request.
 */
final class Csv {

	public static function handle(): void {
		if ( ! Plugin::allowed() ) {
			wp_die( esc_html__( 'You are not allowed to export products.', 'nexus-bulk-edit' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'nbe_export' );

		$state   = json_decode( wp_unslash( (string) ( $_POST['state'] ?? '' ) ), true );
		$columns = json_decode( wp_unslash( (string) ( $_POST['columns'] ?? '' ) ), true );
		try {
			$result = ( new QueryBuilder() )->search( is_array( $state ) ? $state : array() );
		} catch ( \InvalidArgumentException $e ) {
			wp_die( esc_html( $e->getMessage() ), '', array( 'response' => 400 ) );
		} catch ( \Throwable $e ) {
			wc_get_logger()->error( $e->getMessage(), array( 'source' => 'nexus-bulk-edit' ) );
			wp_die( esc_html__( 'The export failed. The details are in the WooCommerce log.', 'nexus-bulk-edit' ), '', array( 'response' => 500 ) );
		}

		$cols = array();
		foreach ( (array) $columns as $key ) {
			$col = is_string( $key ) ? Registry::get( $key ) : null;
			if ( $col && 'id' !== $col['key'] ) {
				$cols[ $col['key'] ] = $col;
			}
		}

		// A large catalogue takes a while; a cut-off file would look complete.
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 );
		}
		wp_raise_memory_limit( 'admin' );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="bulk-edit-export-' . gmdate( 'Y-m-d-His' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" );
		fputcsv( $out, array_map( array( self::class, 'safe' ), array_merge( array( 'ID', __( 'Product', 'nexus-bulk-edit' ) ), array_column( $cols, 'label' ) ) ), ',', '"', '' );

		$labels = array();
		foreach ( Options::all() as $name => $pairs ) {
			foreach ( $pairs as $pair ) {
				$labels[ $name ][ (string) $pair[0] ] = (string) $pair[1];
			}
		}

		foreach ( array_chunk( $result['ids'], 500 ) as $chunk ) {
			$loaded = ( new RowLoader() )->load( $chunk, array_keys( $cols ) );
			foreach ( $loaded['rows'] as $row ) {
				$line = array( $row['id'], $row['title'] );
				foreach ( $cols as $key => $col ) {
					$line[] = self::cell( $row['v'][ $key ] ?? '', $col, $labels );
				}
				fputcsv( $out, array_map( array( self::class, 'safe' ), $line ), ',', '"', '' );
			}
			// Keep memory flat on large exports.
			wp_cache_flush_runtime();
			flush();
		}
		fclose( $out );
		exit;
	}

	private static function cell( $value, array $col, array $labels ): string {
		$map = $col['options'] ? ( $labels[ $col['options'] ] ?? array() ) : array();
		if ( is_array( $value ) ) {
			return implode( ', ', array_map( static fn( $v ) => $map[ (string) $v ] ?? (string) $v, $value ) );
		}
		$value = (string) $value;
		if ( 'select' === $col['type'] && isset( $map[ $value ] ) ) {
			return $map[ $value ];
		}
		return trim( preg_replace( '/\s+/u', ' ', $value ) );
	}

	/** A cell that a spreadsheet would run as a formula is turned into plain text. */
	private static function safe( $value ): string {
		$value = (string) $value;
		if ( '' !== $value && ! is_numeric( $value ) && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			return "'" . $value;
		}
		return $value;
	}
}
