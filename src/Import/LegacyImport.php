<?php
namespace NexusBulkEdit\Import;

use NexusBulkEdit\Columns\Registry;
use NexusBulkEdit\Storage\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Copies saved filters and views from the old bulk editor's storage
 * (`pwbe_filter` posts, `pwbe_views` option). It only reads that data; the old
 * records are left as they are.
 */
final class LegacyImport {

	private const FIELDS = array(
		'categories'             => 'categories',
		'tags'                   => 'tags',
		'post_content'           => 'description',
		'post_excerpt'           => 'short_description',
		'post_title'             => 'name',
		'post_name'              => 'slug',
		'post_status'            => 'status',
		'thumbnail_id'           => 'image',
		'product_type'           => 'type',
		'regular_price'          => 'regular_price',
		'sale_price'             => 'sale_price',
		'sku'                    => 'sku',
		'stock_status'           => 'stock_status',
		'stock_quantity'         => 'stock',
		'variation_description'  => 'variation_description',
		'tax_class'              => 'tax_class',
		'tax_status'             => 'tax_status',
		'catalog_visibility'     => 'visibility',
		'product_shipping_class' => 'shipping_class',
		'product_brand'          => 'brands',
		'meta__manage_stock'     => 'manage_stock',
		'meta__length'           => 'length',
		'meta__width'            => 'width',
		'meta__height'           => 'height',
		'meta__weight'           => 'weight',
		'meta__featured'         => 'featured',
	);

	private const OPERATORS = array(
		'contains'         => 'contains',
		'does not contain' => 'not_contains',
		'is'               => 'is',
		'is not'           => 'is_not',
		'begins with'      => 'begins',
		'ends with'        => 'ends',
		'is empty'         => 'empty',
		'is not empty'     => 'not_empty',
		'is greater than'  => 'gt',
		'is less than'     => 'lt',
		'is in the range'  => 'between',
		'is any of'        => 'any',
		'is none of'       => 'none',
		'is all of'        => 'all',
		'is checked'       => 'checked',
		'is not checked'   => 'unchecked',
		'is set'           => 'set',
		'is not set'       => 'not_set',
	);

	/** Old column field name => new column key, for views. */
	private const VIEW_FIELDS = array(
		'categories'             => 'categories',
		'tags'                   => 'tags',
		'brands'                 => 'brands',
		'product_type'           => 'type',
		'product_shipping_class' => 'shipping_class',
		'_visibility'            => 'visibility',
		'_featured'              => 'featured',
		'post_id'                => 'id',
		'_downloadable_files___0___name' => 'download_name',
		'_downloadable_files___0___file' => 'download_file',
	);

	/** @return array{filters:int,views:int,settings:int} how many old records exist */
	public static function available(): array {
		global $wpdb;
		$views    = get_option( 'pwbe_views', array() );
		$settings = 0;
		foreach ( array( 'pwbe_selected_view', 'pwbe_save_batch_size', 'pwbe_auto_create_variations' ) as $option ) {
			if ( false !== get_option( $option, false ) ) {
				++$settings;
			}
		}
		return array(
			'filters'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'pwbe_filter' AND post_status <> 'trash'" ),
			'views'    => is_array( $views ) ? count( $views ) : 0,
			'settings' => $settings,
		);
	}

	/** Copies everything once, the first time the editor is opened on a site that had the old one. */
	public static function maybe_auto(): void {
		// Site-wide settings come along, so the copy waits for someone who may change those.
		if ( Store::settings()['imported'] || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		if ( array_sum( self::available() ) > 0 ) {
			try {
				self::run( true );
			} catch ( \Throwable $e ) {
				wc_get_logger()->error( 'Copying the old bulk editor settings failed: ' . $e->getMessage(), array( 'source' => 'nexus-bulk-edit' ) );
			}
		}
		Store::save_settings( array( 'imported' => true ) );
	}

	/**
	 * The old plugin's site-wide settings that have an equivalent here.
	 * Not carried: the 1,000-row limit (there is none here), the row border and print
	 * stylesheet switches (always on), and the linked-products columns (not built).
	 *
	 * @return string[] names of the settings copied
	 */
	private static function import_settings(): array {
		$copied = array();
		$change = array();

		// The old plugin's "required capability" option is deliberately not copied: nothing in that plugin
		// ever wrote it, so a value found there cannot be trusted to decide who may edit products.

		$batch = get_option( 'pwbe_save_batch_size', false );
		// The old number counted cells per request and this one counts products. Its default (25) is not
		// carried: only a value someone chose on purpose, so the faster default of 50 products applies.
		if ( false !== $batch && (int) $batch > 0 && 25 !== (int) $batch ) {
			$change['chunk'] = max( 1, min( 200, (int) $batch ) );
			$copied[]        = 'save batch size';
		}

		$auto = get_option( 'pwbe_auto_create_variations', false );
		if ( false !== $auto ) {
			$change['auto_create']     = ! empty( $auto );
			$change['new_values_only'] = ! empty( get_option( 'pwbe_auto_create_variations_new_attr_only', '' ) );
			$copied[]                  = 'auto-create variations';
		}

		$view = get_option( 'pwbe_selected_view', false );
		if ( is_string( $view ) && '' !== $view ) {
			$map    = array( 'pwbeview_all' => 'all', 'pwbeview_default' => 'standard' );
			$new_id = $map[ $view ] ?? 'custom:' . $view;
			if ( isset( Store::views()[ $new_id ] ) ) {
				$change['default_view'] = $new_id;
				$copied[]               = 'selected view';
			}
		}

		if ( $change ) {
			Store::save_settings( $change );
		}
		return $copied;
	}

	/** @return array{imported_filters:int,imported_views:int,skipped_rules:int,failed_filters:int,imported_settings:string[]} */
	public static function run( bool $with_settings = false ): array {
		global $wpdb;
		$report   = array( 'imported_filters' => 0, 'imported_views' => 0, 'skipped_rules' => 0, 'failed_filters' => 0 );
		$existing = array();
		foreach ( Store::filters() as $filter ) {
			$existing[ mb_strtolower( $filter['name'] ) ] = true;
		}

		$posts = $wpdb->get_results( "SELECT post_title, post_content FROM {$wpdb->posts} WHERE post_type = 'pwbe_filter' AND post_status <> 'trash' ORDER BY post_title" );
		foreach ( (array) $posts as $post ) {
			if ( isset( $existing[ mb_strtolower( $post->post_title ) ] ) ) {
				continue;
			}
			$form = json_decode( $post->post_content, true );
			if ( ! is_array( $form ) ) {
				++$report['failed_filters'];
				continue;
			}
			$skipped = 0;
			try {
				$state = self::convert_filter( $form, $skipped );
				Store::save_filter( $post->post_title, $state );
			} catch ( \Throwable $e ) {
				++$report['failed_filters']; // one record that cannot be saved must not stop the rest
				continue;
			}
			++$report['imported_filters'];
			$report['skipped_rules'] += $skipped;
		}

		$old_views = get_option( 'pwbe_views', array() );
		$current   = Store::views();
		if ( is_array( $old_views ) ) {
			foreach ( $old_views as $name => $hidden_json ) {
				$clean = mb_substr( sanitize_text_field( (string) $name ), 0, Store::MAX_NAME );
				if ( '' === $clean || isset( $current[ 'custom:' . $clean ] ) ) {
					continue; // never overwrite a view that is already here
				}
				$hidden = is_string( $hidden_json ) ? json_decode( $hidden_json, true ) : $hidden_json;
				$keys   = array();
				foreach ( (array) $hidden as $field ) {
					$key = self::view_key( (string) $field );
					if ( $key ) {
						$keys[] = $key;
					}
				}
				// Columns the old editor did not have stay out of a copied view, so it shows what it showed before.
				if ( 'yes' !== get_option( 'pwbe_linked_products', 'no' ) ) {
					foreach ( array( 'upsells', 'cross_sells' ) as $new_only ) {
						if ( Registry::get( $new_only ) ) {
							$keys[] = $new_only;
						}
					}
				}
				// Saving a view selects it for the current user; put their own choice (or lack of one) back.
				$own = get_user_meta( get_current_user_id(), Store::VIEW_META, true );
				try {
					Store::save_view( $clean, $keys );
				} catch ( \Throwable $e ) {
					continue;
				}
				if ( '' === $own ) {
					delete_user_meta( get_current_user_id(), Store::VIEW_META );
				} else {
					update_user_meta( get_current_user_id(), Store::VIEW_META, $own );
				}
				++$report['imported_views'];
			}
		}
		// After the views, so the old selected view can be found among them. Only on the first, automatic
		// copy: "Copy again" must not undo what someone has since chosen in Settings.
		$report['imported_settings'] = $with_settings ? self::import_settings() : array();
		return $report;
	}

	/**
	 * The old editor stored its filter form as [{name, value}, ...]. Each row's
	 * inputs are named "<index>filter_<part><suffix>", where the suffix encodes
	 * the nesting: "-0" for the top level, and "<parent suffix>-<position>" for
	 * the rows inside the group at that position.
	 */
	public static function convert_filter( array $form, int &$skipped = 0 ): array {
		$rows   = array();
		$single = array();
		foreach ( $form as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['name'] ) ) {
				continue;
			}
			$name  = (string) $entry['name'];
			$value = is_scalar( $entry['value'] ?? '' ) ? (string) ( $entry['value'] ?? '' ) : '';
			if ( preg_match( '/^(\d+)filter_(name|type|value2|value|select)((?:-\d+)+)(\[\])?$/', $name, $m ) ) {
				$index  = (int) $m[1];
				$suffix = $m[3];
				if ( 'select' === $m[2] ) {
					$rows[ $suffix ][ $index ]['select'][] = $value;
				} else {
					$rows[ $suffix ][ $index ][ $m[2] ] = $value;
				}
			} else {
				$single[ $name ] = $value;
			}
		}

		$build = static function ( string $suffix, int $start, string $join ) use ( &$build, $rows, &$skipped ): array {
			$items = array();
			$level = $rows[ $suffix ] ?? array();
			ksort( $level );
			foreach ( $level as $index => $row ) {
				$field = (string) ( $row['name'] ?? '' );
				if ( in_array( $field, array( 'pwbe_and', 'pwbe_or' ), true ) ) {
					$items[] = $build( $suffix . '-' . ( $index - $start ), $index + 1, 'pwbe_or' === $field ? 'or' : 'and' );
					continue;
				}
				$rule = self::convert_rule( $row );
				if ( $rule ) {
					$items[] = $rule;
				} elseif ( '' !== $field ) {
					++$skipped;
				}
			}
			return array( 'type' => 'group', 'join' => $join, 'items' => $items );
		};

		$preset = (string) ( $single['order_by_preset'] ?? '' );
		return array(
			'filter'              => $build( '-0', 0, 'pwbe_or' === ( $single['main_group_type'] ?? '' ) ? 'or' : 'and' ),
			'show_all_variations' => isset( $single['show_all_variations'] ),
			'sort'                => in_array( $preset, array( 'popularity', 'newest', 'oldest' ), true ) ? array( 'preset' => $preset ) : array( 'field' => 'name', 'dir' => 'asc' ),
		);
	}

	private static function convert_rule( array $row ): ?array {
		$old = (string) ( $row['name'] ?? '' );
		$op  = self::OPERATORS[ (string) ( $row['type'] ?? '' ) ] ?? null;
		$key = self::FIELDS[ $old ] ?? null;
		if ( ! $key && Registry::get( 'attr:' . $old ) ) {
			$key = 'attr:' . $old;
		}
		$col = $key ? Registry::get( $key ) : null;
		if ( ! $col || ! $op ) {
			return null;
		}
		// An operator this column's kind does not have would fail the whole search later.
		$kind = \NexusBulkEdit\Search\QueryBuilder::kind( $col );
		if ( ! $kind || ! in_array( $op, \NexusBulkEdit\Search\QueryBuilder::OPERATORS[ $kind ], true ) ) {
			return null;
		}
		$values = array_values( array_filter( (array) ( $row['select'] ?? array() ), 'strlen' ) );
		// The old editor stored taxonomy choices as slugs; this one uses term IDs.
		if ( 'tax' === $col['src'] ) {
			$ids = array();
			foreach ( $values as $slug ) {
				$term = get_term_by( 'slug', $slug, $col['ref'] );
				if ( $term ) {
					$ids[] = (string) $term->term_id;
				}
			}
			$values = $ids;
		}
		return array(
			'type'   => 'rule',
			'field'  => $key,
			'op'     => $op,
			'value'  => (string) ( $row['value'] ?? '' ),
			'value2' => (string) ( $row['value2'] ?? '' ),
			'values' => $values,
		);
	}

	private static function view_key( string $field ): ?string {
		if ( isset( self::VIEW_FIELDS[ $field ] ) ) {
			return Registry::get( self::VIEW_FIELDS[ $field ] ) ? self::VIEW_FIELDS[ $field ] : null;
		}
		foreach ( array( '_default_attribute_' => 'def_attr:', '_attribute_visibility_' => 'attr_vis:', 'attribute_' => 'var_attr:' ) as $prefix => $new ) {
			if ( str_starts_with( $field, $prefix ) && Registry::get( $new . substr( $field, strlen( $prefix ) ) ) ) {
				return $new . substr( $field, strlen( $prefix ) );
			}
		}
		if ( Registry::get( 'attr:' . $field ) ) {
			return 'attr:' . $field;
		}
		foreach ( Registry::all() as $key => $col ) {
			if ( in_array( $col['src'], array( 'post', 'meta' ), true ) && $col['ref'] === $field ) {
				return $key;
			}
		}
		return null;
	}
}
