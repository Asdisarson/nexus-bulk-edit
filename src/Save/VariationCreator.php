<?php
namespace NexusBulkEdit\Save;

defined( 'ABSPATH' ) || exit;

/** Creates the variations a variable product is missing after its attribute values changed. */
final class VariationCreator {

	/** Upper bound per product and request, so one edit cannot create thousands of posts. */
	public const LIMIT            = 200;
	public const MAX_COMBINATIONS = 5000;

	/**
	 * @param string[] $only_with if not empty, "name=value" pairs: only combinations that use one of them are created
	 * @return int[] IDs of the variations created
	 */
	public function create( int $product_id, array $only_with = array() ): array {
		$product = wc_get_product( $product_id );
		if ( ! $product instanceof \WC_Product_Variable ) {
			return array();
		}

		$axes = array();
		foreach ( $product->get_attributes() as $attribute ) {
			if ( ! $attribute instanceof \WC_Product_Attribute || ! $attribute->get_variation() ) {
				continue;
			}
			$name   = sanitize_title( $attribute->get_name() );
			$values = $attribute->is_taxonomy() ? wc_get_object_terms( $product_id, $attribute->get_name(), 'slug' ) : $attribute->get_options();
			if ( $values ) {
				$axes[ $name ] = array_values( $values );
			}
		}
		if ( ! $axes ) {
			return array();
		}

		// Work out the size before building the combinations, so a huge grid is refused instead of built in memory.
		$size = 1;
		foreach ( $axes as $values ) {
			$size *= count( $values );
		}
		if ( $size > self::MAX_COMBINATIONS ) {
			throw new Refusal( sprintf( 'This product would have %d variations, which is more than can be created automatically.', $size ) );
		}

		$existing = array();
		foreach ( $product->get_children() as $child_id ) {
			$child = wc_get_product( $child_id );
			if ( $child ) {
				$combo = $child->get_attributes();
				ksort( $combo );
				$existing[] = $combo;
			}
		}

		$created = array();
		foreach ( wc_array_cartesian( $axes ) as $combo ) {
			if ( count( $created ) >= self::LIMIT ) {
				break;
			}
			ksort( $combo );
			if ( $this->covered( $combo, $existing ) ) {
				continue;
			}
			if ( $only_with ) {
				$uses_new = false;
				foreach ( $combo as $name => $value ) {
					if ( in_array( $name . '=' . $value, $only_with, true ) ) {
						$uses_new = true;
						break;
					}
				}
				if ( ! $uses_new ) {
					continue;
				}
			}
			$variation = new \WC_Product_Variation();
			$variation->set_parent_id( $product_id );
			$variation->set_attributes( $combo );
			$variation->set_status( 'publish' );
			$created[]  = $variation->save();
			$existing[] = $combo;
			do_action( 'nbe_variation_created', $variation->get_id(), $product_id );
		}

		if ( $created ) {
			\WC_Product_Variable::sync( $product_id );
		}
		return $created;
	}

	/** An existing variation covers a combination when every attribute matches or is "any". */
	private function covered( array $combo, array $existing ): bool {
		foreach ( $existing as $have ) {
			$match = true;
			foreach ( $combo as $name => $value ) {
				$own = (string) ( $have[ $name ] ?? '' );
				if ( '' !== $own && $own !== (string) $value ) {
					$match = false;
					break;
				}
			}
			if ( $match ) {
				return true;
			}
		}
		return false;
	}
}
