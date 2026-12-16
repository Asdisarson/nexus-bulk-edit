<?php
defined( 'ABSPATH' ) || exit; // run only inside WordPress (tests/run.sh)
require __DIR__ . '/lib.php';
use NexusBulkEdit\Storage\Store;
use NexusBulkEdit\Columns\Options;

// uninstall.php removes real data, so it runs inside a database transaction that is rolled back.
global $wpdb;
$me    = get_current_user_id();
$other = wp_insert_user( array( 'user_login' => 'nbe_test_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
$count = static fn( string $sql ) => (int) $wpdb->get_var( $sql );
$wpdb->query( 'START TRANSACTION' );
try {
	wp_set_current_user( $other );
	$theirs = Store::save_filter( 'NBE someone else', array( 'filter' => array( 'type' => 'group', 'join' => 'and', 'items' => array() ) ) );
	Store::save_prefs( array( 'filtersFolded' => true ) );
	wp_set_current_user( $me );
	Options::all();
	$page    = wp_insert_post( array( 'post_title' => 'NBE bystander', 'post_type' => 'page', 'post_status' => 'private' ) );
	$options = $count( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name NOT LIKE '%nbe\\_%'" );
	NBE_T::ok( $theirs > 0 && $count( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'nbe_filter'" ) > 0, 'there is something to remove' );

	// As WordPress runs it: the plugin's post type is not registered.
	unregister_post_type( 'nbe_filter' );
	define( 'WP_UNINSTALL_PLUGIN', 'nexus-bulk-edit/nexus-bulk-edit.php' );
	require dirname( __DIR__ ) . '/uninstall.php';

	NBE_T::same( 0, $count( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'nbe_filter'" ), 'every saved filter is gone, other people\'s too' );
	NBE_T::same( 0, $count( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'nbe\\_%' OR option_name LIKE '\\_transient%nbe\\_%'" ), 'no option or cached list is left' );
	NBE_T::same( 0, $count( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key IN ( 'nbe_prefs', 'nbe_selected_view' )" ), 'no per-user choice is left' );
	NBE_T::same( $options, $count( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name NOT LIKE '%nbe\\_%'" ), 'no other option was touched' );
	NBE_T::same( 1, $count( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID = %d", $page ) ), 'other posts are left alone' );
} finally {
	$wpdb->query( 'ROLLBACK' );
	wp_cache_flush();
	wp_set_current_user( $me );
	wp_delete_user( $other );
}
NBE_T::ok( $count( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'nbe_filter'" ) > 0 && false !== get_option( 'nbe_settings' ), 'the real data is back after the rollback' );
NBE_T::done();
