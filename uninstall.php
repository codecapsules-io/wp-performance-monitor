<?php
/**
 * Runs only on "Delete" from the Plugins screen (not on deactivation) —
 * removes everything the plugin created so no orphaned data is left behind.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once plugin_dir_path( __FILE__ ) . 'includes/class-history-db.php';

$ccwp_history = new CCWP_History_Db();
$ccwp_history->uninstall();

delete_option( 'ccwp_db_version' );
delete_transient( 'ccwp_host_unreachable' );
delete_transient( 'ccwp_autoload_weight' );
delete_transient( 'ccwp_self_heal_lock' );
