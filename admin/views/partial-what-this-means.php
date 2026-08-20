<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="ccwp-card">
	<div class="ccwp-card__head">
		<h2><?php esc_html_e( 'What this means', 'code-capsules-performance-monitor' ); ?></h2>
		<p class="ccwp-card__desc"><?php esc_html_e( 'Plain-language read on your numbers.', 'code-capsules-performance-monitor' ); ?></p>
	</div>
	<ul class="ccwp-insights" id="ccwp-insights" data-field="insights">
		<li class="ccwp-placeholder"><?php esc_html_e( 'Loading…', 'code-capsules-performance-monitor' ); ?></li>
	</ul>
</div>
