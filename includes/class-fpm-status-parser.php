<?php
/**
 * Parses PHP-FPM's status page (wordpress_git_docker's nginx.conf proxies
 * this at /fpm-status on the internal 127.0.0.1:8080 server).
 *
 * We request it as `?full&json`. Whether the nginx internal-server location
 * block actually passes that query string through to php-fpm unmodified is
 * inferred from config, not yet empirically confirmed against a live
 * capsule (see agents/wordpress-metrics-plugin-plan.md, "Key risks" /
 * Phase 0) — so this parser is written to degrade gracefully rather than
 * assume the ideal shape: JSON decode failure, or JSON without a
 * `processes` array (i.e. `full` wasn't honored), both fall back to
 * pool-level-only data instead of erroring.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CCWP_Fpm_Status_Parser {

	/**
	 * @param string $raw Response body from /fpm-status?full&json.
	 * @return array|null Normalized data, or null if the body isn't
	 *                     parseable JSON at all (caller should fall back to
	 *                     plain-text parsing).
	 */
	public static function parse_json( $raw ) {
		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return null;
		}

		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) || JSON_ERROR_NONE !== json_last_error() ) {
			return null;
		}

		return self::normalize( $data );
	}

	/**
	 * Fallback for the plain-text status format (used if the JSON request
	 * failed, or if a customer's NGINX_EXTRA_CONF somehow interferes with
	 * the query string). Only pool-level fields are available in this
	 * format — no per-worker detail.
	 *
	 * @param string $raw Response body from /fpm-status (no query string).
	 * @return array|null
	 */
	public static function parse_plain_text( $raw ) {
		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return null;
		}

		$fields = array(
			'pool'                 => '/^pool:\s*(.+)$/mi',
			'process_manager'      => '/^process manager:\s*(.+)$/mi',
			'start_since'          => '/^start since:\s*(\d+)$/mi',
			'accepted_conn'        => '/^accepted conn:\s*(\d+)$/mi',
			'listen_queue'         => '/^listen queue:\s*(\d+)$/mi',
			'max_listen_queue'     => '/^max listen queue:\s*(\d+)$/mi',
			'listen_queue_len'     => '/^listen queue len:\s*(\d+)$/mi',
			'idle_processes'       => '/^idle processes:\s*(\d+)$/mi',
			'active_processes'     => '/^active processes:\s*(\d+)$/mi',
			'total_processes'      => '/^total processes:\s*(\d+)$/mi',
			'max_active_processes' => '/^max active processes:\s*(\d+)$/mi',
			'max_children_reached' => '/^max children reached:\s*(\d+)$/mi',
			'slow_requests'        => '/^slow requests:\s*(\d+)$/mi',
		);

		$result = array();
		foreach ( $fields as $key => $pattern ) {
			if ( preg_match( $pattern, $raw, $m ) ) {
				$result[ $key ] = is_numeric( $m[1] ) ? (int) $m[1] : trim( $m[1] );
			}
		}

		if ( empty( $result ) ) {
			return null;
		}

		$result['processes'] = array();
		return $result;
	}

	/**
	 * @param array $data Decoded JSON from php-fpm's status page.
	 * @return array
	 */
	private static function normalize( array $data ) {
		$get_int = static function ( $arr, $key ) {
			return isset( $arr[ $key ] ) ? (int) $arr[ $key ] : null;
		};

		$normalized = array(
			'pool'                 => isset( $data['pool'] ) ? (string) $data['pool'] : '',
			'process_manager'      => isset( $data['process manager'] ) ? (string) $data['process manager'] : '',
			'start_since'          => $get_int( $data, 'start since' ),
			'accepted_conn'        => $get_int( $data, 'accepted conn' ),
			'listen_queue'         => $get_int( $data, 'listen queue' ),
			'max_listen_queue'     => $get_int( $data, 'max listen queue' ),
			'listen_queue_len'     => $get_int( $data, 'listen queue len' ),
			'idle_processes'       => $get_int( $data, 'idle processes' ),
			'active_processes'     => $get_int( $data, 'active processes' ),
			'total_processes'      => $get_int( $data, 'total processes' ),
			'max_active_processes' => $get_int( $data, 'max active processes' ),
			'max_children_reached' => $get_int( $data, 'max children reached' ),
			'slow_requests'        => $get_int( $data, 'slow requests' ),
			'processes'            => array(),
		);

		if ( ! empty( $data['processes'] ) && is_array( $data['processes'] ) ) {
			foreach ( $data['processes'] as $proc ) {
				if ( ! is_array( $proc ) ) {
					continue;
				}
				$normalized['processes'][] = array(
					'pid'                 => isset( $proc['pid'] ) ? (int) $proc['pid'] : 0,
					'state'                => isset( $proc['state'] ) ? (string) $proc['state'] : 'Unknown',
					'start_since'          => isset( $proc['start since'] ) ? (int) $proc['start since'] : 0,
					'requests'             => isset( $proc['requests'] ) ? (int) $proc['requests'] : 0,
					'request_duration_us'  => isset( $proc['request duration'] ) ? (int) $proc['request duration'] : 0,
					'request_method'       => isset( $proc['request method'] ) ? (string) $proc['request method'] : '',
					'request_uri'          => isset( $proc['request uri'] ) ? (string) $proc['request uri'] : '',
					'content_length'       => isset( $proc['content length'] ) ? (int) $proc['content length'] : 0,
					'user'                 => isset( $proc['user'] ) ? (string) $proc['user'] : '',
					'script'               => isset( $proc['script'] ) ? (string) $proc['script'] : '',
					'last_request_cpu'     => isset( $proc['last request cpu'] ) ? (float) $proc['last request cpu'] : 0.0,
					'last_request_memory'  => isset( $proc['last request memory'] ) ? (int) $proc['last request memory'] : 0,
				);
			}
		}

		return $normalized;
	}
}
