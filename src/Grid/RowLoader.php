<?php
namespace NexusBulkEdit\Grid;

use NexusBulkEdit\Columns\Attributes;
use NexusBulkEdit\Columns\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Reads every column value for a chunk of rows. Meta and term caches are primed
 * once for the whole chunk, so the per-cell reads below never hit the database.
 */
final class RowLoader {

	/** @var array<int,array> parsed `_product_attributes` per product */
	private array $attributes = array();

	/**
	 * @param int[]         $ids    product and variation IDs
	 * @param string[]|null $fields column keys to read; null reads every column
	 * @return array{rows:array<int,array>,images:array<string,string>}
	 */
	public function load( array $ids, ?array $fields = null ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return array( 'rows' => array(), 'images' => array() );
		}
		_prime_post_caches( $ids, true, true );
		$parent_ids = array();
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( $post && 'product_variation' === $post->post_type && $post->post_parent ) {
				$parent_ids[] = (int) $post->post_parent;
			}
		}
		if ( $parent_ids ) {
			_prime_post_caches( array_values( array_unique( $parent_ids ) ), true, true );
		}

		$columns = Registry::all();
		if ( null !== $fields ) {
			// Only the columns the grid is showing: a view with ten columns does a twentieth of the work.
			$columns = array_intersect_key( $columns, array_flip( array_filter( $fields, 'is_string' ) ) );
		}
		$rows    = array();
		$images  = array();
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post || ! in_array( $post->post_type, array( 'product', 'product_variation' ), true ) ) {
				continue;
			}
			// Matters only if the plugin capability is ever lowered: a row is shown to those who may edit it.
			if ( ! current_user_can( 'edit_post', $post->ID ) ) {
				continue;
			}
			$is_variation = 'product_variation' === $post->post_type;
			$parent       = $is_variation ? get_post( $post->post_parent ) : null;
			if ( $is_variation && ! $parent ) {
				continue;
			}
			$values = array();
			foreach ( $columns as $key => $col ) {
				// A product-level column on a variation row shows the parent's value.
				$subject      = ( $is_variation && 'parent' === $col['scope'] ) ? $parent : $post;
				$values[ $key ] = $this->value( $col, $subject, $post, $parent );
			}
			foreach ( array( 'image', 'gallery' ) as $image_col ) {
				foreach ( array_filter( explode( ',', (string) ( $values[ $image_col ] ?? '' ) ) ) as $attachment_id ) {
					$images[ $attachment_id ] = true;
				}
			}
			$type   = $is_variation ? 'variation' : $this->product_type( $post->ID );
			$rows[] = array(
				'id'     => $post->ID,
				'parent' => $is_variation ? (int) $post->post_parent : 0,
				'ptype'  => $type,
				'title'  => $is_variation ? $this->variation_title( $post, $parent ) : $post->post_title,
				'edit'   => get_edit_post_link( $is_variation ? $parent->ID : $post->ID, 'raw' ),
				'v'      => $values,
			);
		}

		$urls = array();
		if ( $images ) {
			$attachment_ids = array_map( 'intval', array_keys( $images ) );
			_prime_post_caches( $attachment_ids, false, true );
			foreach ( $attachment_ids as $attachment_id ) {
				// The smallest stored size that covers the 40px cell; a shop's "thumbnail" can be 500px wide.
				$src = wp_get_attachment_image_src( $attachment_id, array( 80, 80 ) );
				if ( $src ) {
					$urls[ (string) $attachment_id ] = $src[0];
				}
			}
		}

		return array(
			'rows'   => (array) apply_filters( 'nbe_rows', $rows ),
			'images' => $urls,
		);
	}

	private function yes_no( $raw ): string {
		return in_array( strtolower( trim( (string) $raw ) ), array( 'yes', 'true', '1', 'open' ), true ) ? 'yes' : 'no';
	}

	private function product_type( int $id ): string {
		$terms = get_the_terms( $id, 'product_type' );
		return ( is_array( $terms ) && $terms ) ? $terms[0]->slug : 'simple';
	}

	/** @return array<string,array> the product's attributes keyed by attribute name */
	private function product_attributes( int $id ): array {
		if ( ! isset( $this->attributes[ $id ] ) ) {
			$raw                     = get_post_meta( $id, '_product_attributes', true );
			$this->attributes[ $id ] = is_array( $raw ) ? $raw : array();
		}
		return $this->attributes[ $id ];
	}

	private function variation_title( \WP_Post $variation, \WP_Post $parent ): string {
		$parts = array();
		foreach ( get_post_meta( $variation->ID ) as $key => $value ) {
			if ( ! str_starts_with( $key, 'attribute_' ) ) {
				continue;
			}
			$name  = substr( $key, 10 );
			$value = (string) ( $value[0] ?? '' );
			if ( '' === $value ) {
				/* translators: %s: attribute label */
				$parts[] = sprintf( __( 'Any %s', 'nexus-bulk-edit' ), wc_attribute_label( $name ) );
				continue;
			}
			if ( taxonomy_exists( $name ) ) {
				$term  = get_term_by( 'slug', $value, $name );
				$value = $term ? $term->name : $value;
			}
			$parts[] = $value;
		}
		$sku = (string) get_post_meta( $variation->ID, '_sku', true );
		// Same shape as WooCommerce's own formatted name: "Parent - S, Red (SKU)".
		return $parent->post_title . ( $parts ? ' - ' . implode( ', ', $parts ) : '' ) . ' (' . ( '' !== $sku ? $sku : '#' . $variation->ID ) . ')';
	}

	/** @return mixed string, or int[]/string[] for multiselects */
	private function value( array $col, \WP_Post $subject, \WP_Post $row, ?\WP_Post $parent ) {
		$id = $subject->ID;
		switch ( $col['src'] ) {
			case 'post':
				if ( 'comment_status' === $col['ref'] ) {
					return $this->yes_no( $subject->comment_status );
				}
				return (string) $subject->{$col['ref']};

			case 'meta':
				$raw = get_post_meta( $id, $col['ref'], true );
				$raw = is_scalar( $raw ) ? (string) $raw : '';
				if ( 'checkbox' === $col['type'] ) {
					return $this->yes_no( $raw );
				}
				if ( 'date' === $col['type'] ) {
					return ( '' !== $raw && is_numeric( $raw ) ) ? wp_date( 'Y-m-d', (int) $raw ) : '';
				}
				if ( '_tax_class' === $col['ref'] && 'product_variation' === $subject->post_type && ! metadata_exists( 'post', $id, '_tax_class' ) ) {
					return 'parent';
				}
				if ( '_tax_status' === $col['ref'] && '' === $raw ) {
					return 'taxable';
				}
				if ( '_stock_status' === $col['ref'] && '' === $raw ) {
					return 'instock';
				}
				if ( '_backorders' === $col['ref'] && '' === $raw ) {
					return 'no';
				}
				if ( '_stock' === $col['ref'] && '' !== $raw ) {
					return (string) wc_stock_amount( $raw );
				}
				if ( in_array( $col['ref'], array( '_download_limit', '_download_expiry' ), true ) && '-1' === $raw ) {
					return '';
				}
				return $raw;

			case 'tax':
				$terms = get_the_terms( $id, $col['ref'] );
				$ids   = is_array( $terms ) ? array_map( static fn( $t ) => (int) $t->term_id, $terms ) : array();
				if ( 'select' === $col['type'] ) {
					return (string) ( $ids[0] ?? 0 );
				}
				sort( $ids );
				return $ids;
		}

		// Special columns.
		if ( isset( $col['attr'] ) ) {
			$name  = $col['ref'];
			$attrs = $this->product_attributes( $id );
			$attr  = $attrs[ $name ] ?? ( $attrs[ sanitize_title( $name ) ] ?? null );
			switch ( $col['attr'] ) {
				case 'values':
					if ( ! $attr ) {
						return array();
					}
					if ( ! empty( $attr['is_taxonomy'] ) ) {
						$terms = get_the_terms( $id, $name );
						$slugs = is_array( $terms ) ? array_map( static fn( $t ) => (string) $t->slug, $terms ) : array();
						sort( $slugs );
						return $slugs;
					}
					return Attributes::split( (string) ( $attr['value'] ?? '' ) );
				case 'default':
					$defaults = get_post_meta( $id, '_default_attributes', true );
					return is_array( $defaults ) ? (string) ( $defaults[ $name ] ?? '' ) : '';
				case 'visible':
					return ( $attr && ! empty( $attr['is_visible'] ) ) ? 'yes' : 'no';
			}
		}
		switch ( $col['ref'] ) {
			case 'product_type':
				return 'product_variation' === $row->post_type ? $this->product_type( $parent->ID ) : $this->product_type( $id );
			case 'featured':
				return has_term( 'featured', 'product_visibility', $id ) ? 'yes' : 'no';
			case 'visibility':
				$no_catalog = has_term( 'exclude-from-catalog', 'product_visibility', $id );
				$no_search  = has_term( 'exclude-from-search', 'product_visibility', $id );
				return $no_catalog ? ( $no_search ? 'hidden' : 'search' ) : ( $no_search ? 'catalog' : 'visible' );
			case 'upsells':
			case 'cross_sells':
				// Shown as SKUs where a product has one, otherwise as #ID; the same text is accepted back.
				$linked = get_post_meta( $id, 'upsells' === $col['ref'] ? '_upsell_ids' : '_crosssell_ids', true );
				$labels = array();
				foreach ( is_array( $linked ) ? $linked : array() as $linked_id ) {
					if ( ! current_user_can( 'read_post', (int) $linked_id ) ) {
						continue;
					}
					$sku      = (string) get_post_meta( (int) $linked_id, '_sku', true );
					$labels[] = '' !== $sku ? $sku : '#' . (int) $linked_id;
				}
				return implode( ', ', $labels );
			case 'download_name':
			case 'download_file':
				$files = get_post_meta( $id, '_downloadable_files', true );
				$first = is_array( $files ) ? reset( $files ) : null;
				$field = 'download_name' === $col['ref'] ? 'name' : 'file';
				return is_array( $first ) ? (string) ( $first[ $field ] ?? '' ) : '';
		}
		return (string) apply_filters( 'nbe_special_value', '', $col, $subject, $row );
	}
}
