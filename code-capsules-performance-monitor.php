<?php
/**
 * Plugin Name:       Code Capsules Performance Monitor
 * Plugin URI:        https://docs.codecapsules.io/products/wordpress-capsule/
 * Description:       Shows PHP worker and web server performance for WordPress sites hosted on a Code Capsules WordPress Capsule. Reads directly from the capsule's own internal, loopback-only status endpoints — no data leaves the site. On any other host it displays a notice instead of live data.
 * Version:           0.2.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Code Capsules
 * Author URI:        https://codecapsules.io/
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       code-capsules-performance-monitor
 * Domain Path:       /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CCWP_VERSION', '0.2.0' );
define( 'CCWP_DB_VERSION', '2' );
define( 'CCWP_PLUGIN_FILE', __FILE__ );
define( 'CCWP_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'CCWP_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once CCWP_PLUGIN_DIR . 'includes/class-capsule-sizing.php';
require_once CCWP_PLUGIN_DIR . 'includes/class-site-health-probe.php';
require_once CCWP_PLUGIN_DIR . 'includes/class-metrics-fetcher.php';
require_once CCWP_PLUGIN_DIR . 'includes/class-fpm-status-parser.php';
require_once CCWP_PLUGIN_DIR . 'includes/class-nginx-status-parser.php';
require_once CCWP_PLUGIN_DIR . 'includes/class-metrics-snapshot.php';
require_once CCWP_PLUGIN_DIR . 'includes/class-history-db.php';
require_once CCWP_PLUGIN_DIR . 'includes/class-sampler-cron.php';
require_once CCWP_PLUGIN_DIR . 'includes/class-ajax-controller.php';
require_once CCWP_PLUGIN_DIR . 'includes/class-admin-page.php';
require_once CCWP_PLUGIN_DIR . 'includes/class-activation.php';

register_activation_hook( CCWP_PLUGIN_FILE, array( 'CCWP_Activation', 'activate' ) );
register_deactivation_hook( CCWP_PLUGIN_FILE, array( 'CCWP_Activation', 'deactivate' ) );

/**
 * Boots every request. Each class wires its own hooks in its constructor,
 * so construction order here only matters where one class's hooks depend
 * on another already existing (Ajax_Controller and Admin_Page both read
 * from Metrics_Snapshot/History_Db, so those are built first).
 */
function ccwp_bootstrap() {
	$history     = new CCWP_History_Db();
	$sizing      = new CCWP_Capsule_Sizing();
	$site_health = new CCWP_Site_Health_Probe();

	$snapshot = new CCWP_Metrics_Snapshot(
		new CCWP_Metrics_Fetcher(),
		$sizing,
		$history,
		$site_health
	);

	new CCWP_Sampler_Cron( $snapshot, $history );
	new CCWP_Ajax_Controller( $snapshot, $history );
	new CCWP_Admin_Page( $snapshot );

	// A plugin updated in place never re-runs its activation hook, so the
	// 0.2.0 columns have to be added here. Cheap: one option read unless the
	// stored schema version is actually behind.
	add_action( 'admin_init', array( $history, 'maybe_upgrade' ) );
}
add_action( 'plugins_loaded', 'ccwp_bootstrap' );
