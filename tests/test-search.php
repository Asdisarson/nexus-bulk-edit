<?php
defined( 'ABSPATH' ) || exit; // run only inside WordPress (tests/run.sh)
require __DIR__ . '/lib.php';
use NexusBulkEdit\Search\QueryBuilder;
use NexusBulkEdit\Columns\Registry;

global $wpdb;
$qb    = new QueryBuilder();
$group = static fn( array $items, string $join = 'and' ) => array( 'type' => 'group', 'join' => $join, 'items' => $items );
$rule  = static fn( string $field, string $op, $value = '', array $values = array(), $value2 = '' ) => array( 'type' => 'rule', 'field' => $field, 'op' => $op, 'value' => $value, 'value2' => $value2, 'values' => $values );
$run   = static fn( array $filter, array $extra = array() ) => $qb->search( array( 'filter' => $filter ) + $extra );

// Oracle: every product and variation, loaded the slow, obviously-correct way.
$products   = array();
$variations = array();
foreach ( $wpdb->get_results( "SELECT ID, post_type, post_parent, post_title, post_status FROM {$wpdb->posts} WHERE post_type IN ('product','product_variation') AND post_status <> 'auto-draft'" ) as $p ) {
	$row = array(
		'id'     => (int) $p->ID,
		'parent' => (int) $p->post_parent,
		'title'  => $p->post_title,
		'status' => $p->post_status,
		'sku'    => (string) get_post_meta( $p->ID, '_sku', true ),
		'price'  => (string) get_post_meta( $p->ID, '_regular_price', true ),
		'sale'   => (string) get_post_meta( $p->ID, '_sale_price', true ),
		'thumb'  => (string) get_post_meta( $p->ID, '_thumbnail_id', true ),
		'manage' => (string) get_post_meta( $p->ID, '_manage_stock', true ),
	);
	if ( 'product' === $p->post_type ) {
		$row['type'] = (string) ( wp_get_object_terms( $p->ID, 'product_type', array( 'fields' => 'slugs' ) )[0] ?? '' );
		$row['cats'] = array_map( 'intval', wp_get_object_terms( $p->ID, 'product_cat', array( 'fields' => 'ids' ) ) );
		$row['vis']  = wp_get_object_terms( $p->ID, 'product_visibility', array( 'fields' => 'slugs' ) );
		$products[ $row['id'] ] = $row;
	} else {
		$variations[ $row['id'] ] = $row;
	}
}
// A variation whose parent is not a variable product is never listed, but a match still lists its parent.
$orphans    = array_filter( $variations, static fn( $v ) => isset( $products[ $v['parent'] ] ) && ! in_array( $products[ $v['parent'] ]['type'], Registry::variable_types(), true ) );
$variations = array_filter( $variations, static fn( $v ) => isset( $products[ $v['parent'] ] ) && in_array( $products[ $v['parent'] ]['type'], Registry::variable_types(), true ) );

// Expected rows for a pair of predicates: products matching, plus parents of matching variations, plus those variations.
$expect = static function ( callable $on_product, callable $on_variation, bool $show_all = false ) use ( $products, $variations, $orphans ) {
	$ids = array();
	foreach ( $products as $p ) {
		if ( $on_product( $p ) ) {
			$ids[ $p['id'] ] = true;
		}
	}
	foreach ( $orphans as $v ) {
		if ( $on_variation( $v, $products[ $v['parent'] ] ) ) {
			$ids[ $v['parent'] ] = true;
		}
	}
	$kids = array();
	foreach ( $variations as $v ) {
		if ( $on_variation( $v, $products[ $v['parent'] ] ) ) {
			$ids[ $v['parent'] ] = true;
			$kids[ $v['id'] ]    = true;
		}
	}
	if ( $show_all ) {
		$kids = array();
		foreach ( $variations as $v ) {
			if ( isset( $ids[ $v['parent'] ] ) ) {
				$kids[ $v['id'] ] = true;
			}
		}
	}
	$all = array_keys( $ids + $kids );
	sort( $all );
	return $all;
};
$sorted = static function ( array $result ) {
	$ids = $result['ids'];
	sort( $ids );
	return $ids;
};

NBE_T::ok( count( $products ) > 50 && count( $variations ) > 50, 'fixture has products and variations', array( count( $products ), count( $variations ) ) );

// No filter: everything.
$all = $run( $group( array() ) );
NBE_T::same( $expect( fn() => true, fn() => true ), $sorted( $all ), 'empty filter returns everything' );
NBE_T::same( count( $products ), $all['products'], 'product count' );
NBE_T::same( count( $variations ), $all['variations'], 'variation count' );

// Variations sit directly under their parent.
$ok = true;
$current = 0;
foreach ( $all['ids'] as $i => $id ) {
	if ( 0 === $all['parents'][ $i ] ) {
		$current = $id;
	} elseif ( $all['parents'][ $i ] !== $current ) {
		$ok = false;
	}
}
NBE_T::ok( $ok, 'variations follow their parent' );

// Default sort is by name.
$names = array();
foreach ( $all['ids'] as $i => $id ) {
	if ( 0 === $all['parents'][ $i ] ) {
		$names[] = $products[ $id ]['title'];
	}
}
$copy     = $names;
$collator = new Collator( get_locale() );
usort( $copy, static fn( $a, $b ) => $collator->compare( $a, $b ) );
NBE_T::ok( array_map( 'mb_strtolower', $names ) === array_map( 'mb_strtolower', $copy ) || $names === $copy, 'default order is by name' );

// String operators on the name (variations inherit the parent's name).
$needle = mb_substr( reset( $products )['title'], 0, 3 );
$has    = static fn( $t ) => false !== mb_stripos( $t, $needle );
NBE_T::same( $expect( fn( $p ) => $has( $p['title'] ), fn( $v, $p ) => $has( $p['title'] ) ), $sorted( $run( $group( array( $rule( 'name', 'contains', $needle ) ) ) ) ), 'name contains' );
NBE_T::same( $expect( fn( $p ) => ! $has( $p['title'] ), fn( $v, $p ) => ! $has( $p['title'] ) ), $sorted( $run( $group( array( $rule( 'name', 'not_contains', $needle ) ) ) ) ), 'name does not contain' );
$begins = static fn( $t ) => 0 === mb_stripos( $t, $needle );
NBE_T::same( $expect( fn( $p ) => $begins( $p['title'] ), fn( $v, $p ) => $begins( $p['title'] ) ), $sorted( $run( $group( array( $rule( 'name', 'begins', $needle ) ) ) ) ), 'name begins with' );

// SKU is the row's own.
NBE_T::same( $expect( fn( $p ) => '' === trim( $p['sku'] ), fn( $v ) => '' === trim( $v['sku'] ) ), $sorted( $run( $group( array( $rule( 'sku', 'empty' ) ) ) ) ), 'sku is empty' );
NBE_T::same( $expect( fn( $p ) => '' !== trim( $p['sku'] ), fn( $v ) => '' !== trim( $v['sku'] ) ), $sorted( $run( $group( array( $rule( 'sku', 'not_empty' ) ) ) ) ), 'sku is not empty' );

// Numeric operators on price.
$prices = array_filter( array_map( 'floatval', array_column( $products + $variations, 'price' ) ) );
sort( $prices );
$mid = $prices[ (int) ( count( $prices ) / 2 ) ];
$gt  = static fn( $r ) => '' !== trim( $r['price'] ) && (float) $r['price'] > $mid;
$lt  = static fn( $r ) => '' !== trim( $r['price'] ) && (float) $r['price'] < $mid;
$eq  = static fn( $r ) => '' !== trim( $r['price'] ) && abs( (float) $r['price'] - $mid ) < 0.000001;
NBE_T::same( $expect( $gt, $gt ), $sorted( $run( $group( array( $rule( 'regular_price', 'gt', (string) $mid ) ) ) ) ), 'price greater than' );
NBE_T::same( $expect( $lt, $lt ), $sorted( $run( $group( array( $rule( 'regular_price', 'lt', (string) $mid ) ) ) ) ), 'price less than' );
NBE_T::same( $expect( $eq, $eq ), $sorted( $run( $group( array( $rule( 'regular_price', 'is', (string) $mid ) ) ) ) ), 'price is' );
$lo  = $prices[ (int) ( count( $prices ) / 4 ) ];
$btw = static fn( $r ) => '' !== trim( $r['price'] ) && (float) $r['price'] >= $lo && (float) $r['price'] <= $mid;
NBE_T::same( $expect( $btw, $btw ), $sorted( $run( $group( array( $rule( 'regular_price', 'between', (string) $mid, array(), (string) $lo ) ) ) ) ), 'price in range (bounds given backwards)' );
// Any child variation counts, even one whose parent is no longer a variable product.
$has_kids = array_flip( array_map( 'intval', $wpdb->get_col( "SELECT DISTINCT post_parent FROM {$wpdb->posts} WHERE post_type = 'product_variation'" ) ) );
NBE_T::same(
	$expect( fn( $p ) => '' === trim( $p['sale'] ) && ! isset( $has_kids[ $p['id'] ] ), fn( $v ) => '' === trim( $v['sale'] ) ),
	$sorted( $run( $group( array( $rule( 'sale_price', 'empty' ) ) ) ) ),
	'sale price empty skips variable parents'
);

// Status and type.
NBE_T::same( $expect( fn( $p ) => 'draft' === $p['status'], fn( $v ) => 'draft' === $v['status'] ), $sorted( $run( $group( array( $rule( 'status', 'any', '', array( 'draft' ) ) ) ) ) ), 'status is draft' );
NBE_T::same( $expect( fn( $p ) => 'draft' !== $p['status'], fn( $v ) => 'draft' !== $v['status'] ), $sorted( $run( $group( array( $rule( 'status', 'none', '', array( 'draft' ) ) ) ) ) ), 'status is not draft' );
NBE_T::same( $expect( fn( $p ) => 'variable' === $p['type'], fn() => false ), $sorted( $run( $group( array( $rule( 'type', 'any', '', array( 'variable' ) ) ) ) ) ), 'type variable lists parents only' );
NBE_T::same( $expect( fn( $p ) => 'variable' === $p['type'], fn() => false, true ), $sorted( $run( $group( array( $rule( 'type', 'any', '', array( 'variable' ) ) ) ), array( 'show_all_variations' => true ) ) ), 'show all variations adds them' );

// Categories.
$cat_counts = array_count_values( array_merge( ...array_values( array_column( $products, 'cats' ) ) ) );
arsort( $cat_counts );
$cats = array_slice( array_keys( $cat_counts ), 0, 2 );
$in   = static fn( $p ) => (bool) array_intersect( $cats, $p['cats'] );
$alln = static fn( $p ) => count( array_intersect( $cats, $p['cats'] ) ) === count( $cats );
NBE_T::same( $expect( $in, fn( $v, $p ) => $in( $p ) ), $sorted( $run( $group( array( $rule( 'categories', 'any', '', $cats ) ) ) ) ), 'category is any of' );
NBE_T::same( $expect( fn( $p ) => ! $in( $p ), fn( $v, $p ) => ! $in( $p ) ), $sorted( $run( $group( array( $rule( 'categories', 'none', '', $cats ) ) ) ) ), 'category is none of' );
NBE_T::same( $expect( $alln, fn( $v, $p ) => $alln( $p ) ), $sorted( $run( $group( array( $rule( 'categories', 'all', '', $cats ) ) ) ) ), 'category is all of' );
NBE_T::same( $expect( fn( $p ) => ! $p['cats'], fn( $v, $p ) => ! $p['cats'] ), $sorted( $run( $group( array( $rule( 'categories', 'empty' ) ) ) ) ), 'category is empty' );

// "No shipping class" (value 0) means no term at all.
$no_class = static fn( $r ) => ! wp_get_object_terms( $r['id'], 'product_shipping_class', array( 'fields' => 'ids' ) );
NBE_T::same( $expect( $no_class, $no_class ), $sorted( $run( $group( array( $rule( 'shipping_class', 'any', '', array( '0' ) ) ) ) ) ), 'shipping class: none' );
NBE_T::same( $expect( fn( $r ) => ! $no_class( $r ), fn( $r ) => ! $no_class( $r ) ), $sorted( $run( $group( array( $rule( 'shipping_class', 'none', '', array( '0' ) ) ) ) ) ), 'shipping class: not none' );

// Image, featured, visibility, boolean.
$placeholder = (string) get_option( 'woocommerce_placeholder_image', 0 );
$img         = static fn( $r ) => ! in_array( trim( $r['thumb'] ), array_filter( array( '', (int) $placeholder ? $placeholder : '' ), 'is_string' ), true );
NBE_T::same( $expect( $img, $img ), $sorted( $run( $group( array( $rule( 'image', 'set' ) ) ) ) ), 'image is set' );
NBE_T::same( $expect( fn( $r ) => ! $img( $r ), fn( $r ) => ! $img( $r ) ), $sorted( $run( $group( array( $rule( 'image', 'not_set' ) ) ) ) ), 'image is not set' );
$feat = static fn( $p ) => in_array( 'featured', $p['vis'], true );
NBE_T::same( $expect( $feat, fn( $v, $p ) => $feat( $p ) ), $sorted( $run( $group( array( $rule( 'featured', 'checked' ) ) ) ) ), 'featured is checked' );
$hidden = static fn( $p ) => in_array( 'exclude-from-catalog', $p['vis'], true ) && in_array( 'exclude-from-search', $p['vis'], true );
NBE_T::same( $expect( $hidden, fn() => false ), $sorted( $run( $group( array( $rule( 'visibility', 'any', '', array( 'hidden' ) ) ) ) ) ), 'visibility hidden' );
if ( Registry::get( 'manage_stock' ) ) {
	$man = static fn( $r ) => in_array( strtolower( trim( $r['manage'] ) ), array( 'yes', 'true', '1' ), true );
	NBE_T::same( $expect( $man, $man ), $sorted( $run( $group( array( $rule( 'manage_stock', 'checked' ) ) ) ) ), 'manage stock checked' );
}

// Nested groups: (draft OR price > mid) AND name contains.
NBE_T::same(
	$expect( fn( $p ) => ( 'draft' === $p['status'] || $gt( $p ) ) && $has( $p['title'] ), fn( $v, $p ) => ( 'draft' === $v['status'] || $gt( $v ) ) && $has( $p['title'] ) ),
	$sorted( $run( $group( array( $group( array( $rule( 'status', 'any', '', array( 'draft' ) ), $rule( 'regular_price', 'gt', (string) $mid ) ), 'or' ), $rule( 'name', 'contains', $needle ) ) ) ) ),
	'nested and/or groups'
);

// Price sort: ascending puts cheaper groups first, empties last.
$by_price = $run( $group( array() ), array( 'sort' => array( 'field' => 'regular_price', 'dir' => 'asc' ) ) );
$keys     = array();
$kid_min  = array();
foreach ( $variations as $v ) {
	if ( '' !== trim( $v['price'] ) ) {
		$kid_min[ $v['parent'] ] = min( $kid_min[ $v['parent'] ] ?? INF, (float) $v['price'] );
	}
}
foreach ( $by_price['ids'] as $i => $id ) {
	if ( 0 === $by_price['parents'][ $i ] ) {
		$keys[] = '' !== trim( $products[ $id ]['price'] ) ? (float) $products[ $id ]['price'] : ( $kid_min[ $id ] ?? INF );
	}
}
$sorted_keys = $keys;
sort( $sorted_keys );
NBE_T::same( $sorted_keys, $keys, 'price sort ascending, empties last' );

// Hostile and malformed input.
NBE_T::throws( fn() => $run( $group( array( $rule( "name' OR 1=1 -- ", 'contains', 'x' ) ) ) ), 'unknown field is refused' );
NBE_T::throws( fn() => $run( $group( array( $rule( 'name', 'UNION SELECT', 'x' ) ) ) ), 'unknown operator is refused' );
NBE_T::throws( fn() => $run( $group( array( $rule( 'regular_price', 'gt', '1; DROP TABLE x' ) ) ) ), 'non-numeric value is refused' );
NBE_T::same( array(), $run( $group( array( $rule( 'name', 'is', "x' OR '1'='1" ) ) ) )['ids'], 'quote in a value stays a value' );
NBE_T::same( array(), $run( $group( array( $rule( 'status', 'any', '', array( "publish') OR ('1'='1" ) ) ) ) )['ids'], 'quote in a list value stays a value' );
NBE_T::same( $sorted( $all ), $sorted( $run( $group( array( $rule( 'categories', 'none', '', array( '0) OR 1=1 -- ' ) ) ) ) ) ), 'non-numeric term id is dropped' );
$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" );
$run( $group( array( $rule( 'sku', 'contains', "'; DELETE FROM {$wpdb->posts}; -- " ) ) ) );
NBE_T::same( $before, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ), 'stacked statement does nothing' );

NBE_T::done();
