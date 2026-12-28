<?php
/**
 * Custom table storing periodic samples so the 1 Hour / 1 Week / 2 Weeks
 * chart tabs have something to show — the live status endpoints are
 * point-in-time only, with no history of their own.
 *
 * Retention/rollup strategy (bounds table size on constrained WordPress DBs):
 *   - Raw (1-minute) samples are kept for 1 hour (~60 rows).
 *   - Past 1 hour, samples are rolled up into 5-minute buckets and the raw
 *     rows that fed them are deleted, kept for the rest of a 2-week window
 *     (~4,032 rows). Total steady-state size: ~4,100 rows.
 *   - 5m/30m/1h tabs query raw rows; 1w/2w tabs query rollup rows.
 *
 * workers_busy/workers_total/listen_queue/nginx_active_conn store the peak
 * (MAX) observed within a bucket rather than an average — that's the more
 * useful signal for "did this pool get saturated," including for the
 * "Peak today" banner. avg_build_ms is a true average; max_build_ms is the
 * bucket's worst single sample, used as an honest stand-in for the p95 the
 * mockup shows (a true percentile isn't recoverable from aggregated
 * buckets — see agents/wordpress-metrics-plugin-plan.md, "Key risks").
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CCWP_History_Db {

	const RAW_RESOLUTION_MINUTES    = 1;
	const ROLLUP_RESOLUTION_MINUTES = 5;

	const RAW_RETENTION_SECONDS   = HOUR_IN_SECONDS;
	const TOTAL_RETENTION_SECONDS = 15 * DAY_IN_SECONDS; // 2 weeks + buffer.

	/**
	 * Time-range tabs, matching the mockup and the existing Code Capsules
	 * dashboard's MetricsInterval pattern (capsule-metrics.page.ts).
	 */
	const RANGES = array(
		'5m'  => array( 'label' => '5 Minutes', 'minutes' => 5, 'resolution' => self::RAW_RESOLUTION_MINUTES ),
		'30m' => array( 'label' => '30 Minutes', 'minutes' => 30, 'resolution' => self::RAW_RESOLUTION_MINUTES ),
		'1h'  => array( 'label' => '1 Hour', 'minutes' => 60, 'resolution' => self::RAW_RESOLUTION_MINUTES ),
		'1w'  => array( 'label' => '1 Week', 'minutes' => 7 * 24 * 60, 'resolution' => self::ROLLUP_RESOLUTION_MINUTES ),
		'2w'  => array( 'label' => '2 Weeks', 'minutes' => 14 * 24 * 60, 'resolution' => self::ROLLUP_RESOLUTION_MINUTES ),
	);

	public function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'ccwp_history';
	}

	public function install() {
		global $wpdb;

		$table_name      = $this->table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			sampled_at INT UNSIGNED NOT NULL,
			resolution_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 1,
			workers_busy SMALLINT UNSIGNED DEFAULT NULL,
			workers_total SMALLINT UNSIGNED DEFAULT NULL,
			avg_build_ms FLOAT DEFAULT NULL,
			max_build_ms FLOAT DEFAULT NULL,
			avg_memory_bytes BIGINT UNSIGNED DEFAULT NULL,
			listen_queue SMALLINT UNSIGNED DEFAULT NULL,
			nginx_active_conn SMALLINT UNSIGNED DEFAULT NULL,
			workers_max SMALLINT UNSIGNED DEFAULT NULL,
			inflight SMALLINT UNSIGNED DEFAULT NULL,
			nginx_requests BIGINT UNSIGNED DEFAULT NULL,
			fpm_requests BIGINT UNSIGNED DEFAULT NULL,
			sample_count SMALLINT UNSIGNED NOT NULL DEFAULT 1,
			PRIMARY KEY  (id),
			KEY resolution_sampled (resolution_minutes, sampled_at)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		update_option( 'ccwp_db_version', CCWP_DB_VERSION );
	}

	/**
	 * Runs dbDelta when the stored schema version is behind the code's.
	 * Activation alone is not enough: a plugin updated in place (the normal
	 * path for everyone who already has 0.1.x installed) never re-runs its
	 * activation hook, so the 0.2.0 columns would otherwise never appear.
	 *
	 * dbDelta only ever adds the missing columns, so existing history
	 * survives the upgrade. Rows written before 0.2.0 keep NULL in the new
	 * columns, which is exactly right: for those samples the worker ceiling
	 * and the request counters genuinely were not recorded, and the chart
	 * must not pretend otherwise.
	 */
	public function maybe_upgrade() {
		if ( (string) get_option( 'ccwp_db_version' ) === (string) CCWP_DB_VERSION ) {
			return;
		}
		$this->install();
	}

	public function uninstall() {
		global $wpdb;
		$table_name = esc_sql( $this->table_name() );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own plugin table, name escaped above, no object-cache group applies to a DROP TABLE.
		$wpdb->query( "DROP TABLE IF EXISTS {$table_name}" );
		// phpcs:enable
	}

	/**
	 * @param array $stats The 'stats' sub-array from CCWP_Metrics_Snapshot::get_live_snapshot().
	 */
	public function insert_raw_sample( array $stats ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- own plugin's custom table; $wpdb->insert() already binds/escapes values via the $format array below, no raw SQL involved.
		$wpdb->insert(
			$this->table_name(),
			array(
				'sampled_at'         => time(),
				'resolution_minutes' => self::RAW_RESOLUTION_MINUTES,
				'workers_busy'       => $stats['workers_busy'],
				'workers_total'      => $stats['workers_total'],
				'avg_build_ms'       => $stats['avg_build_ms'],
				'max_build_ms'       => $stats['avg_build_ms'], // single sample: avg == max.
				'avg_memory_bytes'   => $stats['avg_memory_bytes'],
				'listen_queue'       => $stats['listen_queue'],
				'nginx_active_conn'  => $stats['nginx_active_conn'],
				'workers_max'        => isset( $stats['workers_max'] ) ? $stats['workers_max'] : null,
				'inflight'           => isset( $stats['inflight'] ) ? $stats['inflight'] : null,
				'nginx_requests'     => isset( $stats['nginx_requests'] ) ? $stats['nginx_requests'] : null,
				'fpm_requests'       => isset( $stats['requests_served'] ) ? $stats['requests_served'] : null,
				'sample_count'       => 1,
			),
			array( '%d', '%d', '%d', '%d', '%f', '%f', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d' )
		);
	}

	/**
	 * Rolls raw samples older than RAW_RETENTION_SECONDS into 5-minute
	 * buckets, then prunes anything past the total retention window.
	 * Idempotent-ish: re-running before new raw data has aged past the
	 * cutoff simply finds nothing to roll up.
	 */
	public function rollup_and_prune() {
		global $wpdb;
		$table_name = esc_sql( $this->table_name() );
		$now        = time();
		$cutoff     = $now - self::RAW_RETENTION_SECONDS;
		$bucket_len = self::ROLLUP_RESOLUTION_MINUTES * MINUTE_IN_SECONDS;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own plugin table, name escaped above; all other values bound via $wpdb->prepare().
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table_name}
					(sampled_at, resolution_minutes, workers_busy, workers_total, avg_build_ms, max_build_ms, avg_memory_bytes, listen_queue, nginx_active_conn, workers_max, inflight, nginx_requests, fpm_requests, sample_count)
				SELECT
					FLOOR(sampled_at / %d) * %d AS bucket,
					%d,
					MAX(workers_busy),
					MAX(workers_total),
					AVG(avg_build_ms),
					MAX(max_build_ms),
					AVG(avg_memory_bytes),
					MAX(listen_queue),
					MAX(nginx_active_conn),
					MAX(workers_max),
					MAX(inflight),
					MAX(nginx_requests),
					MAX(fpm_requests),
					COUNT(*)
				FROM {$table_name}
				WHERE resolution_minutes = %d AND sampled_at < %d
				GROUP BY bucket",
				$bucket_len,
				$bucket_len,
				self::ROLLUP_RESOLUTION_MINUTES,
				self::RAW_RESOLUTION_MINUTES,
				$cutoff
			)
		);

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table_name} WHERE resolution_minutes = %d AND sampled_at < %d",
				self::RAW_RESOLUTION_MINUTES,
				$cutoff
			)
		);

		$total_cutoff = $now - self::TOTAL_RETENTION_SECONDS;
		$wpdb->query(
			$wpdb->prepare( "DELETE FROM {$table_name} WHERE sampled_at < %d", $total_cutoff )
		);
		// phpcs:enable
	}

	/**
	 * @param string $range_key One of the keys in self::RANGES.
	 * @return array List of rows (sampled_at, avg_build_ms, max_build_ms,
	 *               workers_busy, workers_total, listen_queue,
	 *               avg_memory_bytes, nginx_active_conn), oldest first.
	 */
	public function get_range( $range_key ) {
		global $wpdb;

		if ( ! isset( self::RANGES[ $range_key ] ) ) {
			return array();
		}

		$range      = self::RANGES[ $range_key ];
		$table_name = esc_sql( $this->table_name() );
		$since      = time() - ( $range['minutes'] * MINUTE_IN_SECONDS );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own plugin table, name escaped above; other values bound via $wpdb->prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT sampled_at, avg_build_ms, max_build_ms, workers_busy, workers_total, workers_max, listen_queue, inflight, avg_memory_bytes, nginx_active_conn
				FROM {$table_name}
				WHERE resolution_minutes = %d AND sampled_at >= %d
				ORDER BY sampled_at ASC",
				$range['resolution'],
				$since
			),
			ARRAY_A
		);
		// phpcs:enable

		return $rows ? $rows : array();
	}

	/**
	 * Peak concurrent busy workers observed today (site timezone), with the
	 * pool size at that moment — feeds the "Peak today" banner. Spans both
	 * raw and rollup rows since "today" can straddle the 1-hour raw/rollup
	 * boundary.
	 */
	public function get_today_peak() {
		global $wpdb;
		$table_name     = esc_sql( $this->table_name() );
		$start_of_today = strtotime( 'today', current_time( 'timestamp' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own plugin table, name escaped above; other value bound via $wpdb->prepare().
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT workers_busy, workers_total, workers_max
				FROM {$table_name}
				WHERE sampled_at >= %d
				ORDER BY workers_busy DESC
				LIMIT 1",
				$start_of_today
			),
			ARRAY_A
		);
		// phpcs:enable

		return $row ? $row : null;
	}

	/**
	 * Traffic rates, derived from the two most recent raw samples.
	 *
	 * nginx's `requests` counts every request it handled; PHP-FPM's
	 * `accepted conn` counts only the ones that reached a PHP worker. Both
	 * are lifetime counters, so the useful numbers are the differences
	 * between two consecutive samples:
	 *
	 *   requests/sec   = d(nginx requests) / dt
	 *   offload ratio  = 1 - d(fpm accepted) / d(nginx requests)
	 *
	 * The offload ratio is how much traffic never woke a PHP worker — page
	 * cache hits plus static files. It is deliberately labelled "about" in
	 * the UI, because several things inflate both counters: this plugin's own
	 * polling, the internal cron trigger, and the two Prometheus exporters
	 * (the PHP-FPM exporter talks to the pool directly, bypassing nginx,
	 * which can push the ratio slightly negative — hence the clamp).
	 *
	 * Derived from stored history rather than from a per-request transient so
	 * this costs one indexed SELECT and no writes.
	 *
	 * @return array|null Null until two comparable samples exist.
	 */
	public function get_recent_rates() {
		global $wpdb;
		$table_name = esc_sql( $this->table_name() );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own plugin table, name escaped above; the only value is bound via $wpdb->prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT sampled_at, nginx_requests, fpm_requests
				FROM {$table_name}
				WHERE resolution_minutes = %d
					AND nginx_requests IS NOT NULL
				ORDER BY sampled_at DESC
				LIMIT 2",
				self::RAW_RESOLUTION_MINUTES
			),
			ARRAY_A
		);
		// phpcs:enable

		if ( ! $rows || count( $rows ) < 2 ) {
			return null;
		}

		list( $newer, $older ) = $rows;

		$elapsed = (int) $newer['sampled_at'] - (int) $older['sampled_at'];
		if ( $elapsed <= 0 ) {
			return null;
		}

		// A sample older than a few minutes makes a "right now" rate
		// misleading — wp-cron gaps are common on this stack.
		if ( $elapsed > 5 * MINUTE_IN_SECONDS ) {
			return null;
		}

		$nginx_delta = (int) $newer['nginx_requests'] - (int) $older['nginx_requests'];

		// Counters went backwards: the container restarted between samples.
		if ( $nginx_delta < 0 ) {
			return null;
		}

		$offload = null;
		if ( null !== $newer['fpm_requests'] && null !== $older['fpm_requests'] && $nginx_delta > 0 ) {
			$fpm_delta = (int) $newer['fpm_requests'] - (int) $older['fpm_requests'];
			if ( $fpm_delta >= 0 ) {
				$offload = 1 - ( $fpm_delta / $nginx_delta );
				$offload = max( 0.0, min( 1.0, $offload ) );
			}
		}

		return array(
			'window_seconds'      => $elapsed,
			'requests_total'      => $nginx_delta,
			'requests_per_second' => round( $nginx_delta / $elapsed, 2 ),
			'offload_ratio'       => $offload,
		);
	}

	/**
	 * Whether history exists at all yet, and how stale the newest sample is
	 * — used to render the "chart has gaps" disclosure when wp-cron hasn't
	 * been running reliably (see CCWP_Sampler_Cron and the plan's wp-cron
	 * reliability risk).
	 */
	public function get_freshness() {
		global $wpdb;
		$table_name = esc_sql( $this->table_name() );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own plugin table, name escaped above, no other input.
		$latest = $wpdb->get_var( "SELECT MAX(sampled_at) FROM {$table_name}" );
		// phpcs:enable

		return array(
			'has_data'        => ! empty( $latest ),
			'latest_sample_at' => $latest ? (int) $latest : null,
		);
	}
}
