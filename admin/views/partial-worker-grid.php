<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="ccwp-card">
	<div class="ccwp-card__head">
		<h2><?php esc_html_e( 'Worker pool', 'code-capsules-performance-monitor' ); ?></h2>
		<p class="ccwp-card__desc">
			<?php esc_html_e( 'Each worker builds one page at a time. PHP-FPM starts workers as traffic arrives and stops them when it quietens, so the number of tiles changes — what matters is how many are busy against your ceiling.', 'code-capsules-performance-monitor' ); ?>
		</p>
	</div>

	<p class="ccwp-worker-grid__summary" data-field="pool-summary"></p>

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
