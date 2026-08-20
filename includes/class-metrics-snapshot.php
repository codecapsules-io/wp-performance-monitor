<?php
/**
 * Orchestrates the fetcher + parsers into one normalized "snapshot" and
 * derives every UI-facing value (health status, comfort-zone thresholds,
 * plain-language insights) from it. All business logic that decides what
 * counts as "healthy" vs "degraded" lives here and only here — parsers stay
 * dumb, view templates stay dumb, this class is the one place to change
 * thresholds.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CCWP_Metrics_Snapshot {

	/**
	 * Below this average build time (ms), the site is considered to have
	 * headroom. No product/customer-specific tuning exists yet — this is a
	 * generic default. A per-site override (e.g. a settings field) is a
	 * reasonable follow-up, not required for v1.
	 */
	const COMFORT_ZONE_MS = 200;

	/** Busy-worker ratio at/above which we call the pool "under pressure". */
	const BUSY_RATIO_WARNING = 0.8;

	/** wordpress_git_docker's default listen.backlog (configure_wordpress_fpm_conf.sh)
	 * — used only as a display fallback if max_listen_queue is ever absent
	 * from the status response; the live value from FPM is always preferred.
	 */
	const DEFAULT_LISTEN_BACKLOG = 2048;

	/** @var CCWP_Metrics_Fetcher */
	private $fetcher;

	public function __construct( CCWP_Metrics_Fetcher $fetcher ) {
		$this->fetcher = $fetcher;
	}

	public function get_fetcher() {
		return $this->fetcher;
	}

	public function is_reachable() {
		return $this->fetcher->is_reachable();
	}

	/**
	 * Fetches and normalizes a live snapshot. Returns WP_Error only when the
	 * host is entirely unreachable; partial upstream failures (e.g. nginx
	 * status parsed but FPM didn't) still return an array with the failed
	 * side's fields left at their defaults, so the UI can render what it has.
	 *
	 * @return array|WP_Error
	 */
	public function get_live_snapshot() {
		$fpm_raw = $this->fetcher->get_raw( '/fpm-status?full&json' );

		$fpm = null;
		if ( ! is_wp_error( $fpm_raw ) ) {
			$fpm = CCWP_Fpm_Status_Parser::parse_json( $fpm_raw );
			if ( null === $fpm ) {
				// JSON parse failed or shape was unexpected — try the
				// plain-text endpoint as a pool-level-only fallback.
				$fpm_plain_raw = $this->fetcher->get_raw( '/fpm-status' );
				if ( ! is_wp_error( $fpm_plain_raw ) ) {
					$fpm = CCWP_Fpm_Status_Parser::parse_plain_text( $fpm_plain_raw );
				}
			}
		}

		$nginx_raw = $this->fetcher->get_raw( '/nginx_status' );
		$nginx     = is_wp_error( $nginx_raw ) ? null : CCWP_Nginx_Status_Parser::parse( $nginx_raw );

		if ( null === $fpm && null === $nginx ) {
			return new WP_Error(
				'ccwp_no_data',
				__( 'The internal metrics endpoint did not return usable data.', 'code-capsules-performance-monitor' )
			);
		}

		return $this->derive( $fpm, $nginx );
	}

	/**
	 * All derived/business-logic fields live here so parsers and templates
	 * stay dumb.
	 *
	 * @param array|null $fpm
	 * @param array|null $nginx
	 * @return array
	 */
	private function derive( $fpm, $nginx ) {
		$processes = ( $fpm && ! empty( $fpm['processes'] ) ) ? $fpm['processes'] : array();

		// Build time / memory per page are averaged over workers that have
		// actually completed at least one request (a freshly spawned idle
		// worker with 0 requests has no meaningful duration to include).
		$completed = array_filter( $processes, static function ( $p ) {
			return isset( $p['requests'] ) && $p['requests'] > 0;
		} );

		$avg_build_ms = null;
		$avg_memory   = null;
		if ( ! empty( $completed ) ) {
			$total_us  = array_sum( array_column( $completed, 'request_duration_us' ) );
			$total_mem = array_sum( array_column( $completed, 'last_request_memory' ) );
			$count     = count( $completed );
			$avg_build_ms = round( ( $total_us / $count ) / 1000, 1 );
			$avg_memory   = (int) round( $total_mem / $count );
		}

		$total_workers  = $fpm['total_processes'] ?? null;
		$active_workers = $fpm['active_processes'] ?? null;
		$idle_workers   = $fpm['idle_processes'] ?? null;

		$busy_ratio = null;
		if ( $total_workers ) {
			$busy_ratio = $active_workers / $total_workers;
		}

		$listen_queue     = $fpm['listen_queue'] ?? null;
		$max_listen_queue = $fpm['max_listen_queue'] ?? self::DEFAULT_LISTEN_BACKLOG;

		$health = $this->derive_health( $busy_ratio, $listen_queue, $avg_build_ms, $fpm, $nginx );

		return array(
			'fetched_at'   => time(),
			'fpm_ok'       => null !== $fpm,
			'nginx_ok'     => null !== $nginx,
			'health'       => $health,
			'stats'        => array(
				'workers_busy'      => $active_workers,
				'workers_idle'      => $idle_workers,
				'workers_total'     => $total_workers,
				'avg_build_ms'      => $avg_build_ms,
				'avg_memory_bytes'  => $avg_memory,
				'listen_queue'      => $listen_queue,
				'max_listen_queue'  => $max_listen_queue,
				'uptime_seconds'    => $fpm['start_since'] ?? null,
				'requests_served'   => $fpm['accepted_conn'] ?? null,
				'max_children_hit'  => $fpm['max_children_reached'] ?? null,
				'slow_requests'     => $fpm['slow_requests'] ?? null,
				'nginx_active_conn' => $nginx['active_connections'] ?? null,
				'nginx_requests'    => $nginx['requests'] ?? null,
			),
			'workers'      => $this->sanitize_processes( $processes ),
			'comfort_zone_ms' => self::COMFORT_ZONE_MS,
		);
	}

	/**
	 * @return array{status:string,label:string,message:string,insights:array}
	 */
	private function derive_health( $busy_ratio, $listen_queue, $avg_build_ms, $fpm, $nginx ) {
		$insights = array();
		$status   = 'healthy';

		if ( null !== $busy_ratio && $busy_ratio >= self::BUSY_RATIO_WARNING ) {
			$status     = ( 1.0 === (float) $busy_ratio ) ? 'critical' : 'warning';
			$insights[] = array(
				'level' => $status,
				'text'  => __( 'All workers were recently busy at the same time. Occasional spikes are fine — if this happens often, consider scaling up workers or adding a replica.', 'code-capsules-performance-monitor' ),
			);
		} else {
			$insights[] = array(
				'level' => 'good',
				'text'  => __( 'Plenty of headroom right now — your site can absorb a sudden traffic spike without slowing down.', 'code-capsules-performance-monitor' ),
			);
		}

		if ( $listen_queue ) {
			$status     = 'critical';
			$insights[] = array(
				'level' => 'critical',
				'text'  => __( 'Visitors are currently waiting in the connection queue — the site is at capacity.', 'code-capsules-performance-monitor' ),
			);
		}

		if ( null !== $avg_build_ms ) {
			if ( $avg_build_ms <= self::COMFORT_ZONE_MS ) {
				$insights[] = array(
					'level' => 'good',
					/* translators: %1$s: average page build time in ms, %2$d: comfort-zone threshold in ms */
					'text'  => sprintf( __( 'PHP is where the time goes — %1$sms is PHP running your plugins and theme, well under the %2$dms comfort zone.', 'code-capsules-performance-monitor' ), $avg_build_ms, self::COMFORT_ZONE_MS ),
				);
			} else {
				if ( 'critical' !== $status ) {
					$status = 'warning';
				}
				$insights[] = array(
					'level' => 'warning',
					/* translators: %1$s: average page build time in ms, %2$d: comfort-zone threshold in ms */
					'text'  => sprintf( __( 'Pages are averaging %1$sms to build, above the %2$dms comfort zone. Profile slow plugins or add object caching.', 'code-capsules-performance-monitor' ), $avg_build_ms, self::COMFORT_ZONE_MS ),
				);
			}
		}

		if ( null === $fpm ) {
			$insights[] = array(
				'level' => 'warning',
				'text'  => __( 'PHP-FPM worker data is currently unavailable — showing web server data only.', 'code-capsules-performance-monitor' ),
			);
		}
		if ( null === $nginx ) {
			$insights[] = array(
				'level' => 'warning',
				'text'  => __( 'Web server connection data is currently unavailable — showing PHP worker data only.', 'code-capsules-performance-monitor' ),
			);
		}

		$labels = array(
			'healthy'  => __( 'Healthy', 'code-capsules-performance-monitor' ),
			'warning'  => __( 'Busy', 'code-capsules-performance-monitor' ),
			'critical' => __( 'At capacity', 'code-capsules-performance-monitor' ),
		);

		$messages = array(
			'healthy'  => __( 'Your workers are keeping up.', 'code-capsules-performance-monitor' ),
			'warning'  => __( 'Your workers are under pressure.', 'code-capsules-performance-monitor' ),
			'critical' => __( 'Your site is at capacity right now.', 'code-capsules-performance-monitor' ),
		);

		return array(
			'status'   => $status,
			'label'    => $labels[ $status ],
			'message'  => $messages[ $status ],
			'insights' => $insights,
		);
	}

	/**
	 * Defense in depth beyond the capability checks that gate this data from
	 * ever reaching an unauthenticated visitor: FPM's per-worker "request
	 * uri" can include sensitive query strings (password-reset tokens,
	 * nonces) from whatever was recently served. We only ever display the
	 * path, never the query string, even to the site admins who are the
	 * only audience for this screen.
	 *
	 * @param array $processes
	 * @return array
	 */
	private function sanitize_processes( array $processes ) {
		return array_map( static function ( $p ) {
			if ( ! empty( $p['request_uri'] ) ) {
				$path             = wp_parse_url( $p['request_uri'], PHP_URL_PATH );
				$p['request_uri'] = is_string( $path ) ? $path : '';
			}
			return $p;
		}, $processes );
	}
}
