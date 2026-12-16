<?php
/**
 * Runs when the plugin is deleted from the Plugins screen (not when it is only deactivated).
 * Removes what this plugin stored: its settings, views, cached lists, per-user choices and saved filters.
 * Products are never touched.
 */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

delete_option( 'nbe_settings' );
delete_option( 'nbe_views' );
delete_option( 'nbe_options_salt' );
delete_transient( 'nbe_custom_attributes' );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_nbe\\_options\\_%' OR option_name LIKE '\\_transient\\_timeout\\_nbe\\_options\\_%'" );

delete_metadata( 'user', 0, 'nbe_selected_view', '', true );
delete_metadata( 'user', 0, 'nbe_prefs', '', true );

// Read straight from the table: the post type is not registered while uninstalling,
// and a normal query would then skip filters that other people saved.
$nbe_filters = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s", 'nbe_filter' ) );
foreach ( $nbe_filters as $nbe_filter ) {
	wp_delete_post( (int) $nbe_filter, true );
}
