<?php
/**
 * Removes what the plugin stored on this site: the API key, the two addresses, the cached
 * embed answers and each user's list of uploads they may still cancel. Nothing in the DCAST
 * account is touched.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'dcast_live_api_key' );
delete_option( 'dcast_live_api_base' );
delete_option( 'dcast_live_cabinet_url' );

// Per-user list written by DCAST_Live_Rest (STARTED_KEY), removed for every user.
delete_metadata( 'user', 0, 'dcast_live_started_uploads', '', true );

global $wpdb;
// Cached embed answers and flash messages are transients named dcast_live_*.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_dcast_live_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_dcast_live_' ) . '%'
	)
);
