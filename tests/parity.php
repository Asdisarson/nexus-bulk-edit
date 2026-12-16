<?php
defined( 'ABSPATH' ) || exit; // run only inside WordPress (tests/run.sh)
/**
 * Compares the old editor (pw-bulk-edit) with this plugin on the same data:
 * which rows each filter returns, and how long search and save take.
 * Run: tests/run.sh --wp --exec='define("WP_ADMIN",true);' eval-file tests/parity.php
 * It needs the old plugin active. Prices it changes for the save timing are put back.
 */
use NexusBulkEdit\Search\QueryBuilder;
use NexusBulkEdit\Grid\RowLoader;
use NexusBulkEdit\Save\Saver;

global $wpdb, $pwbe_sql_builder;
if ( ! class_exists( 'PWBE_SQL_Builder' ) ) {
	echo "The old plugin is not loaded (is it active, and was WP_ADMIN defined?).\n";
	return;
}
$old = $pwbe_sql_builder ?: new PWBE_SQL_Builder();
$new = new QueryBuilder();

$cat   = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => true, 'number' => 1, 'orderby' => 'count', 'order' => 'DESC' ) )[0];
// Any attribute taxonomy that is in use (the shop's own differ from the seed data's).
$color     = null;
$color_tax = '';
foreach ( wc_get_attribute_taxonomy_names() as $attribute_taxonomy ) {
	$found = get_terms( array( 'taxonomy' => $attribute_taxonomy, 'hide_empty' => true, 'number' => 1, 'orderby' => 'count', 'order' => 'DESC' ) );
	if ( is_array( $found ) && $found ) {
		$color     = $found[0];
		$color_tax = $attribute_taxonomy;
		break;
	}
}

$rule  = static fn( $f, $op, $v = '', $vs = array(), $v2 = '' ) => array( 'type' => 'rule', 'field' => $f, 'op' => $op, 'value' => $v, 'value2' => $v2, 'values' => $vs );
$group = static fn( $items, $join = 'and' ) => array( 'type' => 'group', 'join' => $join, 'items' => $items );

/** Old form rows: [name, type, value, value2, selects]; a nested group is ['group', 'pwbe_or', rows]. */
$old_form = static function ( array $rows, string $main = 'pwbe_and', bool $show_all = false ) {
	$post  = array( 'main_group_type' => $main, 'order_by' => 'post_title', 'order_by_desc' => '', 'row' => array() );
	$write = static function ( array $rows, int $index, string $suffix ) use ( &$write, &$post ) {
		foreach ( $rows as $i => $row ) {
			if ( 'group' === $row[0] ) {
				$post['row'][]                               = 'group';
				$post[ $index . 'filter_name' . $suffix ]  = $row[1];
				$post[ $index . 'filter_type' . $suffix ]  = '';
				++$index;
				$write( $row[2], $index, $suffix . '-' . $i );
				continue;
			}
			$post['row'][]                               = '';
			$post[ $index . 'filter_name' . $suffix ]   = $row[0];
			$post[ $index . 'filter_type' . $suffix ]   = $row[1];
			if ( ! empty( $row[4] ) ) {
				// A choice row posts only its select; a text input would take precedence over it.
				$post[ $index . 'filter_select' . $suffix ] = $row[4];
			} else {
				$post[ $index . 'filter_value' . $suffix ]  = $row[2] ?? '';
				$post[ $index . 'filter_value2' . $suffix ] = $row[3] ?? '';
			}
			++$index;
		}
	};
	$write( $rows, 0, '-0' );
	if ( ! $post['row'] ) {
		// The old screen always posts at least one (empty) row; with none its SQL is malformed.
		$post['row'][] = '';
	}
	if ( $show_all ) {
		$post['show_all_variations'] = 'on';
	}
	return $post;
};

$cases = array(
	'no filter'                       => array( array(), $group( array() ) ),
	'name contains "bók"'             => array( array( array( 'post_title', 'contains', 'bók' ) ), $group( array( $rule( 'name', 'contains', 'bók' ) ) ) ),
	'name begins with "Gl"'           => array( array( array( 'post_title', 'begins with', 'Gl' ) ), $group( array( $rule( 'name', 'begins', 'Gl' ) ) ) ),
	'regular price > 20000'           => array( array( array( 'regular_price', 'is greater than', '20000' ) ), $group( array( $rule( 'regular_price', 'gt', '20000' ) ) ) ),
	'regular price 5000 to 10000'     => array( array( array( 'regular_price', 'is in the range', '5000', '10000' ) ), $group( array( $rule( 'regular_price', 'between', '5000', array(), '10000' ) ) ) ),
	'sale price is not empty'         => array( array( array( 'sale_price', 'is not empty' ) ), $group( array( $rule( 'sale_price', 'not_empty' ) ) ) ),
	'sale price is empty'             => array( array( array( 'sale_price', 'is empty' ) ), $group( array( $rule( 'sale_price', 'empty' ) ) ) ),
	'sku contains "1"'                => array( array( array( 'sku', 'contains', '1' ) ), $group( array( $rule( 'sku', 'contains', '1' ) ) ) ),
	'status is draft'                 => array( array( array( 'post_status', 'is any of', '', '', array( 'draft' ) ) ), $group( array( $rule( 'status', 'any', '', array( 'draft' ) ) ) ) ),
	'status is not draft or pending'  => array( array( array( 'post_status', 'is none of', '', '', array( 'draft', 'pending' ) ) ), $group( array( $rule( 'status', 'none', '', array( 'draft', 'pending' ) ) ) ) ),
	'category is any of'              => array( array( array( 'categories', 'is any of', '', '', array( $cat->slug ) ) ), $group( array( $rule( 'categories', 'any', '', array( (string) $cat->term_id ) ) ) ) ),
	'category is none of'             => array( array( array( 'categories', 'is none of', '', '', array( $cat->slug ) ) ), $group( array( $rule( 'categories', 'none', '', array( (string) $cat->term_id ) ) ) ) ),
	'type is variable'                => array( array( array( 'product_type', 'is any of', '', '', array( 'variable' ) ) ), $group( array( $rule( 'type', 'any', '', array( 'variable' ) ) ) ) ),
	'type is simple'                  => array( array( array( 'product_type', 'is any of', '', '', array( 'simple' ) ) ), $group( array( $rule( 'type', 'any', '', array( 'simple' ) ) ) ) ),
	'stock status out of stock'       => array( array( array( 'stock_status', 'is any of', '', '', array( 'outofstock' ) ) ), $group( array( $rule( 'stock_status', 'any', '', array( 'outofstock' ) ) ) ) ),
	'image is set'                    => array( array( array( 'thumbnail_id', 'is set' ) ), $group( array( $rule( 'image', 'set' ) ) ) ),
	'image is not set'                => array( array( array( 'thumbnail_id', 'is not set' ) ), $group( array( $rule( 'image', 'not_set' ) ) ) ),
	'featured is checked'             => array( array( array( 'meta__featured', 'is checked' ) ), $group( array( $rule( 'featured', 'checked' ) ) ) ),
	'name OR price (any)'             => array( array( array( 'post_title', 'contains', 'bók' ), array( 'regular_price', 'is less than', '3000' ) ), $group( array( $rule( 'name', 'contains', 'bók' ), $rule( 'regular_price', 'lt', '3000' ) ), 'or' ), 'pwbe_or' ),
	'nested (draft OR >20000) AND name' => array(
		array( array( 'group', 'pwbe_or', array( array( 'post_status', 'is any of', '', '', array( 'draft' ) ), array( 'regular_price', 'is greater than', '20000' ) ) ), array( 'post_title', 'contains', 'a' ) ),
		$group( array( $group( array( $rule( 'status', 'any', '', array( 'draft' ) ), $rule( 'regular_price', 'gt', '20000' ) ), 'or' ), $rule( 'name', 'contains', 'a' ) ) ),
	),
	'type is variable, show all variations' => array( array( array( 'product_type', 'is any of', '', '', array( 'variable' ) ) ), $group( array( $rule( 'type', 'any', '', array( 'variable' ) ) ) ), 'pwbe_and', true ),
);
if ( $color ) {
	$cases[ 'attribute ' . $color_tax . ' is any of' ] = array( array( array( $color_tax, 'is any of', '', '', array( $color->slug ) ) ), $group( array( $rule( 'attr:' . $color_tax, 'any', '', array( $color->slug ) ) ) ) );
}
// Known, intended differences (see the map's "Decisions so far").
$expected_to_differ = array(
	'catalog visibility hidden OR name (old lists every variation)' => array(
		array( array( 'catalog_visibility', 'is any of', '', '', array( 'hidden' ) ), array( 'post_title', 'contains', 'zzzz-no-such-name' ) ),
		$group( array( $rule( 'visibility', 'any', '', array( 'hidden' ) ), $rule( 'name', 'contains', 'zzzz-no-such-name' ) ), 'or' ),
		'pwbe_or',
	),
);

$run_old = static function ( array $post ) use ( $old ) {
	$_POST  = $post;
	$start  = microtime( true );
	$result = $old->get_products( $post );
	$ids    = array();
	if ( $result ) {
		while ( $row = PWBE_DB::fetch_object( $result ) ) {
			$ids[] = (int) $row->post_id;
		}
		PWBE_DB::free_result( $result );
	}
	return array( $ids, ( microtime( true ) - $start ) * 1000 );
};
$run_new = static function ( array $filter, bool $show_all ) use ( $new ) {
	$start  = microtime( true );
	$result = $new->search( array( 'filter' => $filter, 'show_all_variations' => $show_all ) );
	return array( $result['ids'], ( microtime( true ) - $start ) * 1000 );
};

$fail      = 0;
$old_total = 0;
$new_total = 0;
printf( "%-40s %6s %6s  %8s %8s  %s\n", 'filter', 'old', 'new', 'old ms', 'new ms', 'same rows' );
foreach ( array( 'match' => $cases, 'differ' => $expected_to_differ ) as $kind => $set ) {
	foreach ( $set as $name => $case ) {
		list( $old_ids, $old_ms ) = $run_old( $old_form( $case[0], $case[2] ?? 'pwbe_and', $case[3] ?? false ) );
		list( $new_ids, $new_ms ) = $run_new( $case[1], $case[3] ?? false );
		$a = $old_ids;
		$b = $new_ids;
		sort( $a );
		sort( $b );
		$same = $a === $b;
		if ( 'match' === $kind ) {
			$old_total += $old_ms;
			$new_total += $new_ms;
			if ( ! $same ) {
				++$fail;
			}
		}
		$verdict = 'match' === $kind ? ( $same ? 'yes' : 'NO  only-old=' . count( array_diff( $a, $b ) ) . ' only-new=' . count( array_diff( $b, $a ) ) ) : ( $same ? 'yes (difference expected!)' : 'no, as intended' );
		printf( "%-40s %6d %6d  %8.1f %8.1f  %s\n", mb_strimwidth( $name, 0, 40 ), count( $old_ids ), count( $new_ids ), $old_ms, $new_ms, $verdict );
	}
}
// The shop's own saved filters, run as saved by the old editor and as converted by this one.
$saved = $wpdb->get_results( "SELECT post_title, post_content FROM {$wpdb->posts} WHERE post_type = 'pwbe_filter' AND post_status <> 'trash' ORDER BY post_title" );
foreach ( (array) $saved as $filter_post ) {
	$form = json_decode( $filter_post->post_content, true );
	if ( ! is_array( $form ) ) {
		continue;
	}
	$post = array();
	foreach ( $form as $entry ) {
		$name = (string) ( $entry['name'] ?? '' );
		if ( str_ends_with( $name, '[]' ) ) {
			$post[ substr( $name, 0, -2 ) ][] = $entry['value'];
		} else {
			$post[ $name ] = $entry['value'];
		}
	}
	$skipped = 0;
	$state   = NexusBulkEdit\Import\LegacyImport::convert_filter( $form, $skipped );
	list( $old_ids, $old_ms ) = $run_old( $post );
	$start   = microtime( true );
	$new_ids = $new->search( $state )['ids'];
	$new_ms  = ( microtime( true ) - $start ) * 1000;
	$a = $old_ids;
	$b = $new_ids;
	sort( $a );
	sort( $b );
	if ( $a !== $b ) {
		++$fail;
	}
	printf( "%-40s %6d %6d  %8.1f %8.1f  %s\n", mb_strimwidth( 'saved: ' . $filter_post->post_title, 0, 40 ), count( $old_ids ), count( $new_ids ), $old_ms, $new_ms, $a === $b ? 'yes' : 'NO  only-old=' . count( array_diff( $a, $b ) ) . ' only-new=' . count( array_diff( $b, $a ) ) . ( $skipped ? " (rules skipped: {$skipped})" : '' ) );
}
$_POST = array();
printf( "\nSEARCH QUERY TOTAL (matching cases): old %.0f ms, new %.0f ms (%.1fx)\n", $old_total, $new_total, $old_total / max( 0.001, $new_total ) );

// What a search costs end to end: the old editor loads every row's data before it can draw; this one loads the first 200.
list( $all_ids ) = $run_old( $old_form( array() ) );
$start  = microtime( true );
$result = $old->get_products( $old_form( array() ) );
$shown  = 0;
while ( ( $GLOBALS['pwbe_product'] = PWBE_DB::fetch_object( $result ) ) && $shown < 1001 ) {
	$old->load_extended_pwbe_product_data();
	++$shown;
}
PWBE_DB::free_result( $result );
$old_load = ( microtime( true ) - $start ) * 1000;
wp_cache_flush();
$start  = microtime( true );
$found  = $new->search( array() );
$loaded = ( new RowLoader() )->load( array_slice( $found['ids'], 0, 200 ) );
wp_json_encode( $loaded );
$new_load = ( microtime( true ) - $start ) * 1000;
printf( "SEARCH + ROW DATA (no HTML): old %.0f ms for %d rows, new %.0f ms for the first %d of %d rows (%.1fx)\n", $old_load, $shown, $new_load, count( $loaded['rows'] ), count( $found['ids'] ), $old_load / max( 0.001, $new_load ) );

// Save: raise the regular price of 200 variations by 1, then put it back.
// Variations where the shop has them, otherwise simple products.
$targets = $wpdb->get_results( "SELECT p.ID, p.post_parent, p.post_type, m.meta_value AS price FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_regular_price' WHERE p.post_type IN ('product','product_variation') AND p.post_status = 'publish' AND m.meta_value <> '' AND m.meta_value REGEXP '^[0-9]+$' ORDER BY p.post_type DESC, p.ID LIMIT 200" );
require_once WP_PLUGIN_DIR . '/pw-bulk-edit/includes/save-products.php';
$fields = array();
foreach ( $targets as $t ) {
	$fields[] = array( 'post_id' => $t->ID, 'parent_post_id' => $t->post_parent ?: $t->ID, 'product_type' => 'product_variation' === $t->post_type ? 'variation' : 'simple', 'field' => '_regular_price', 'value' => (string) ( (float) $t->price + 1 ), 'old_value' => $t->price, 'display_name' => 'Regular price' );
}
$start = microtime( true );
foreach ( array_chunk( $fields, 25 ) as $chunk ) {
	( new PWBE_Save_Products() )->save( $chunk );
}
$old_save = ( microtime( true ) - $start ) * 1000;

$changes = array();
foreach ( $targets as $t ) {
	$changes[] = array( 'id' => (int) $t->ID, 'fields' => array( 'regular_price' => $t->price ) );
}
$start  = microtime( true );
$errors = array();
foreach ( array_chunk( $changes, 50 ) as $chunk ) {
	$errors += ( new Saver() )->save( $chunk )['errors'];
}
$new_save = ( microtime( true ) - $start ) * 1000;
$restored = 0;
foreach ( $targets as $t ) {
	clean_post_cache( $t->ID );
	if ( (string) get_post_meta( $t->ID, '_regular_price', true ) === (string) $t->price ) {
		++$restored;
	}
}
printf( "SAVE %d prices (server work only, no HTTP): old %.0f ms, new %.0f ms (%.1fx); save errors: %d; prices back to their original value: %d of %d\n", count( $targets ), $old_save, $new_save, $old_save / max( 0.001, $new_save ), count( $errors ), $restored, count( $targets ) );
echo "\nPARITY: " . ( $fail ? "{$fail} filters returned different rows" : 'every filter returned the same rows' ) . "\n";
