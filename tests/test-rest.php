<?php
defined( 'ABSPATH' ) || exit; // run only inside WordPress (tests/run.sh)
require __DIR__ . '/lib.php';
use NexusBulkEdit\Storage\Store;
use NexusBulkEdit\Import\LegacyImport;

$call = static function ( string $method, string $path, array $body = array() ) {
	$req = new WP_REST_Request( $method, '/nbe/v1' . $path );
	$req->set_header( 'Content-Type', 'application/json' );
	$req->set_body( wp_json_encode( $body ) );
	return rest_do_request( $req );
};
do_action( 'rest_api_init' );
$admin = get_current_user_id();

// Schema.
$schema = $call( 'GET', '/schema' );
NBE_T::same( 200, $schema->get_status(), 'schema loads' );
$data = $schema->get_data();
NBE_T::ok( count( $data['columns'] ) > 40, 'schema lists the columns', count( $data['columns'] ) );
NBE_T::ok( isset( $data['options']['statuses'], $data['options']['tax:product_cat'] ), 'schema has option sets' );
NBE_T::ok( isset( $data['views']['all'], $data['views']['standard'] ), 'built-in views' );

// Every route refuses a visitor and a customer.
$customer = wp_insert_user( array( 'user_login' => 'nbe_test_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'customer' ) );
$routes   = array(
	array( 'GET', '/schema' ), array( 'POST', '/search' ), array( 'POST', '/rows' ), array( 'POST', '/save' ),
	array( 'GET', '/filters' ), array( 'POST', '/filters' ), array( 'POST', '/filters/1' ), array( 'DELETE', '/filters/1' ),
	array( 'POST', '/views' ), array( 'DELETE', '/views' ), array( 'POST', '/view' ), array( 'POST', '/prefs' ), array( 'POST', '/import-legacy' ),
);
foreach ( array( 0, $customer ) as $uid ) {
	wp_set_current_user( $uid );
	foreach ( $routes as list( $m, $p ) ) {
		$status = $call( $m, $p )->get_status();
		NBE_T::ok( in_array( $status, array( 401, 403 ), true ), "{$m} {$p} refused for " . ( $uid ? 'customer' : 'visitor' ), $status );
	}
}
wp_set_current_user( $admin );
wp_delete_user( $customer );

// Search and rows.
$search = $call( 'POST', '/search', array( 'filter' => array( 'type' => 'group', 'join' => 'and', 'items' => array() ) ) )->get_data();
NBE_T::ok( count( $search['ids'] ) > 100, 'search returns rows' );
$rows = $call( 'POST', '/rows', array( 'ids' => array_slice( $search['ids'], 0, 50 ) ) )->get_data();
NBE_T::same( 50, count( $rows['rows'] ), 'rows returned for the ids asked' );
NBE_T::ok( isset( $rows['rows'][0]['v']['name'], $rows['rows'][0]['v']['regular_price'], $rows['rows'][0]['title'] ), 'row has values' );
NBE_T::same( 400, $call( 'POST', '/search', array( 'filter' => array( 'type' => 'group', 'items' => array( array( 'type' => 'rule', 'field' => 'x', 'op' => 'is' ) ) ) ) )->get_status(), 'bad filter is a 400' );
NBE_T::same( 0, count( $call( 'POST', '/rows', array( 'ids' => array( 1, "2 OR 1=1", -5 ) ) )->get_data()['rows'] ), 'non-product ids return nothing' );

// Saved filters: only this plugin's posts can be renamed or deleted.
$state = array( 'filter' => array( 'type' => 'group', 'join' => 'and', 'items' => array( array( 'type' => 'rule', 'field' => 'name', 'op' => 'contains', 'value' => 'a "quoted" \\ name', 'values' => array() ) ) ) );
$state['filter']['items'][] = array( 'type' => 'rule', 'field' => 'description', 'op' => 'contains', 'value' => '<table class="x"> & <script>', 'value2' => '', 'values' => array() );
$state['filter']['items'][0] += array( 'value2' => '' );
add_filter( 'content_save_pre', 'wp_filter_post_kses' ); // what a user without unfiltered_html gets
$saved = $call( 'POST', '/filters', array( 'name' => 'NBE test filter', 'state' => $state ) )->get_data();
remove_filter( 'content_save_pre', 'wp_filter_post_kses' );
$fid   = $saved['id'];
$found = array_values( array_filter( $saved['filters'], fn( $f ) => $f['id'] === $fid ) );
NBE_T::same( $state, $found[0]['state'] ?? null, 'filter state survives the round trip' );
$victim = wp_insert_post( array( 'post_title' => 'NBE victim page', 'post_type' => 'page', 'post_status' => 'draft' ) );
NBE_T::same( 400, $call( 'DELETE', '/filters/' . $victim )->get_status(), 'cannot delete a non-filter post' );
NBE_T::same( 400, $call( 'POST', '/filters/' . $victim, array( 'name' => 'hacked' ) )->get_status(), 'cannot rename a non-filter post' );
NBE_T::same( 400, $call( 'POST', '/filters', array( 'name' => 'x', 'state' => $state, 'id' => $victim ) )->get_status(), 'cannot overwrite a non-filter post' );
NBE_T::same( 'NBE victim page', get_post( $victim )->post_title, 'victim page untouched' );
wp_delete_post( $victim, true );
$call( 'POST', '/filters/' . $fid, array( 'name' => 'NBE renamed filter' ) );
NBE_T::same( 'NBE renamed filter', get_post( $fid )->post_title, 'filter renamed' );
$call( 'DELETE', '/filters/' . $fid );
NBE_T::same( null, get_post( $fid ), 'filter deleted' );

// Views.
$view = $call( 'POST', '/views', array( 'name' => 'NBE test view', 'hidden' => array( 'sku', 'not_a_column' ) ) )->get_data();
NBE_T::same( array( 'sku' ), $view['views']['custom:NBE test view']['hidden'] ?? null, 'view saved, unknown columns dropped' );
NBE_T::same( 'custom:NBE test view', Store::selected_view(), 'saved view becomes selected' );
$call( 'POST', '/view', array( 'id' => 'all' ) );
NBE_T::same( 'all', Store::selected_view(), 'view selection saved per user' );
$call( 'DELETE', '/views', array( 'id' => 'custom:NBE test view' ) );
NBE_T::ok( ! isset( Store::views()['custom:NBE test view'] ), 'view deleted' );
$call( 'POST', '/view', array( 'id' => 'standard' ) );

// Old saved-filter format: (name contains "abc" AND (status any draft OR price > 10)), show all variations.
$cat  = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'number' => 1 ) )[0];
$form = array(
	array( 'name' => 'main_group_type', 'value' => 'pwbe_and' ),
	array( 'name' => 'show_all_variations', 'value' => 'on' ),
	array( 'name' => 'order_by_preset', 'value' => 'newest' ),
	array( 'name' => 'row[]', 'value' => '' ),
	array( 'name' => '0filter_name-0', 'value' => 'post_title' ),
	array( 'name' => '0filter_type-0', 'value' => 'contains' ),
	array( 'name' => '0filter_value-0', 'value' => 'abc' ),
	array( 'name' => 'row[]', 'value' => 'group' ),
	array( 'name' => '1filter_name-0', 'value' => 'pwbe_or' ),
	array( 'name' => '1filter_type-0', 'value' => '' ),
	array( 'name' => 'row[]', 'value' => '' ),
	array( 'name' => '2filter_name-0-1', 'value' => 'post_status' ),
	array( 'name' => '2filter_type-0-1', 'value' => 'is any of' ),
	array( 'name' => '2filter_select-0-1[]', 'value' => 'draft' ),
	array( 'name' => 'row[]', 'value' => '' ),
	array( 'name' => '3filter_name-0-1', 'value' => 'regular_price' ),
	array( 'name' => '3filter_type-0-1', 'value' => 'is in the range' ),
	array( 'name' => '3filter_value-0-1', 'value' => '10' ),
	array( 'name' => '3filter_value2-0-1', 'value' => '20' ),
	array( 'name' => 'row[]', 'value' => '' ),
	array( 'name' => '2filter_name-0', 'value' => 'categories' ),
	array( 'name' => '2filter_type-0', 'value' => 'is none of' ),
	array( 'name' => '2filter_select-0[]', 'value' => $cat->slug ),
	array( 'name' => 'row[]', 'value' => '' ),
	array( 'name' => '3filter_name-0', 'value' => 'some_unknown_plugin_field' ),
	array( 'name' => '3filter_type-0', 'value' => 'is' ),
);
$skipped = 0;
$conv    = LegacyImport::convert_filter( $form, $skipped );
$items   = $conv['filter']['items'];
NBE_T::same( 3, count( $items ), 'old filter: three top-level items' );
NBE_T::same( array( 'name', 'contains', 'abc' ), array( $items[0]['field'], $items[0]['op'], $items[0]['value'] ), 'old filter: text rule' );
NBE_T::same( 'or', $items[1]['join'] ?? null, 'old filter: nested OR group' );
NBE_T::same( array( 'status', 'regular_price' ), array_column( $items[1]['items'] ?? array(), 'field' ), 'old filter: group children' );
NBE_T::same( array( '10', '20' ), array( $items[1]['items'][1]['value'] ?? null, $items[1]['items'][1]['value2'] ?? null ), 'old filter: range values' );
NBE_T::same( array( (string) $cat->term_id ), $items[2]['values'] ?? null, 'old filter: category slug became an id' );
NBE_T::same( 1, $skipped, 'old filter: unknown field counted as skipped' );
NBE_T::same( true, $conv['show_all_variations'], 'old filter: show all variations' );
NBE_T::same( array( 'preset' => 'newest' ), $conv['sort'], 'old filter: sort preset' );
NBE_T::same( 200, $call( 'POST', '/search', $conv )->get_status(), 'converted filter runs' );

// Only someone who may edit the whole catalogue gets in.
$full = array( 'read' => true, 'manage_woocommerce' => true, 'edit_products' => true, 'edit_others_products' => true, 'edit_private_products' => true, 'read_private_products' => true );
try {
	foreach ( array( 'edit_others_products', 'edit_private_products', 'read_private_products' ) as $missing ) {
		add_role( 'nbe_test_narrow', 'NBE test narrow', array_diff_key( $full, array( $missing => true ) ) );
		$narrow = wp_insert_user( array( 'user_login' => 'nbe_test_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'nbe_test_narrow' ) );
		wp_set_current_user( $narrow );
		NBE_T::same( false, NexusBulkEdit\Plugin::allowed(), "without {$missing}: editor and export closed" );
		$GLOBALS['menu'] = array();
		$GLOBALS['submenu'] = array();
		NexusBulkEdit\Plugin::menu();
		NexusBulkEdit\Plugin::products_menu();
		NBE_T::ok( false === strpos( wp_json_encode( array( $GLOBALS['menu'], $GLOBALS['submenu'] ) ), 'nexus-bulk-edit' ), "without {$missing}: no menu item" );
		foreach ( $routes as list( $m, $p ) ) {
			NBE_T::same( 403, $call( $m, $p )->get_status(), "{$m} {$p} refused without {$missing}" );
		}
		wp_set_current_user( $admin );
		wp_delete_user( $narrow );
		remove_role( 'nbe_test_narrow' );
	}

	// Copying the old plugin's settings is for shop managers, whatever the editor's own capability is.
	add_role( 'nbe_test_narrow', 'NBE test narrow', array_diff_key( $full, array( 'manage_woocommerce' => true ) ) );
	$narrow = wp_insert_user( array( 'user_login' => 'nbe_test_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'nbe_test_narrow' ) );
	$open   = static fn() => 'edit_others_products';
	add_filter( 'nbe_capability', $open );
	wp_set_current_user( $narrow );
	NBE_T::same( 200, $call( 'GET', '/filters' )->get_status(), 'catalogue editor without manage_woocommerce gets in' );
	NBE_T::same( 403, $call( 'POST', '/import-legacy' )->get_status(), 'but cannot copy the old settings' );
	NBE_T::same( null, $call( 'GET', '/schema' )->get_data()['legacy'], 'and is not shown the Copy again button' );
	NBE_T::same( 403, $call( 'POST', '/settings', array( 'chunk' => 10 ) )->get_status(), 'nor change settings' );
	$before = NexusBulkEdit\Storage\Store::settings();
	NexusBulkEdit\Storage\Store::save_settings( array( 'imported' => false ) );
	LegacyImport::maybe_auto();
	NBE_T::same( false, NexusBulkEdit\Storage\Store::settings()['imported'], 'automatic copy waits for a shop manager' );
	NexusBulkEdit\Storage\Store::save_settings( array( 'imported' => $before['imported'] ) );
} finally {
	if ( isset( $open ) ) {
		remove_filter( 'nbe_capability', $open );
	}
	wp_set_current_user( $admin );
	if ( ! empty( $narrow ) && ! is_wp_error( $narrow ) ) {
		wp_delete_user( $narrow );
	}
	remove_role( 'nbe_test_narrow' );
}

// Saved filters and searches have a size limit.
$rule  = static fn( string $value ) => array( 'type' => 'rule', 'field' => 'name', 'op' => 'contains', 'value' => $value, 'value2' => '', 'values' => array() );
$group = static fn( array $items ) => array( 'type' => 'group', 'join' => 'and', 'items' => $items );
$count = (int) wp_count_posts( 'nbe_filter' )->private;
NBE_T::same( 400, $call( 'POST', '/filters', array( 'name' => 'NBE too big', 'state' => array( 'filter' => $group( array( $rule( 'a' ) ) ), 'junk' => str_repeat( 'x', 40000 ) ) ) )->get_status(), 'a 40 KB saved filter is refused' );
$deep = $group( array( $rule( 'a' ) ) );
for ( $i = 0; $i < 12; $i++ ) {
	$deep = $group( array( $deep ) );
}
NBE_T::same( 400, $call( 'POST', '/filters', array( 'name' => 'NBE too deep', 'state' => array( 'filter' => $deep ) ) )->get_status(), 'a filter nested too deeply is not saved' );
NBE_T::same( 400, $call( 'POST', '/filters', array( 'name' => 'NBE too many', 'state' => array( 'filter' => $group( array_fill( 0, 101, $rule( 'a' ) ) ) ) ) )->get_status(), 'a filter with too many rules is not saved' );
NBE_T::same( $count, (int) wp_count_posts( 'nbe_filter' )->private, 'none of them was stored' );
NBE_T::same( 400, $call( 'POST', '/search', array( 'filter' => $group( array( $rule( str_repeat( 'a', 501 ) ) ) ) ) )->get_status(), 'a 501-character filter value is refused' );
NBE_T::same( 200, $call( 'POST', '/search', array( 'filter' => $group( array( $rule( str_repeat( 'a', 500 ) ) ) ) ) )->get_status(), 'a 500-character value is fine' );
NBE_T::same( 400, $call( 'POST', '/search', array( 'filter' => $group( array( array( 'type' => 'rule', 'field' => 'status', 'op' => 'any', 'values' => array( str_repeat( 'a', 501 ) ) ) ) ) ) )->get_status(), 'an over-long picked value is refused too' );

$hidden = array( 'type' => 'rule', 'field' => 'status', 'op' => 'any', 'values' => array_merge( array_fill( 0, 600, array( 'x' ) ), array( str_repeat( 'a', 501 ) ) ) );
NBE_T::same( 400, $call( 'POST', '/search', array( 'filter' => $group( array( $hidden ) ) ) )->get_status(), 'an over-long value cannot hide behind junk entries' );
$twice = array_fill( 0, 100, $rule( 'a' ) );
NBE_T::same( 200, $call( 'POST', '/search', array( 'filter' => $group( $twice ) ) )->get_status(), 'exactly 100 rules are still allowed' );

// A view never stores the same hidden column twice.
$vid = $call( 'POST', '/views', array( 'name' => 'NBE dup view', 'hidden' => array( 'sku', 'sku', 'sku', 'slug' ) ) )->get_data()['id'] ?? '';
NBE_T::same( array( 'sku', 'slug' ), NexusBulkEdit\Storage\Store::views()[ $vid ]['hidden'] ?? null, 'hidden columns are de-duplicated' );
$call( 'DELETE', '/views', array( 'id' => $vid ) );

// The choice lists are cached once, not once per product change.
global $wpdb;
$transients = static fn() => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_nbe\\_options\\_%'" );
NexusBulkEdit\Columns\Options::all();
$base = $transients();
for ( $i = 0; $i < 3; $i++ ) {
	NexusBulkEdit\Columns\Options::flush();
	NexusBulkEdit\Columns\Options::all();
}
NBE_T::same( $base, $transients(), 'three changes later there is still the same number of cached lists' );
NBE_T::ok( $base <= 2, 'one cached list per language', $base );

NBE_T::done();
