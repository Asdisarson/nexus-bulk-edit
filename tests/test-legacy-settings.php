<?php
defined( 'ABSPATH' ) || exit; // run only inside WordPress (tests/run.sh)
require __DIR__ . '/lib.php';
use NexusBulkEdit\Import\LegacyImport;
use NexusBulkEdit\Plugin;
use NexusBulkEdit\Storage\Store;

// Everything the old plugin can have saved, set up as it would be on a site that used it, then put back.
$old_names = array( 'pwbe_views', 'pwbe_selected_view', 'pwbe_save_batch_size', 'pwbe_requires_capability', 'pwbe_auto_create_variations', 'pwbe_auto_create_variations_new_attr_only', 'pwbe_max_results' );
$backup    = array();
foreach ( array_merge( $old_names, array( Store::SETTINGS, Store::VIEWS_OPTION ) ) as $name ) {
	$backup[ $name ] = get_option( $name, null );
}
$user        = get_current_user_id();
$meta_backup = array( Store::VIEW_META => get_user_meta( $user, Store::VIEW_META, true ), Store::PREFS_META => get_user_meta( $user, Store::PREFS_META, true ) );
$filter_post = 0;

try {
	update_option( 'pwbe_views', array( 'NBE old view' => wp_json_encode( array( '_sku', 'post_excerpt', 'categories', '_no_such_field' ) ) ) );
	update_option( 'pwbe_selected_view', 'NBE old view' );
	update_option( 'pwbe_save_batch_size', '40' );
	update_option( 'pwbe_requires_capability', 'edit_products' );
	update_option( 'pwbe_auto_create_variations', '1' );
	update_option( 'pwbe_auto_create_variations_new_attr_only', '1' );
	update_option( 'pwbe_max_results', '5000' );
	$form        = array(
		array( 'name' => 'main_group_type', 'value' => 'pwbe_and' ),
		array( 'name' => 'row[]', 'value' => '' ),
		array( 'name' => '0filter_name-0', 'value' => 'sku' ),
		array( 'name' => '0filter_type-0', 'value' => 'begins with' ),
		array( 'name' => '0filter_value-0', 'value' => 'AB' ),
	);
	$filter_post = wp_insert_post( array( 'post_type' => 'pwbe_filter', 'post_status' => 'draft', 'post_title' => 'NBE old filter', 'post_content' => wp_slash( wp_json_encode( $form ) ) ) );
	delete_option( Store::SETTINGS );
	delete_user_meta( $user, Store::VIEW_META );
	delete_user_meta( $user, Store::PREFS_META );

	$available = LegacyImport::available();
	NBE_T::ok( $available['settings'] >= 3 && $available['views'] >= 1 && $available['filters'] >= 1, 'old data is detected', $available );
	NBE_T::same( false, Store::settings()['imported'], 'not copied yet' );

	LegacyImport::maybe_auto();

	$settings = Store::settings();
	NBE_T::same( true, $settings['imported'], 'marked as copied' );
	NBE_T::same( 'manage_woocommerce', $settings['capability'], 'the old capability option is not copied' );
	NBE_T::same( 'manage_woocommerce', Plugin::capability(), 'capability in use is the default' );
	NBE_T::same( 40, $settings['chunk'], 'save batch size carried' );
	NBE_T::same( true, $settings['auto_create'], 'auto-create carried' );
	NBE_T::same( true, $settings['new_values_only'], 'new-values-only carried' );
	NBE_T::same( array( 'sku', 'short_description', 'categories', 'upsells', 'cross_sells' ), Store::views()['custom:NBE old view']['hidden'] ?? null, 'view carried, old field names mapped, new-only columns kept hidden' );
	NBE_T::same( 'custom:NBE old view', $settings['default_view'], 'old selected view became the default' );
	NBE_T::same( 'custom:NBE old view', Store::selected_view(), 'a user with no choice of their own starts on it' );
	NBE_T::same( array( 'auto_create' => true, 'new_values_only' => true ), Store::prefs(), 'a user with no choice of their own gets the old auto-create switches' );
	$copied = array_values( array_filter( Store::filters(), static fn( $f ) => 'NBE old filter' === $f['name'] ) );
	NBE_T::same( array( 'sku', 'begins', 'AB' ), array( $copied[0]['state']['filter']['items'][0]['field'] ?? null, $copied[0]['state']['filter']['items'][0]['op'] ?? null, $copied[0]['state']['filter']['items'][0]['value'] ?? null ), 'saved filter carried' );
	do_action( 'rest_api_init' );
	$request = new WP_REST_Request( 'GET', '/nbe/v1/schema' );
	NBE_T::same( 40, rest_do_request( $request )->get_data()['limits']['products'], 'batch size reaches the page' );

	// A user's own choice wins over the carried default.
	Store::select_view( 'all' );
	Store::save_prefs( array( 'auto_create' => false ) );
	NBE_T::same( 'all', Store::selected_view(), "user's own view wins" );
	NBE_T::same( false, Store::prefs()['auto_create'], "user's own switch wins" );

	// It runs once: later changes on the old side are not pulled in again, and nothing is duplicated.
	update_option( 'pwbe_save_batch_size', '10' );
	LegacyImport::maybe_auto();
	NBE_T::same( 40, Store::settings()['chunk'], 'automatic copy runs only once' );
	LegacyImport::run();
	NBE_T::same( 1, count( array_filter( Store::filters(), static fn( $f ) => 'NBE old filter' === $f['name'] ) ), 'copying again does not duplicate filters' );
	NBE_T::same( 40, Store::settings()['chunk'], '"Copy again" leaves the settings as they are' );

	// A capability written straight into the settings is ignored unless it is on the fixed list.
	foreach ( array( 'read', 'exist', 'edit_posts', 'no_such_capability_xyz' ) as $weak ) {
		Store::save_settings( array( 'capability' => $weak ) );
		NBE_T::same( 'manage_woocommerce', Plugin::capability(), "capability \"{$weak}\" in the option is ignored" );
	}
	add_filter( 'nbe_capability', $weak_filter = static fn() => 'read' );
	NBE_T::same( 'manage_woocommerce', Plugin::capability(), 'a filter cannot weaken the capability either' );
	remove_filter( 'nbe_capability', $weak_filter );
	Store::save_settings( array( 'capability' => 'manage_options' ) );
	NBE_T::same( 'manage_options', Plugin::capability(), 'a listed capability is accepted' );
	Store::save_settings( array( 'capability' => 'manage_woocommerce' ) );

	// The old data is left as it was.
	NBE_T::same( 'NBE old view', get_option( 'pwbe_selected_view' ), 'old options untouched' );
	NBE_T::same( 'draft', get_post_status( $filter_post ), 'old filter post untouched' );
} finally {
	foreach ( Store::filters() as $f ) {
		if ( 'NBE old filter' === $f['name'] ) {
			wp_delete_post( $f['id'], true );
		}
	}
	if ( $filter_post ) {
		wp_delete_post( $filter_post, true );
	}
	foreach ( $backup as $name => $value ) {
		if ( null === $value ) {
			delete_option( $name );
		} else {
			update_option( $name, $value );
		}
	}
	foreach ( $meta_backup as $key => $value ) {
		if ( '' === $value ) {
			delete_user_meta( $user, $key );
		} else {
			update_user_meta( $user, $key, $value );
		}
	}
}
NBE_T::done();
