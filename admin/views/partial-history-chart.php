<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="ccwp-card">
	<div class="ccwp-card__head ccwp-card__head--row">
		<div>
			<h2><?php esc_html_e( 'Page build time', 'code-capsules-performance-monitor' ); ?></h2>
			<p class="ccwp-card__desc" data-field="chart-desc">
				<?php esc_html_e( 'Time PHP spends building each page (before it reaches the visitor). Lower is faster.', 'code-capsules-performance-monitor' ); ?>
			</p>
		</div>
		<div class="ccwp-tabs" id="ccwp-range-tabs" role="tablist">
			<?php foreach ( $ranges as $ccwp_range_key => $ccwp_range ) : ?>
				<a
					href="#"
					class="ccwp-tabs__tab"
					role="tab"
					data-range="<?php echo esc_attr( $ccwp_range_key ); ?>"
				><?php echo esc_html( $ccwp_range['label'] ); ?></a>
			<?php endforeach; ?>
		</div>
	</div>

	<p class="ccwp-chart-stats" data-field="chart-stats"></p>

	<div class="ccwp-chart-wrap">
		<canvas id="ccwp-build-time-chart" height="220" role="img" aria-label="<?php esc_attr_e( 'Page build time over the selected time range', 'code-capsules-performance-monitor' ); ?>"></canvas>
	</div>

	<p class="ccwp-chart-gap-notice" id="ccwp-chart-gap-notice" hidden>
		<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
		<span><?php esc_html_e( 'This chart may have gaps if scheduled tasks (WP-Cron) haven\'t been running reliably on this site.', 'code-capsules-performance-monitor' ); ?></span>
		<span data-field="gap-cron-detail"></span>
	</p>
</div>
