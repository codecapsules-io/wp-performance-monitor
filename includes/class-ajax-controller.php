<?php
/**
 * Admin-only AJAX endpoints backing the live-refresh panels and the
 * historical chart. Deliberately registered ONLY as wp_ajax_{action} —
 * never wp_ajax_nopriv_{action} — because the data behind these endpoints
 * (per-worker request URIs, pool internals) is exactly what
 * wordpress_git_docker's own nginx config keeps loopback-only on purpose.
 * Re-exposing it through an unauthenticated route would recreate the
 * information exposure the platform deliberately prevents. No REST route
 * exists for the same reason — admin-ajax.php with a capability + nonce
 * check on every request is sufficient and keeps the review/audit surface
 * smaller.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CCWP_Ajax_Controller {

	const NONCE_ACTION = 'ccwp_admin_nonce';

	/** @var CCWP_Metrics_Snapshot */
	private $snapshot;

	/** @var CCWP_History_Db */
	private $history;

	public function __construct( CCWP_Metrics_Snapshot $snapshot, CCWP_History_Db $history ) {
		$this->snapshot = $snapshot;
		$this->history  = $history;

		add_action( 'wp_ajax_ccwp_live_snapshot', array( $this, 'handle_live_snapshot' ) );
		add_action( 'wp_ajax_ccwp_history_range', array( $this, 'handle_history_range' ) );
		add_action( 'wp_ajax_ccwp_retry_connection', array( $this, 'handle_retry_connection' ) );
	}

	public function handle_live_snapshot() {
		$this->authorize();

		$live = $this->snapshot->get_live_snapshot();
		if ( is_wp_error( $live ) ) {
			wp_send_json_error(
				array( 'message' => $live->get_error_message() ),
				200
			);
		}

		wp_send_json_success( $live );
	}

	public function handle_history_range() {
		$this->authorize();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce already verified in $this->authorize() above; the sniff can't see across the method call.
		$range_key = isset( $_POST['range'] ) ? sanitize_key( wp_unslash( $_POST['range'] ) ) : '';
		if ( ! array_key_exists( $range_key, CCWP_History_Db::RANGES ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown time range.', 'code-capsules-performance-monitor' ) ), 400 );
		}

		wp_send_json_success(
			array(
				'rows'      => $this->history->get_range( $range_key ),
				'peak'      => $this->history->get_today_peak(),
				'freshness' => $this->history->get_freshness(),
			)
		);
	}

	public function handle_retry_connection() {
		$this->authorize();

		$reachable = $this->snapshot->get_fetcher()->force_recheck();
		wp_send_json_success( array( 'reachable' => $reachable ) );
	}

	/**
	 * Every handler calls this first: nonce verification, then an
	 * independent capability check (not just "is this the plugin's own
	 * page" — the page-registration capability alone is not treated as
	 * sufficient here). Ends the request on failure.
	 */
	private function authorize() {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'code-capsules-performance-monitor' ) ), 403 );
		}
	}
}
