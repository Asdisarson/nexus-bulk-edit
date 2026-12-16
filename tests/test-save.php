<?php
defined( 'ABSPATH' ) || exit; // run only inside WordPress (tests/run.sh)
require __DIR__ . '/lib.php';
use NexusBulkEdit\Save\Saver;
use NexusBulkEdit\Grid\RowLoader;
use NexusBulkEdit\Columns\Options;
use NexusBulkEdit\Columns\Registry;

global $wpdb;
$saver = new Saver();
$load  = static function ( int $id ) {
	clean_post_cache( $id );
	$rows = ( new RowLoader() )->load( array( $id ) )['rows'];
	return $rows ? $rows[0]['v'] : null;
};
$save = static fn( int $id, array $fields, array $opt = array() ) => $saver->save( array( array( 'id' => $id, 'fields' => $fields ) ), $opt );

// Throwaway fixtures.
$cat = wp_insert_term( 'NBE test cat ' . wp_generate_password( 6, false ), 'product_cat' );
$tag = wp_insert_term( 'NBE test tag ' . wp_generate_password( 6, false ), 'product_tag' );
$simple = new WC_Product_Simple();
$simple->set_name( 'NBE test simple' );
$simple->set_regular_price( '100' );
$simple->set_status( 'draft' );
$sid = $simple->save();

// Any attribute taxonomy with at least two values will do.
$attr_tax = '';
$terms    = array();
foreach ( wc_get_attribute_taxonomy_names() as $candidate ) {
	$found = get_terms( array( 'taxonomy' => $candidate, 'hide_empty' => false, 'number' => 3 ) );
	if ( is_array( $found ) && count( $found ) >= 2 ) {
		$attr_tax = $candidate;
		$terms    = $found;
		break;
	}
}
$slugs    = wp_list_pluck( $terms, 'slug' );
$variable = new WC_Product_Variable();
$variable->set_name( 'NBE test variable' );
$variable->set_status( 'draft' );
$vid = $variable->save();
$cleanup = array( $sid, $vid );

try {
	$updates = 0;
	$counter = static function () use ( &$updates ) { ++$updates; };
	add_action( 'woocommerce_update_product', $counter );

	$r = $save( $sid, array(
		'name'              => 'NBE renamed <script>x</script>',
		'regular_price'     => '250.50',
		'sale_price'        => '199',
		'sale_from'         => '2026-01-10',
		'sale_to'           => '2027-01-20',
		'sku'               => 'NBE-SKU-' . $sid,
		'description'       => '<p>Hello</p>',
		'short_description' => 'Short',
		'categories'        => array( $cat['term_id'], 99999999 ),
		'tags'              => array( $tag['term_id'] ),
		'weight'            => '1.5',
		'manage_stock'      => 'yes',
		'stock'             => '7',
		'backorders'        => 'notify',
		'sold_individually' => 'yes',
		'virtual'           => 'yes',
		'featured'          => 'yes',
		'visibility'        => 'hidden',
		'slug'              => 'NBE Test Slug ÞÆ',
		'menu_order'        => '5',
		'reviews'           => 'no',
		'purchase_note'     => 'Thanks',
		'status'            => 'private',
	) );
	remove_action( 'woocommerce_update_product', $counter );
	NBE_T::same( array(), $r['errors'], 'simple save has no errors' );
	NBE_T::same( 1, $updates, 'update hook fires once per product' );

	$v = $load( $sid );
	NBE_T::same( 'NBE renamed', $v['name'], 'name saved, script stripped' );
	NBE_T::same( 250.5, (float) $v['regular_price'], 'regular price saved' );
	NBE_T::same( '199', $v['sale_price'], 'sale price' );
	NBE_T::same( '2026-01-10', $v['sale_from'], 'sale start' );
	NBE_T::same( '2027-01-20', $v['sale_to'], 'sale end' );
	NBE_T::same( 'NBE-SKU-' . $sid, $v['sku'], 'sku' );
	NBE_T::same( array( (int) $cat['term_id'] ), $v['categories'], 'categories (unknown id dropped)' );
	NBE_T::same( array( (int) $tag['term_id'] ), $v['tags'], 'tags' );
	NBE_T::same( '1.5', $v['weight'], 'weight' );
	NBE_T::same( 'yes', $v['manage_stock'], 'manage stock' );
	NBE_T::same( '7', $v['stock'], 'stock' );
	NBE_T::same( 'notify', $v['backorders'], 'backorders' );
	NBE_T::same( 'yes', $v['sold_individually'], 'sold individually' );
	NBE_T::same( 'yes', $v['virtual'], 'virtual' );
	NBE_T::same( 'yes', $v['featured'], 'featured' );
	NBE_T::same( 'hidden', $v['visibility'], 'visibility' );
	NBE_T::same( sanitize_title( 'NBE Test Slug ÞÆ' ), $v['slug'], 'slug sanitised' );
	NBE_T::same( '5', $v['menu_order'], 'menu order' );
	NBE_T::same( 'no', $v['reviews'], 'reviews' );
	NBE_T::same( 'private', $v['status'], 'status' );

	// WooCommerce's own tables stayed in step.
	$lookup = $wpdb->get_row( $wpdb->prepare( "SELECT sku, stock_quantity, min_price FROM {$wpdb->prefix}wc_product_meta_lookup WHERE product_id = %d", $sid ) );
	NBE_T::same( 'NBE-SKU-' . $sid, $lookup->sku ?? null, 'lookup table has the sku' );
	NBE_T::same( 7.0, (float) ( $lookup->stock_quantity ?? 0 ), 'lookup table has the stock' );
	NBE_T::same( 199.0, (float) ( $lookup->min_price ?? 0 ), 'lookup table has the active price' );
	NBE_T::same( '199', (string) get_post_meta( $sid, '_price', true ), 'active price meta follows the sale price' );

	// Clearing values.
	$save( $sid, array( 'sale_price' => '', 'sale_to' => '', 'categories' => array(), 'stock' => '', 'manage_stock' => 'no' ) );
	$v = $load( $sid );
	NBE_T::same( '', $v['sale_price'], 'sale price cleared' );
	NBE_T::same( '', $v['sale_to'], 'sale end cleared' );
	NBE_T::same( '250.5', (string) (float) get_post_meta( $sid, '_price', true ), 'active price falls back to regular' );

	// Refusals.
	NBE_T::ok( isset( $save( $sid, array( 'id' => '5' ) )['errors'][ $sid ] ), 'readonly column refused' );
	NBE_T::ok( isset( $save( $sid, array( 'nope' => 'x' ) )['errors'][ $sid ] ), 'unknown column refused' );
	NBE_T::ok( isset( $save( $sid, array( 'status' => 'bogus' ) )['errors'][ $sid ] ), 'invalid choice refused' );
	NBE_T::ok( isset( $save( $sid, array( 'regular_price' => 'abc' ) )['errors'][ $sid ] ), 'non-numeric price refused' );
	NBE_T::ok( isset( $save( $sid, array( 'regular_price' => '1 250,50' ) )['errors'][ $sid ] ), 'ambiguous number refused, not guessed' );
	NBE_T::same( 250.5, (float) $load( $sid )['regular_price'], 'price unchanged after refusals' );
	NBE_T::ok( isset( $save( $sid, array( 'variation_description' => 'x' ) )['errors'][ $sid ] ), 'variation-only column refused on a product' );
	$r = $save( $sid, array( 'name' => 'Should not stick', 'status' => 'bogus' ) );
	NBE_T::same( 'NBE renamed', $load( $sid )['name'], 'a refused row writes nothing' );
	$dupe = new WC_Product_Simple();
	$dupe->set_name( 'NBE dupe' );
	$dupe->set_sku( 'NBE-DUPE-' . $sid );
	$cleanup[] = $dupe->save();
	NBE_T::ok( isset( $save( $sid, array( 'sku' => 'NBE-DUPE-' . $sid ) )['errors'][ $sid ] ), 'duplicate sku reported' );

	// Permissions.
	$uid = get_current_user_id();
	wp_set_current_user( 0 );
	NBE_T::ok( isset( $save( $sid, array( 'name' => 'anon' ) )['errors'][ $sid ] ), 'logged-out save refused' );
	wp_set_current_user( $uid );

	// Type change, then attributes with auto-created variations.
	$save( $sid, array( 'type' => 'external' ) );
	NBE_T::same( 'external', $load( $sid )['type'], 'type changed' );
	$r = $save( $sid, array( 'product_url' => 'https://example.com/x', 'button_text' => 'Buy' ) );
	NBE_T::same( 'https://example.com/x', $load( $sid )['product_url'], 'external url' );

	if ( count( $slugs ) >= 2 && Registry::get( 'attr:' . $attr_tax ) ) {
		$r = $save( $vid, array( 'attr:' . $attr_tax => array( $slugs[0], $slugs[1] ) ), array( 'auto_create' => true ) );
		NBE_T::same( array(), $r['errors'], 'attribute save has no errors' );
		NBE_T::same( 2, count( $r['created'] ), 'two variations created' );
		$v = $load( $vid );
		$want = array( $slugs[0], $slugs[1] );
		sort( $want );
		NBE_T::same( $want, $v[ 'attr:' . $attr_tax ], 'attribute values saved' );
		NBE_T::same( 'yes', $v[ 'attr_vis:' . $attr_tax ], 'new attribute is visible' );
		$r2 = $save( $vid, array( 'attr:' . $attr_tax => array( $slugs[0], $slugs[1] ) ), array( 'auto_create' => true ) );
		NBE_T::same( 0, count( $r2['created'] ), 'no duplicates on a second save' );

		$child = (int) $r['created'][0];
		$r = $save( $child, array( 'regular_price' => '500', 'sku' => 'NBE-VAR-' . $child, 'variation_description' => 'Var text', 'stock_status' => 'outofstock' ) );
		NBE_T::same( array(), $r['errors'], 'variation save has no errors' );
		$cv = $load( $child );
		NBE_T::same( '500', $cv['regular_price'], 'variation price' );
		NBE_T::same( 'Var text', $cv['variation_description'], 'variation description' );
		NBE_T::same( 'outofstock', $cv['stock_status'], 'variation stock status' );
		NBE_T::same( 'NBE test variable', $cv['name'], 'variation row shows parent name' );
		NBE_T::ok( isset( $save( $child, array( 'name' => 'x' ) )['errors'][ $child ] ), 'product-only column refused on a variation' );
		NBE_T::ok( isset( $save( $vid, array( 'regular_price' => '5' ) )['errors'][ $vid ] ), 'price refused on a variable parent' );
		NBE_T::ok( isset( $save( $child, array( 'status' => 'draft' ) )['errors'][ $child ] ), 'variation cannot be draft' );
		$save( $vid, array( 'def_attr:' . $attr_tax => $slugs[1], 'attr_vis:' . $attr_tax => 'no' ) );
		$v = $load( $vid );
		NBE_T::same( $slugs[1], $v[ 'def_attr:' . $attr_tax ], 'default attribute' );
		NBE_T::same( 'no', $v[ 'attr_vis:' . $attr_tax ], 'attribute visibility' );
		$other = $r['created'][1] ?? 0;
		$save( $child, array( 'var_attr:' . $attr_tax => $slugs[1] ) );
		NBE_T::same( $slugs[1], $load( $child )[ 'var_attr:' . $attr_tax ], 'variation attribute value' );

		// Parent price range follows its variations, with no help from the test.
		clean_post_cache( $vid );
		$range = $wpdb->get_row( $wpdb->prepare( "SELECT min_price, max_price FROM {$wpdb->prefix}wc_product_meta_lookup WHERE product_id = %d", $vid ) );
		NBE_T::same( 500.0, (float) ( $range->max_price ?? 0 ), 'variable parent lookup price follows its variation' );
		NBE_T::ok( isset( $save( $vid, array( 'name' => '' ) )['errors'][ $vid ] ), 'empty product name refused' );
		NBE_T::same( '500', (string) (float) get_post_meta( $vid, '_price', true ), 'variable parent price synced from variation' );
	}

	// A refused row keeps its old type.
	$typed = new WC_Product_Simple();
	$typed->set_name( 'NBE typed' );
	$typed_id  = $typed->save();
	$cleanup[] = $typed_id;
	$r = $save( $typed_id, array( 'type' => 'external', 'sku' => 'NBE-DUPE-' . $sid ) );
	NBE_T::ok( isset( $r['errors'][ $typed_id ] ), 'type change with a bad field is refused' );
	NBE_T::same( 'simple', $load( $typed_id )['type'], 'refused row keeps its old type' );

	// Editing an existing download file's name sticks.
	$dl_dir  = trailingslashit( wp_upload_dir()['basedir'] ) . 'woocommerce_uploads';
	$dl_path = $dl_dir . '/nbe-test.pdf';
	wp_mkdir_p( $dl_dir );
	file_put_contents( $dl_path, '%PDF-1.4 test' );
	$dl = new WC_Product_Simple();
	$dl->set_name( 'NBE download' );
	$dl->set_downloadable( true );
	$dl_id     = $dl->save();
	$cleanup[] = $dl_id;
	$file = trailingslashit( wp_upload_dir()['baseurl'] ) . 'woocommerce_uploads/nbe-test.pdf';
	$r    = $save( $dl_id, array( 'download_name' => 'Manual', 'download_file' => $file ) );
	if ( $r['errors'] ) {
		echo 'NOTE: download test skipped, WooCommerce refused the file: ' . reset( $r['errors'] ) . "\n";
	} else {
		NBE_T::same( 'Manual', $load( $dl_id )['download_name'], 'download created' );
		$r = $save( $dl_id, array( 'download_name' => 'Guide' ) );
		NBE_T::same( array(), $r['errors'], 'download rename has no errors' );
		NBE_T::same( 'Guide', $load( $dl_id )['download_name'], 'existing download renamed' );
		NBE_T::same( $file, $load( $dl_id )['download_file'], 'download file kept' );
		NBE_T::ok( isset( $save( $dl_id, array( 'download_file' => '' ) )['errors'][ $dl_id ] ), 'a name without a file is refused' );
		$save( $dl_id, array( 'download_file' => '', 'download_name' => '' ) );
		NBE_T::same( '', $load( $dl_id )['download_file'], 'download removed when both are cleared' );
	}
	@unlink( $dl_path );

	// Up-sells and cross-sells by SKU or #ID.
	$r = $save( $typed_id, array( 'upsells' => 'NBE-DUPE-' . $sid . ', #' . $dl_id, 'cross_sells' => (string) $dl_id ) );
	NBE_T::same( array(), $r['errors'], 'linked products saved' );
	NBE_T::same( 'NBE-DUPE-' . $sid . ', #' . $dl_id, $load( $typed_id )['upsells'], 'up-sells read back as SKU or #ID' );
	NBE_T::same( array( $dl_id ), wc_get_product( $typed_id )->get_cross_sell_ids(), 'cross-sells stored as IDs' );
	NBE_T::ok( isset( $save( $typed_id, array( 'upsells' => 'no-such-sku-xyz' ) )['errors'][ $typed_id ] ), 'unknown linked product refused' );
	$save( $typed_id, array( 'upsells' => '' ) );
	NBE_T::same( '', $load( $typed_id )['upsells'], 'up-sells cleared' );

	// "Published" publishes, also when the product was scheduled for a later date.
	$later = new WC_Product_Simple();
	$later->set_name( 'NBE scheduled' );
	$later->set_status( 'future' );
	$later->set_date_created( time() + YEAR_IN_SECONDS );
	$lid       = $later->save();
	$cleanup[] = $lid;
	NBE_T::same( 'future', get_post_status( $lid ), 'fixture is scheduled' );
	$r = $save( $lid, array( 'status' => 'publish' ) );
	clean_post_cache( $lid );
	NBE_T::same( 'publish', get_post_status( $lid ), 'a scheduled product set to Published is published' );
	NBE_T::ok( strtotime( get_post( $lid )->post_date_gmt . ' UTC' ) <= time() + 5, 'its publish date is now, not later' );
	foreach ( array( 'draft', 'pending', 'private' ) as $from ) {
		$save( $lid, array( 'status' => $from ) );
		$save( $lid, array( 'status' => 'publish' ) );
		clean_post_cache( $lid );
		NBE_T::same( 'publish', get_post_status( $lid ), "{$from} to Published is published" );
	}
	wp_trash_post( $lid );
	$r = $save( $lid, array( 'status' => 'publish' ) );
	clean_post_cache( $lid );
	NBE_T::same( 'publish', get_post_status( $lid ), 'a trashed product set to Published is restored and published' );
	// Asking for a later date together with Published is a schedule, as in WordPress itself.
	$save( $lid, array( 'status' => 'publish', 'date_created' => gmdate( 'Y-m-d H:i:s', time() + YEAR_IN_SECONDS ) ) );
	clean_post_cache( $lid );
	NBE_T::same( 'future', get_post_status( $lid ), 'Published with a later date typed in the same save is scheduled' );

	// Rights that WordPress asks for on its own screens are asked for here too.
	$me   = get_current_user_id();
	$caps = array( 'read' => true, 'edit_products' => true, 'edit_others_products' => true, 'edit_published_products' => true, 'edit_private_products' => true, 'read_private_products' => true, 'delete_products' => true );
	add_role( 'nbe_test_limited', 'NBE test limited', $caps );
	$limited = wp_insert_user( array( 'user_login' => 'nbe_test_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'nbe_test_limited' ) );
	$draft   = new WC_Product_Simple();
	$draft->set_name( 'NBE rights' );
	$draft->set_status( 'draft' );
	$did       = $draft->save();
	$cleanup[] = $did;
	wp_set_current_user( $limited );
	NBE_T::ok( empty( $save( $did, array( 'name' => 'NBE rights 2' ) )['errors'] ), 'limited user can edit a name' );
	NBE_T::ok( isset( $save( $did, array( 'status' => 'publish' ) )['errors'][ $did ] ), 'no publish right: Published refused' );
	NBE_T::ok( ! in_array( 'future', Options::values( 'statuses' ), true ) && isset( $save( $did, array( 'status' => 'future' ) )['errors'][ $did ] ), 'Scheduled is not a status anyone can pick' );
	get_role( 'nbe_test_limited' )->remove_cap( 'edit_private_products' );
	wp_set_current_user( 0 );
	clean_user_cache( $limited );
	wp_set_current_user( $limited ); // read the role again
	NBE_T::same( false, current_user_can( 'edit_private_products' ), 'fixture: the private right is gone' );
	NBE_T::ok( isset( $save( $did, array( 'status' => 'private' ) )['errors'][ $did ] ), 'no private right: Private refused' );
	NBE_T::ok( isset( $save( $did, array( 'categories' => array( $cat['term_id'] ) ) )['errors'][ $did ] ), 'no assign right: category change refused' );
	NBE_T::ok( isset( $save( $did, array( 'tags' => array( $tag['term_id'] ) ) )['errors'][ $did ] ), 'no assign right: tag change refused' );
	wp_set_current_user( $me );
	NBE_T::same( 'draft', get_post_status( $did ), 'still a draft after the refusals' );
	NBE_T::same( array(), wc_get_product( $did )->get_tag_ids(), 'no tag was written' );

	// Trash keeps the post; delete removes it.
	$trash_me = new WC_Product_Simple();
	$trash_me->set_name( 'NBE trash me' );
	$tid       = $trash_me->save();
	$cleanup[] = $tid;
	$r = $save( $tid, array( 'status' => 'trash' ) );
	NBE_T::same( array( $tid ), $r['deleted'], 'trash reported as removed from the list' );
	NBE_T::same( 'trash', get_post_status( $tid ), 'product is in the trash, not gone' );

	// Delete.
	$r = $save( $sid, array( 'status' => Options::DELETE ) );
	NBE_T::same( array( $sid ), $r['deleted'], 'delete reported' );
	NBE_T::same( null, get_post( $sid ), 'product is gone' );
} finally {
	wp_set_current_user( $me ?? get_current_user_id() );
	if ( ! empty( $limited ) && ! is_wp_error( $limited ) ) {
		wp_delete_user( $limited );
	}
	remove_role( 'nbe_test_limited' );
	foreach ( $cleanup as $id ) {
		$p = wc_get_product( $id );
		if ( $p ) {
			$p->delete( true );
		}
	}
	wp_delete_term( $cat['term_id'], 'product_cat' );
	wp_delete_term( $tag['term_id'], 'product_tag' );
	NexusBulkEdit\Columns\Attributes::flush();
}
NBE_T::done();
