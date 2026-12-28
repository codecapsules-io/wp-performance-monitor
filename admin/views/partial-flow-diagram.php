<?php
/**
 * The path a request actually takes through the capsule, with the two places
 * it can stop short of a PHP worker:
 *
 *   1. the nginx page cache, which answers without waking PHP at all;
 *   2. admission control, where nginx answers 503 + Retry-After once the
 *      configured number of PHP requests are already in flight.
 *
 * Until 0.2.0 this diagram showed an "FPM queue" stage. That was accurate
 * against the old runtime but is no longer where requests pile up: the
 * current runtime caps concurrency at the nginx upstream
 * (CC_SIZING_PHP_MAX_INFLIGHT) precisely so that a queue never forms, which
 * made the old stage read ~0 no matter how overloaded the site was.
 *
 * Stages carrying a number are measured or counted. The rest are drawn for
 * context, not as timings — nginx stub_status and fpm-status cannot give
 * independent per-stage durations, and inventing them would be worse than
 * omitting them.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="ccwp-card">
	<div class="ccwp-card__head">
		<h2><?php esc_html_e( 'Where a request actually goes', 'code-capsules-performance-monitor' ); ?></h2>
		<p class="ccwp-card__desc">
			<?php esc_html_e( 'Most requests should stop at the page cache. Only what gets past it costs you a PHP worker — and past the admission limit, visitors are turned away rather than queued.', 'code-capsules-performance-monitor' ); ?>
		</p>
	</div>
	<div class="ccwp-flow" id="ccwp-flow" data-field="flow">
		<div class="ccwp-flow__stage">
			<span class="dashicons dashicons-admin-site-alt3" aria-hidden="true"></span>
			<span class="ccwp-flow__label"><?php esc_html_e( 'Visitor', 'code-capsules-performance-monitor' ); ?></span>
		</div>
		<span class="ccwp-flow__arrow" aria-hidden="true">&rarr;</span>

		<div class="ccwp-flow__stage ccwp-flow__stage--illustrative">
			<span class="dashicons dashicons-networking" aria-hidden="true"></span>
			<span class="ccwp-flow__label"><?php esc_html_e( 'Nginx', 'code-capsules-performance-monitor' ); ?></span>
		</div>
		<span class="ccwp-flow__arrow" aria-hidden="true">&rarr;</span>

		<div class="ccwp-flow__stage ccwp-flow__stage--measured" data-stage="cache">
			<span class="dashicons dashicons-database-view" aria-hidden="true"></span>
			<span class="ccwp-flow__label"><?php esc_html_e( 'Page cache', 'code-capsules-performance-monitor' ); ?></span>
			<span class="ccwp-flow__value" data-field="cache-value">&mdash;</span>
			<span class="ccwp-flow__note" data-field="cache-note"><?php esc_html_e( 'answered without PHP', 'code-capsules-performance-monitor' ); ?></span>
		</div>
		<span class="ccwp-flow__arrow" aria-hidden="true">&rarr;</span>

		<div class="ccwp-flow__stage ccwp-flow__stage--measured" data-stage="admission">
			<span class="dashicons dashicons-shield" aria-hidden="true"></span>
			<span class="ccwp-flow__label"><?php esc_html_e( 'Admission', 'code-capsules-performance-monitor' ); ?></span>
			<span class="ccwp-flow__value" data-field="admission-value">&mdash;</span>
			<span class="ccwp-flow__note" data-field="admission-note"><?php esc_html_e( 'PHP requests in flight', 'code-capsules-performance-monitor' ); ?></span>
		</div>
		<span class="ccwp-flow__arrow" aria-hidden="true">&rarr;</span>

		<div class="ccwp-flow__stage ccwp-flow__stage--measured" data-stage="php">
			<span class="dashicons dashicons-performance" aria-hidden="true"></span>
			<span class="ccwp-flow__label"><?php esc_html_e( 'PHP worker', 'code-capsules-performance-monitor' ); ?></span>
			<span class="ccwp-flow__value" data-field="build-value">&mdash;</span>
			<span class="ccwp-flow__badge"><?php esc_html_e( 'measured', 'code-capsules-performance-monitor' ); ?></span>
		</div>
		<span class="ccwp-flow__arrow" aria-hidden="true">&rarr;</span>

		<div class="ccwp-flow__stage">
			<span class="dashicons dashicons-yes" aria-hidden="true"></span>
			<span class="ccwp-flow__label"><?php esc_html_e( 'Response', 'code-capsules-performance-monitor' ); ?></span>
		</div>
	</div>
	<p class="ccwp-flow__footnote" id="ccwp-flow-footnote" hidden data-field="flow-footnote"></p>
</div>
