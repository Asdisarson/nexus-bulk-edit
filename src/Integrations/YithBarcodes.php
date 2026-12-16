<?php
namespace NexusBulkEdit\Integrations;

defined( 'ABSPATH' ) || exit;

/** Barcode value column for YITH WooCommerce Barcodes, shown only while it is active. */
final class YithBarcodes {

	public static function register(): void {
		add_filter( 'nbe_columns', array( self::class, 'columns' ) );
		add_filter( 'nbe_save_meta_value', array( self::class, 'regenerate' ), 10, 3 );
	}

	/** YITH keeps a rendered barcode image beside the value, so it is asked to rebuild it. */
	public static function regenerate( $value, array $col, \WC_Product $product ) {
		if ( 'yith_barcode' === $col['key'] && '' !== (string) $value && class_exists( 'YITH_YWBC_Backend' ) && is_callable( array( 'YITH_YWBC_Backend', 'get_instance' ) ) ) {
			\YITH_YWBC_Backend::get_instance()->create_product_barcode( $product->get_id(), '', (string) $value );
		}
		return $value;
	}

	public static function columns( array $columns ): array {
		if ( ! defined( 'YITH_YWBC_FILE' ) ) {
			return $columns;
		}
		$columns['yith_barcode'] = array(
			'label' => __( 'Barcode', 'nexus-bulk-edit' ),
			'type'  => 'text',
			'src'   => 'meta',
			'ref'   => '_ywbc_barcode_value',
			'scope' => 'both',
		);
		return $columns;
	}
}
