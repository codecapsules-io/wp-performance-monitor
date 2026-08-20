<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="ccwp-card ccwp-health-banner ccwp-health-banner--loading" id="ccwp-health-banner" data-status="loading">
	<span class="ccwp-health-banner__icon dashicons dashicons-clock" aria-hidden="true"></span>
	<div class="ccwp-health-banner__body">
		<p class="ccwp-health-banner__message"><?php esc_html_e( 'Loading…', 'code-capsules-performance-monitor' ); ?></p>
	</div>
	<div class="ccwp-health-banner__meta">
		<div class="ccwp-health-banner__meta-item">
			<span class="ccwp-health-banner__meta-value" data-field="overall-status">—</span>
			<span class="ccwp-health-banner__meta-label"><?php esc_html_e( 'overall status', 'code-capsules-performance-monitor' ); ?></span>
		</div>
		<div class="ccwp-health-banner__meta-item">
			<span class="ccwp-health-banner__meta-value" data-field="uptime">—</span>
			<span class="ccwp-health-banner__meta-label"><?php esc_html_e( 'uptime', 'code-capsules-performance-monitor' ); ?></span>
		</div>
		<div class="ccwp-health-banner__meta-item">
			<span class="ccwp-health-banner__meta-value" data-field="requests-served">—</span>
			<span class="ccwp-health-banner__meta-label"><?php esc_html_e( 'requests served', 'code-capsules-performance-monitor' ); ?></span>
		</div>
	</div>
</div>
