<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="ccwp-card">
	<div class="ccwp-card__head">
		<h2><?php esc_html_e( 'Worker pool', 'code-capsules-performance-monitor' ); ?></h2>
		<p class="ccwp-card__desc">
			<?php esc_html_e( 'Each worker builds one page at a time. Your site can serve as many visitors at once as you have workers.', 'code-capsules-performance-monitor' ); ?>
		</p>
	</div>

	<div class="ccwp-worker-grid" id="ccwp-worker-grid" data-field="worker-grid">
		<p class="ccwp-placeholder"><?php esc_html_e( 'Loading…', 'code-capsules-performance-monitor' ); ?></p>
	</div>

	<div class="ccwp-peak-strip" id="ccwp-peak-strip" hidden>
		<span class="dashicons dashicons-warning" aria-hidden="true"></span>
		<p>
			<strong data-field="peak-summary"></strong>
			<span data-field="peak-detail"></span>
		</p>
		<a class="ccwp-peak-strip__cta" href="https://docs.codecapsules.io/products/wordpress-capsule/scale/?utm_source=code-capsules-performance-monitor&amp;utm_medium=plugin&amp;utm_campaign=peak_workers_cta" target="_blank" rel="noopener noreferrer">
			<?php esc_html_e( 'Learn about scaling', 'code-capsules-performance-monitor' ); ?> &rarr;
		</a>
	</div>
</div>
