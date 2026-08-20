<?php
/**
 * Drives the history sampler on a WP-Cron schedule.
 *
 * wp-cron reliability is a known weak point on this exact hosting stack —
 * wordpress_git_docker's own readme recommends DISABLE_WP_CRON=true, and
 * had to build its own internal loopback cron-trigger loop
 * (WP_CRON_TRIGGER_ENABLED, run.sh) because the normal page-load-triggered
 * pseudo-cron self-request gets blocked by DISABLE_PUBLIC_WP_CRON. This
 * sampler rides the same wp-cron primitive and inherits that fragility: on
 * a low-traffic capsule with wp-cron effectively idle, history will have
 * real gaps. We don't hide that — CCWP_History_Db::get_freshness() feeds an
 * explicit gap-disclosure notice in the chart UI — but we do a best-effort
 * self-heal on every wp-admin load: re-register the schedule if it fell off,
 * and take one immediate catch-up sample if the last one is stale. This
 * can't recreate genuinely missed history, but it stops a gap from growing
 * further while someone is actually looking at the page.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CCWP_Sampler_Cron {

	const CRON_HOOK          = 'ccwp_sample_event';
	const CRON_SCHEDULE      = 'ccwp_one_minute';
	const SELF_HEAL_LOCK     = 'ccwp_self_heal_lock';
	const STALE_THRESHOLD    = 3 * MINUTE_IN_SECONDS; // 3x the intended interval.

	/** @var CCWP_Metrics_Snapshot */
	private $snapshot;

	/** @var CCWP_History_Db */
	private $history;

	public function __construct( CCWP_Metrics_Snapshot $snapshot, CCWP_History_Db $history ) {
		$this->snapshot = $snapshot;
		$this->history  = $history;

		add_filter( 'cron_schedules', array( $this, 'register_schedule' ) );
		add_action( self::CRON_HOOK, array( $this, 'run_sample' ) );
		add_action( 'admin_init', array( $this, 'maybe_self_heal' ) );
	}

	/**
	 * @param array $schedules
	 * @return array
	 */
	public function register_schedule( $schedules ) {
		$schedules[ self::CRON_SCHEDULE ] = array(
			'interval' => MINUTE_IN_SECONDS,
			'display'  => __( 'Every minute (Code Capsules Performance Monitor sampler)', 'code-capsules-performance-monitor' ),
		);
		return $schedules;
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time(), self::CRON_SCHEDULE, self::CRON_HOOK );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Cron callback: takes one sample and runs rollup/prune. No-ops quietly
	 * (does not accumulate rows, does not log noisily) when this isn't a
	 * Code Capsules WordPress Capsule — the schedule stays registered so a
	 * later migration onto Code Capsules starts working automatically once
	 * the fetcher's reachability cache clears.
	 */
	public function run_sample() {
		if ( ! $this->snapshot->is_reachable() ) {
			return;
		}

		$live = $this->snapshot->get_live_snapshot();
		if ( is_wp_error( $live ) ) {
			return;
		}

		$this->history->insert_raw_sample( $live['stats'] );
		$this->history->rollup_and_prune();
	}

	/**
	 * Best-effort recovery, rate-limited to roughly once a minute so it
	 * doesn't add overhead to every wp-admin request.
	 */
	public function maybe_self_heal() {
		if ( get_transient( self::SELF_HEAL_LOCK ) ) {
			return;
		}
		set_transient( self::SELF_HEAL_LOCK, 1, MINUTE_IN_SECONDS );

		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			self::schedule();
		}

		if ( ! $this->snapshot->is_reachable() ) {
			return;
		}

		$freshness = $this->history->get_freshness();
		$is_stale  = ! $freshness['has_data']
			|| ( time() - $freshness['latest_sample_at'] ) > self::STALE_THRESHOLD;

		if ( $is_stale ) {
			$this->run_sample();
		}
	}
}
