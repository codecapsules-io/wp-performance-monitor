<?php
/**
 * Autoloaded-option weight — the most common in-site cause of a high page
 * build time, and one the site owner can actually act on.
 *
 * The runtime already reports these two numbers on its Prometheus endpoint
 * (wp-metrics.php), but that endpoint boots WordPress with SHORTINIT and
 * runs six COUNT/SUM queries across wp_posts, wp_comments and wp_options.
 * Polling it on the live-refresh loop or the one-minute sampler would put
 * that on a timer. We are already inside WordPress with a warm $wpdb, so we
 * ask the database the two questions we care about directly and cache the
 * answer for an hour.
 *
 * The thresholds are the runtime's own, from wp-metrics.php's help text.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CCWP_Site_Health_Probe {

	const TRANSIENT = 'ccwp_autoload_weight';
	const TTL       = HOUR_IN_SECONDS;

	/** Row count above which autoloaded options start showing up in every page load. */
	const ROWS_WARNING = 1000;

	/** Total autoloaded bytes above which the runtime calls it plugin bloat. */
	const BYTES_WARNING = 5 * MB_IN_BYTES;

	/**
	 * @param bool $force Skip the cache (used by the explicit refresh action).
	 * @return array{rows:int,bytes:int,level:string}
	 */
	public function get( $force = false ) {
		if ( ! $force ) {
			$cached = get_transient( self::TRANSIENT );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		global $wpdb;

		// WordPress >= 6.6 writes autoloaded options as 'on'/'auto-on'/'auto'
		// as well as the historical 'yes' (wp_autoload_values_to_autoload()).
		// Spelled out rather than calling that function so this still works on
		// the 5.8 floor in the plugin header.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- core's options table has no API for an aggregate like this; the result is cached in a transient for an hour by this very method.
		$row = $wpdb->get_row(
			"SELECT COUNT(*) AS rows_count, COALESCE(SUM(LENGTH(option_value)), 0) AS bytes_total
			FROM {$wpdb->options}
			WHERE autoload IN ('yes', 'on', 'auto-on', 'auto')",
			ARRAY_A
		);

		$result = array(
			'rows'  => $row ? (int) $row['rows_count'] : 0,
			'bytes' => $row ? (int) $row['bytes_total'] : 0,
		);

		$result['level'] = ( $result['rows'] > self::ROWS_WARNING || $result['bytes'] > self::BYTES_WARNING )
			? 'warning'
			: 'good';

		set_transient( self::TRANSIENT, $result, self::TTL );

		return $result;
	}

	public static function flush() {
		delete_transient( self::TRANSIENT );
	}
}
