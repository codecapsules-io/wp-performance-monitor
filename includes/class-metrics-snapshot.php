<?php
/**
 * Orchestrates the fetcher + parsers + the capsule's own sizing into one
 * normalized "snapshot" and derives every UI-facing value (health status,
 * comfort-zone thresholds, plain-language insights) from it. All business
 * logic that decides what counts as "healthy" vs "degraded" lives here and
 * only here — parsers stay dumb, view templates stay dumb, this class is the
 * one place to change thresholds.
 *
 * Two things changed in 0.2.0, both because the runtime moved on:
 *
 *  1. The worker pool runs `pm = dynamic`, so PHP-FPM's "total processes" is
 *     how many workers are spawned at this instant, not the ceiling. Busy
 *     ratios are now measured against `pm.max_children`, read from the
 *     capsule's environment (CCWP_Capsule_Sizing). Measuring against the
 *     spawned count made a quiet capsule look permanently saturated.
 *
 *  2. The runtime no longer lets requests pile up in PHP-FPM's listen queue.
 *     nginx caps concurrent PHP requests at CC_SIZING_PHP_MAX_INFLIGHT and
 *     answers 503 + Retry-After past it, so "listen queue" is near-zero by
 *     design and is no longer a useful headline. Pressure is now measured as
 *     in-flight PHP requests against that admission cap.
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

	/** In-flight ratio against the admission cap at/above which visitors are close to being shed. */
	const INFLIGHT_RATIO_WARNING = 0.8;

	/** wordpress_docker's default listen.backlog (scripts/configure_wordpress_fpm_conf.sh)
	 * — used only as a display fallback if max_listen_queue is ever absent
	 * from the status response; the live value from FPM is always preferred.
	 */
	const DEFAULT_LISTEN_BACKLOG = 2048;

	/** @var CCWP_Metrics_Fetcher */
	private $fetcher;

	/** @var CCWP_Capsule_Sizing */
	private $sizing;

	/** @var CCWP_History_Db|null Supplies the counter deltas behind the traffic rates. */
	private $history;

	/** @var CCWP_Site_Health_Probe|null */
	private $site_health;

	public function __construct(
		CCWP_Metrics_Fetcher $fetcher,
		?CCWP_Capsule_Sizing $sizing = null,
		?CCWP_History_Db $history = null,
		?CCWP_Site_Health_Probe $site_health = null
	) {
		$this->fetcher     = $fetcher;
		$this->sizing      = $sizing ? $sizing : new CCWP_Capsule_Sizing();
		$this->history     = $history;
		$this->site_health = $site_health;
	}

	public function get_fetcher() {
		return $this->fetcher;
	}

	public function get_sizing() {
		return $this->sizing;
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

		$spawned_workers = $fpm['total_processes'] ?? null;
		$active_workers  = $fpm['active_processes'] ?? null;
		$idle_workers    = $fpm['idle_processes'] ?? null;

		// The real ceiling, when the capsule tells us what it is. Falling back
		// to the spawned count keeps the plugin working (with 0.1.x's
		// behaviour) on anything that isn't a sized Code Capsules runtime.
		$max_workers = $this->sizing->max_workers();
		$ceiling     = ( null !== $max_workers ) ? $max_workers : $spawned_workers;

		$busy_ratio = null;
		if ( $ceiling ) {
			$busy_ratio = $active_workers / $ceiling;
		}

		$listen_queue     = $fpm['listen_queue'] ?? null;
		$max_listen_queue = $fpm['max_listen_queue'] ?? self::DEFAULT_LISTEN_BACKLOG;

		// Concurrent PHP requests nginx is holding open against the upstream:
		// the ones a worker is executing, plus the ones accepted and waiting
		// for a worker. This is the quantity the admission cap is applied to.
		// It is a close proxy rather than nginx's own counter — nginx does not
		// expose per-upstream connection counts through stub_status.
		$inflight = null;
		if ( null !== $active_workers ) {
			$inflight = $active_workers + (int) $listen_queue;
		}
		$max_inflight = $this->sizing->max_inflight();

		$inflight_ratio = null;
		if ( $max_inflight && null !== $inflight ) {
			$inflight_ratio = $inflight / $max_inflight;
		}

		$nginx_requests = $nginx['requests'] ?? null;
		$fpm_requests   = $fpm['accepted_conn'] ?? null;

		$rates       = $this->history ? $this->history->get_recent_rates() : null;
		$page_cache  = $this->sizing->page_cache();
		$autoload    = $this->site_health ? $this->site_health->get() : null;
		$cron        = $this->sizing->cron_trigger();

		$health = $this->derive_health(
			array(
				'busy_ratio'        => $busy_ratio,
				'inflight_ratio'    => $inflight_ratio,
				'inflight'          => $inflight,
				'max_inflight'      => $max_inflight,
				'avg_build_ms'      => $avg_build_ms,
				'max_children_hit'  => $fpm['max_children_reached'] ?? null,
				'slow_requests'     => $fpm['slow_requests'] ?? null,
				'page_cache'        => $page_cache,
				'autoload'          => $autoload,
				'rates'             => $rates,
				'fpm'               => $fpm,
				'nginx'             => $nginx,
			)
		);

		return array(
			'fetched_at'      => time(),
			'fpm_ok'          => null !== $fpm,
			'nginx_ok'        => null !== $nginx,
			'health'          => $health,
			'stats'           => array(
				'workers_busy'      => $active_workers,
				'workers_idle'      => $idle_workers,
				'workers_spawned'   => $spawned_workers,
				'workers_max'       => $max_workers,
				// Kept for backward compatibility with 0.1.x history rows and
				// any external reader: the pool size as FPM reports it.
				'workers_total'     => $spawned_workers,
				'avg_build_ms'      => $avg_build_ms,
				'avg_memory_bytes'  => $avg_memory,
				'inflight'          => $inflight,
				'max_inflight'      => $max_inflight,
				'listen_queue'      => $listen_queue,
				'max_listen_queue'  => $max_listen_queue,
				'uptime_seconds'    => $fpm['start_since'] ?? null,
				'requests_served'   => $fpm_requests,
				'max_children_hit'  => $fpm['max_children_reached'] ?? null,
				'slow_requests'     => $fpm['slow_requests'] ?? null,
				'nginx_active_conn' => $nginx['active_connections'] ?? null,
				'nginx_requests'    => $nginx_requests,
			),
			'capacity'        => $this->derive_capacity(),
			'page_cache'      => $page_cache,
			'autoload'        => $autoload,
			'cron_trigger'    => $cron,
			'rates'           => $rates,
			'workers'         => $this->sanitize_processes( $processes ),
			'comfort_zone_ms' => self::COMFORT_ZONE_MS,
		);
	}

	/**
	 * The capsule's own sizing decisions, for the "capacity" card. Null on
	 * any host that isn't a sized Code Capsules runtime.
	 *
	 * @return array|null
	 */
	private function derive_capacity() {
		if ( ! $this->sizing->is_available() ) {
			return null;
		}

		$constraint = $this->sizing->binding_constraint();

		$explanations = array(
			'cpu'    => __( 'Your worker count is capped by this capsule\'s CPU quota, not its memory. More memory would not add workers; more CPU would.', 'code-capsules-performance-monitor' ),
			'memory' => __( 'Your worker count is capped by this capsule\'s memory, not its CPU. More memory would add workers.', 'code-capsules-performance-monitor' ),
			'both'   => __( 'CPU and memory cap your worker count equally — scaling either on its own would not add workers.', 'code-capsules-performance-monitor' ),
			'floor'  => __( 'This capsule runs the minimum pool of 3 workers, which is more than its CPU and memory budget alone would allow. That floor is deliberate, so one slow request cannot stall the whole site — but a heavy site (WooCommerce, a page builder) wants a bigger plan.', 'code-capsules-performance-monitor' ),
		);

		return array(
			'max_workers'         => $this->sizing->max_workers(),
			'max_inflight'        => $this->sizing->max_inflight(),
			'memory_mb'           => $this->sizing->get( 'mem_mb' ),
			'cpu_millicores'      => $this->sizing->get( 'cpu_mc' ),
			'php_memory_limit_mb' => $this->sizing->get( 'php_memory_limit_mb' ),
			'worker_budget_mb'    => $this->sizing->get( 'worker_mb' ),
			'workers_if_memory'   => $this->sizing->get( 'fpm_mem_based' ),
			'workers_if_cpu'      => $this->sizing->get( 'fpm_cpu_based' ),
			'nginx_workers'       => $this->sizing->get( 'nginx_workers' ),
			'constraint'          => $constraint,
			'constraint_text'     => ( $constraint && isset( $explanations[ $constraint ] ) ) ? $explanations[ $constraint ] : '',
		);
	}

	/**
	 * @param array $ctx
	 * @return array{status:string,label:string,message:string,insights:array}
	 */
	private function derive_health( array $ctx ) {
		$insights = array();
		$status   = 'healthy';

		$escalate = static function ( $current, $to ) {
			$order = array( 'healthy' => 0, 'warning' => 1, 'critical' => 2 );
			return ( $order[ $to ] > $order[ $current ] ) ? $to : $current;
		};

		// --- Worker pool, measured against the real ceiling ----------------
		if ( null !== $ctx['busy_ratio'] && $ctx['busy_ratio'] >= self::BUSY_RATIO_WARNING ) {
			$status     = $escalate( $status, ( $ctx['busy_ratio'] >= 1.0 ) ? 'critical' : 'warning' );
			$insights[] = array(
				'level' => $status,
				'text'  => __( 'Most of your worker pool is busy at once. Occasional spikes are fine — if this happens often, consider scaling up.', 'code-capsules-performance-monitor' ),
			);
		} else {
			$insights[] = array(
				'level' => 'good',
				'text'  => __( 'Plenty of headroom right now — your site can absorb a sudden traffic spike without slowing down.', 'code-capsules-performance-monitor' ),
			);
		}

		// PHP-FPM counts every time it wanted another worker and had already
		// reached pm.max_children. Unlike the instantaneous busy ratio this is
		// cumulative since the pool started, so it catches spikes nobody was
		// watching. It is the honest answer to "has this ever actually maxed out?".
		if ( ! empty( $ctx['max_children_hit'] ) ) {
			$status     = $escalate( $status, 'warning' );
			$insights[] = array(
				'level' => 'warning',
				'text'  => sprintf(
					/* translators: %s: number of times the worker pool hit its ceiling */
					_n(
						'The worker pool has hit its ceiling %s time since it started. At that moment, new requests had to wait for a worker to free up.',
						'The worker pool has hit its ceiling %s times since it started. At those moments, new requests had to wait for a worker to free up.',
						(int) $ctx['max_children_hit'],
						'code-capsules-performance-monitor'
					),
					number_format_i18n( (int) $ctx['max_children_hit'] )
				),
			);
		}

		// --- Admission control: the real "visitors turned away" signal -----
		if ( null !== $ctx['inflight_ratio'] ) {
			if ( $ctx['inflight_ratio'] >= 1.0 ) {
				$status     = $escalate( $status, 'critical' );
				$insights[] = array(
					'level' => 'critical',
					'text'  => __( 'Your site is at its admission limit. New visitors are being shown a "try again shortly" page instead of waiting in a queue — that is deliberate, so the capsule stays responsive, but it means traffic is being turned away right now.', 'code-capsules-performance-monitor' ),
				);
			} elseif ( $ctx['inflight_ratio'] >= self::INFLIGHT_RATIO_WARNING ) {
				$status     = $escalate( $status, 'warning' );
				$insights[] = array(
					'level' => 'warning',
					'text'  => sprintf(
						/* translators: %1$s: in-flight PHP requests, %2$s: the admission limit */
						__( '%1$s of %2$s PHP request slots are in use. Past the limit, new visitors get a "try again shortly" page rather than a slow one.', 'code-capsules-performance-monitor' ),
						number_format_i18n( (int) $ctx['inflight'] ),
						number_format_i18n( (int) $ctx['max_inflight'] )
					),
				);
			}
		}

		// --- Page cache: decides whether PHP is involved at all ------------
		if ( ! empty( $ctx['page_cache']['available'] ) ) {
			if ( empty( $ctx['page_cache']['enabled'] ) ) {
				$status     = $escalate( $status, 'warning' );
				$insights[] = array(
					'level' => 'warning',
					'text'  => __( 'The page cache is switched off, so every visitor is served by a PHP worker. Turning it on is usually the single biggest win available to this site.', 'code-capsules-performance-monitor' ),
				);
			} elseif ( isset( $ctx['rates']['offload_ratio'] ) && null !== $ctx['rates']['offload_ratio'] ) {
				$pct = (int) round( $ctx['rates']['offload_ratio'] * 100 );
				if ( $pct >= 50 ) {
					$insights[] = array(
						'level' => 'good',
						/* translators: %d: percentage of requests served without PHP */
						'text'  => sprintf( __( 'About %d%% of requests are served from the page cache or as static files, without waking a PHP worker at all.', 'code-capsules-performance-monitor' ), $pct ),
					);
				} else {
					$insights[] = array(
						'level' => 'warning',
						/* translators: %d: percentage of requests served without PHP */
						'text'  => sprintf( __( 'Only about %d%% of requests avoid PHP. The page cache is on, but most traffic is skipping it — logged-in visitors, carts, checkout, search and the REST API are never cached.', 'code-capsules-performance-monitor' ), $pct ),
					);
				}
			}
		}

		// --- Build time ----------------------------------------------------
		if ( null !== $ctx['avg_build_ms'] ) {
			if ( $ctx['avg_build_ms'] <= self::COMFORT_ZONE_MS ) {
				$insights[] = array(
					'level' => 'good',
					/* translators: %1$s: average page build time in ms, %2$d: comfort-zone threshold in ms */
					'text'  => sprintf( __( 'PHP is where the time goes — %1$sms is PHP running your plugins and theme, well under the %2$dms comfort zone.', 'code-capsules-performance-monitor' ), $ctx['avg_build_ms'], self::COMFORT_ZONE_MS ),
				);
			} else {
				$status     = $escalate( $status, 'warning' );
				$insights[] = array(
					'level' => 'warning',
					/* translators: %1$s: average page build time in ms, %2$d: comfort-zone threshold in ms */
					'text'  => sprintf( __( 'Pages are averaging %1$sms to build, above the %2$dms comfort zone. Profile slow plugins or add object caching.', 'code-capsules-performance-monitor' ), $ctx['avg_build_ms'], self::COMFORT_ZONE_MS ),
				);
			}
		}

		// --- Autoloaded options: the most actionable in-site cause ---------
		if ( is_array( $ctx['autoload'] ) && 'warning' === $ctx['autoload']['level'] ) {
			$status     = $escalate( $status, 'warning' );
			$insights[] = array(
				'level' => 'warning',
				'text'  => sprintf(
					/* translators: %1$s: number of autoloaded option rows, %2$s: their total size */
					__( 'This site autoloads %1$s option rows (%2$s) on every single page load. That cost is paid before your theme renders anything — usually a sign of plugins left behind after deactivation.', 'code-capsules-performance-monitor' ),
					number_format_i18n( $ctx['autoload']['rows'] ),
					size_format( $ctx['autoload']['bytes'] )
				),
			);
		}

		// --- Slow requests --------------------------------------------------
		if ( ! empty( $ctx['slow_requests'] ) ) {
			$insights[] = array(
				'level' => 'warning',
				'text'  => sprintf(
					/* translators: %s: number of slow requests */
					__( 'PHP-FPM has logged %s slow request(s) since it started — individual pages that took long enough to be worth tracing.', 'code-capsules-performance-monitor' ),
					number_format_i18n( (int) $ctx['slow_requests'] )
				),
			);
		}

		// --- Partial-data disclosures ---------------------------------------
		if ( null === $ctx['fpm'] ) {
			$insights[] = array(
				'level' => 'warning',
				'text'  => __( 'PHP-FPM worker data is currently unavailable — showing web server data only.', 'code-capsules-performance-monitor' ),
			);
		}
		if ( null === $ctx['nginx'] ) {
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
