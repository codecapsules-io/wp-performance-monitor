<?php
/**
 * Parses nginx's stub_status output (proxied at /nginx_status on the
 * internal 127.0.0.1:8080 server). Format has been stable across nginx
 * versions for a long time, but a customer's NGINX_EXTRA_CONF could in
 * principle interfere — parsed defensively, independent of the FPM parser.
 *
 * Example body:
 *   Active connections: 3
 *   server accepts handled requests
 *    50917 50917 62310
 *   Reading: 0 Writing: 1 Waiting: 2
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CCWP_Nginx_Status_Parser {

	/**
	 * @param string $raw
	 * @return array|null Null if nothing recognizable was found at all.
	 */
	public static function parse( $raw ) {
		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return null;
		}

		$result = array(
			'active_connections' => null,
			'accepts'            => null,
			'handled'            => null,
			'requests'           => null,
			'reading'            => null,
			'writing'            => null,
			'waiting'            => null,
		);

		if ( preg_match( '/Active connections:\s*(\d+)/i', $raw, $m ) ) {
			$result['active_connections'] = (int) $m[1];
		}

		if ( preg_match( '/^\s*(\d+)\s+(\d+)\s+(\d+)\s*$/m', $raw, $m ) ) {
			$result['accepts']  = (int) $m[1];
			$result['handled']  = (int) $m[2];
			$result['requests'] = (int) $m[3];
		}

		if ( preg_match( '/Reading:\s*(\d+)\s*Writing:\s*(\d+)\s*Waiting:\s*(\d+)/i', $raw, $m ) ) {
			$result['reading'] = (int) $m[1];
			$result['writing'] = (int) $m[2];
			$result['waiting'] = (int) $m[3];
		}

		$has_any_value = count( array_filter( $result, static function ( $v ) {
			return null !== $v;
		} ) ) > 0;

		return $has_any_value ? $result : null;
	}
}
