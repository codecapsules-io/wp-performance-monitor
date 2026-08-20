<?php
/**
 * Talks to the capsule's internal, loopback-only metrics server
 * (127.0.0.1:8080 — see wordpress_git_docker/nginx.conf). That port is
 * unreachable from outside the pod; the only reason a WordPress plugin can
 * reach it at all is that PHP-FPM and nginx run in the same container, so
 * this HTTP call never leaves the box it's running on.
 *
 * On the vast majority of installs (anything not a Code Capsules WordPress
 * Capsule) this will simply fail to connect — that failure is cached
 * (never the success) so we don't pay a timeout on every admin page load.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CCWP_Metrics_Fetcher {

	const BASE_URL              = 'http://127.0.0.1:8080';
	const TRANSIENT_UNREACHABLE = 'ccwp_host_unreachable';
	const NEGATIVE_CACHE_TTL    = HOUR_IN_SECONDS;
	const TIMEOUT_SECONDS       = 1.5;

	/**
	 * Fetch a path from the internal metrics server.
	 *
	 * @param string $path Path + query string, e.g. '/fpm-status?full&json'.
	 * @return string|WP_Error Response body on success.
	 */
	public function get_raw( $path ) {
		if ( $this->is_http_blocked() ) {
			return new WP_Error(
				'ccwp_http_blocked',
				__( 'Outbound HTTP requests are blocked by this site\'s configuration (WP_HTTP_BLOCK_EXTERNAL), so this plugin cannot reach its own loopback metrics endpoint. Add 127.0.0.1 to WP_ACCESSIBLE_HOSTS to allow it.', 'code-capsules-performance-monitor' )
			);
		}

		if ( $this->is_cached_unreachable() ) {
			return new WP_Error(
				'ccwp_unreachable_cached',
				__( 'The internal metrics endpoint was unreachable on a recent check; not retrying yet.', 'code-capsules-performance-monitor' )
			);
		}

		$response = wp_remote_get(
			self::BASE_URL . $path,
			array(
				'timeout'     => self::TIMEOUT_SECONDS,
				'redirection' => 0,
				'sslverify'   => false,
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->cache_unreachable();
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== (int) $code ) {
			$this->cache_unreachable();
			return new WP_Error(
				'ccwp_bad_status',
				/* translators: %d: HTTP status code */
				sprintf( __( 'Internal metrics endpoint returned HTTP %d.', 'code-capsules-performance-monitor' ), $code )
			);
		}

		// A real response arrived — this host does have the endpoint, so any
		// earlier negative cache no longer applies.
		delete_transient( self::TRANSIENT_UNREACHABLE );

		return wp_remote_retrieve_body( $response );
	}

	/**
	 * Cheap, cached reachability check used to decide whether to show the
	 * "not on Code Capsules" notice instead of attempting live panels.
	 */
	public function is_reachable() {
		if ( $this->is_http_blocked() ) {
			return false;
		}
		if ( $this->is_cached_unreachable() ) {
			return false;
		}
		$result = $this->get_raw( '/nginx_status' );
		return ! is_wp_error( $result );
	}

	/**
	 * Bypasses the negative cache — used by the "Retry" action so a user
	 * migrating onto Code Capsules doesn't have to wait out the TTL.
	 */
	public function force_recheck() {
		delete_transient( self::TRANSIENT_UNREACHABLE );
		return $this->is_reachable();
	}

	private function is_cached_unreachable() {
		return (bool) get_transient( self::TRANSIENT_UNREACHABLE );
	}

	private function cache_unreachable() {
		set_transient( self::TRANSIENT_UNREACHABLE, 1, self::NEGATIVE_CACHE_TTL );
	}

	/**
	 * WP_HTTP_BLOCK_EXTERNAL blocks all outbound WP_Http requests unless the
	 * target host is allowlisted via WP_ACCESSIBLE_HOSTS. We check this
	 * ourselves rather than relying on WP_Error message text, since that
	 * string isn't a stable API across core versions.
	 */
	private function is_http_blocked() {
		if ( ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL ) {
			return false;
		}
		if ( ! defined( 'WP_ACCESSIBLE_HOSTS' ) ) {
			return true;
		}
		$allowed = array_map( 'trim', explode( ',', WP_ACCESSIBLE_HOSTS ) );
		foreach ( $allowed as $host ) {
			if ( '127.0.0.1' === $host || fnmatch( $host, '127.0.0.1' ) ) {
				return false;
			}
		}
		return true;
	}
}
