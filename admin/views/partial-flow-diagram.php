<?php
/**
 * Only the PHP-worker stage is a real measured number — nginx_status and
 * fpm-status together don't give us independent per-stage timings for the
 * network/nginx/FPM-queue legs. Rather than inventing numbers those
 * endpoints can't produce (see agents/wordpress-metrics-plugin-plan.md,
 * "Key risks" #2), the other stages are shown as an illustrative sequence
 * with the one real number highlighted, not as if they were all measured
 * the same way.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="ccwp-card">
	<div class="ccwp-card__head">
		<h2><?php esc_html_e( 'Where a request\'s time goes', 'code-capsules-performance-monitor' ); ?></h2>
		<p class="ccwp-card__desc">
			<?php esc_html_e( 'The PHP worker stage is directly measured. The other stages are shown for context, not as measured timings.', 'code-capsules-performance-monitor' ); ?>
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
		<div class="ccwp-flow__stage ccwp-flow__stage--illustrative">
			<span class="dashicons dashicons-randomize" aria-hidden="true"></span>
			<span class="ccwp-flow__label"><?php esc_html_e( 'FPM queue', 'code-capsules-performance-monitor' ); ?></span>
			<span class="ccwp-flow__value" data-field="queue-value">—</span>
		</div>
		<span class="ccwp-flow__arrow" aria-hidden="true">&rarr;</span>
		<div class="ccwp-flow__stage ccwp-flow__stage--measured">
			<span class="dashicons dashicons-performance" aria-hidden="true"></span>
			<span class="ccwp-flow__label"><?php esc_html_e( 'PHP worker', 'code-capsules-performance-monitor' ); ?></span>
			<span class="ccwp-flow__value" data-field="build-value">—</span>
			<span class="ccwp-flow__badge"><?php esc_html_e( 'measured', 'code-capsules-performance-monitor' ); ?></span>
		</div>
		<span class="ccwp-flow__arrow" aria-hidden="true">&rarr;</span>
		<div class="ccwp-flow__stage">
			<span class="dashicons dashicons-yes" aria-hidden="true"></span>
			<span class="ccwp-flow__label"><?php esc_html_e( 'Response', 'code-capsules-performance-monitor' ); ?></span>
		</div>
	</div>
</div>
