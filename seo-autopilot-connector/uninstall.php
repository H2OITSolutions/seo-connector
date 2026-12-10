<?php
// Runs when the plugin is deleted from the Plugins screen: removes its table and settings.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
global $wpdb;
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}seo_autopilot_log" );
foreach ( array( 'seo_autopilot_secret', 'seo_autopilot_secret_prev', 'seo_autopilot_allowed_options', 'seo_autopilot_db', 'seo_autopilot_host', 'seo_autopilot_keyfile_left', 'seo_autopilot_update_log' ) as $o ) {
	delete_option( $o );
}
