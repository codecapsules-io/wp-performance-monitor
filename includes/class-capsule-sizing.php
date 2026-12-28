<?php
/**
 * Reads the capsule's own sizing decisions straight out of the PHP worker's
 * environment.
 *
 * The runtime (wordpress_docker, scripts/lib/resource_sizing.sh) sizes PHP,
 * PHP-FPM and nginx from the container's cgroup limits at startup and
 * exports every value as CC_SIZING_*. The PHP-FPM pool sets `clear_env = no`
 * (scripts/configure_wordpress_fpm_conf.sh), so those variables are present
 * in this very process — no HTTP call, no database query, no new endpoint.
 *
 * This matters because PHP-FPM's own status page cannot tell us the one
 * number the UI needs most: `pm.max_children`. The pool runs `pm = dynamic`,
 * so the status page's "total processes" is how many workers happen to be
 * spawned right now, not how many it is allowed to spawn. Sizing the UI
 * against "total processes" makes an idle capsule look permanently saturated
 * (3 of 3 spawned workers busy reads as 100%, when the ceiling may be 24).
 *
 * Everything here degrades to null on any other host, where the variables
 * simply do not exist.
 *
 * One caveat worth knowing: these variables reach PHP through the FPM
 * master's environment, so they are visible to anything served by PHP-FPM —
 * the admin screen, the AJAX endpoints, and wp-cron when it is dispatched
 * over the runtime's internal loopback HTTP trigger, which is how this
 * platform runs it. They are NOT visible to a process started separately,
 * such as `wp ...` over `docker exec`. A history sample written from such a
 * context simply records a null ceiling rather than a wrong one.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CCWP_Capsule_Sizing {

	/** Written by scripts/configure_nginx_overrides.sh at container start. */
	const CACHE_STATE_FILE = '/var/run/wp-runtime/nginx-cache.env';

	/** Written by the runtime prepend each time WordPress's cron dispatcher really runs. */
	const CRON_HEARTBEAT_FILE = '/var/run/wp-runtime/cron-last-run';

	/** @var array|null Lazily read once per request. */
	private $values = null;

	/**
	 * Every CC_SIZING_* key this plugin uses. Listed explicitly rather than
	 * scanning the environment so a future runtime variable can't silently
	 * change the shape of what we hand the UI.
	 */
	private static $keys = array(
		'MEM_MB',
		'CPU_MC',
		'PHP_MEMORY_LIMIT_MB',
		'WORKER_MB',
		'OPCACHE_MB',
		'RESERVED_MB',
		'BUDGET_MB',
		'FPM_MEM_BASED',
		'FPM_CPU_BASED',
		'FPM_MAX_CHILDREN',
		'FPM_START_SERVERS',
		'FPM_FLOOR_FORCED',
		'NGINX_WORKERS',
		'PHP_MAX_INFLIGHT',
	);

	/**
	 * @return array Map of lowercased key => int, omitting anything absent or
	 *               non-numeric.
	 */
	public function all() {
		if ( null !== $this->values ) {
			return $this->values;
		}

		$this->values = array();
		foreach ( self::$keys as $key ) {
			$raw = getenv( 'CC_SIZING_' . $key );
			if ( false === $raw || ! ctype_digit( (string) $raw ) ) {
				continue;
			}
			$this->values[ strtolower( $key ) ] = (int) $raw;
		}

		return $this->values;
	}

	/**
	 * @param string   $key     Lowercased key, e.g. 'fpm_max_children'.
	 * @param int|null $default
	 * @return int|null
	 */
	public function get( $key, $default = null ) {
		$all = $this->all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * True when this really is a sized Code Capsules runtime. The worker
	 * ceiling is the one value the rest of the plugin cannot do without, so
	 * it alone decides.
	 */
	public function is_available() {
		return null !== $this->get( 'fpm_max_children' );
	}

	/** The real worker ceiling — `pm.max_children`. */
	public function max_workers() {
		return $this->get( 'fpm_max_children' );
	}

	/**
	 * Concurrent PHP requests nginx admits before it answers 503 +
	 * Retry-After instead of queueing (max_children x PHP_INFLIGHT_PER_WORKER).
	 */
	public function max_inflight() {
		return $this->get( 'php_max_inflight' );
	}

	/**
	 * Which limit actually caps the worker pool. The runtime computes a
	 * memory-bound and a CPU-bound worker count and takes the lower of the
	 * two, then applies a floor of 3. Naming the binding one turns "consider
	 * scaling up" into "more CPU would help, more memory would not".
	 *
	 * @return string|null 'floor', 'cpu', 'memory', 'both', or null if unknown.
	 */
	public function binding_constraint() {
		$mem = $this->get( 'fpm_mem_based' );
		$cpu = $this->get( 'fpm_cpu_based' );

		if ( null === $mem || null === $cpu ) {
			return null;
		}

		// The floor overrode both budgets: the pool is larger than either
		// bound wanted, so neither is what's capping it.
		if ( 1 === $this->get( 'fpm_floor_forced', 0 ) ) {
			return 'floor';
		}

		if ( $mem === $cpu ) {
			return 'both';
		}

		return ( $cpu < $mem ) ? 'cpu' : 'memory';
	}

	/**
	 * nginx FastCGI page-cache state. A cache HIT never reaches PHP at all,
	 * so whether this is on is the single biggest factor in how much work
	 * the worker pool is asked to do.
	 *
	 * The state file also carries the purge token; it is deliberately never
	 * read into the returned array, let alone rendered.
	 *
	 * @return array{available:bool,enabled:bool,ttl:int}
	 */
	public function page_cache() {
		$state = array(
			'available' => false,
			'enabled'   => false,
			'ttl'       => 0,
		);

		if ( ! @is_readable( self::CACHE_STATE_FILE ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the file is absent on every non-capsule host; that is an expected state, not an error worth a warning in the log.
			return $state;
		}

		$contents = @file_get_contents( self::CACHE_STATE_FILE ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local runtime state file, not a remote resource; WP_Filesystem is not initialised this early and is not appropriate for /var/run.
		if ( ! is_string( $contents ) || '' === $contents ) {
			return $state;
		}

		$parsed = parse_ini_string( $contents, false, INI_SCANNER_RAW );
		if ( ! is_array( $parsed ) ) {
			return $state;
		}

		$state['available'] = true;
		$state['enabled']   = isset( $parsed['enabled'] ) && '1' === (string) $parsed['enabled'];
		$state['ttl']       = isset( $parsed['ttl'] ) ? (int) $parsed['ttl'] : 0;

		return $state;
	}

	/**
	 * State of the runtime's internal wp-cron trigger loop. This plugin's own
	 * history sampler rides wp-cron, so when history has gaps this is what
	 * explains them.
	 *
	 * @return array{enabled:bool,last_run:int|null}
	 */
	public function cron_trigger() {
		$raw     = getenv( 'WP_CRON_TRIGGER_ENABLED' );
		$off     = array( '0', 'false', 'no', 'off' );
		// Matches the runtime's own rule: only an explicit off value turns it
		// off; unset, empty or a typo means enabled.
		$enabled = ! in_array( strtolower( trim( (string) $raw ) ), $off, true );

		$last_run = null;
		if ( @is_readable( self::CRON_HEARTBEAT_FILE ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- absent on every non-capsule host, and before the first dispatch on a capsule.
			$stamp    = @file_get_contents( self::CRON_HEARTBEAT_FILE ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local runtime state file, see page_cache() above.
			$stamp    = is_string( $stamp ) ? (int) trim( $stamp ) : 0;
			$last_run = $stamp > 0 ? $stamp : null;
		}

		return array(
			'enabled'  => $enabled,
			'last_run' => $last_run,
		);
	}
}
