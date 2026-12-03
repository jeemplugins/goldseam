<?php
/**
 * Removes Goldseam's tables and options when the plugin is deleted.
 *
 * @package Goldseam
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Drop the tables and options for the current site.
 *
 * @return void
 */
function goldseam_uninstall_site() {
	global $wpdb;

	wp_clear_scheduled_hook( 'goldseam_daily' );

	foreach ( array( 'scans', 'findings', 'cache', 'ignores', 'issues', 'events' ) as $table ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'goldseam_' . $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removing the plugin's own tables on uninstall.
	}

	$options = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'goldseam_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup.
	foreach ( $options as $option ) {
		delete_option( $option );
	}
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $goldseam_site_id ) {
		switch_to_blog( $goldseam_site_id );
		goldseam_uninstall_site();
		restore_current_blog();
	}
} else {
	goldseam_uninstall_site();
}
