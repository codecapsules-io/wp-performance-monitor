<?php
/**
 * Page shell. Included from CCWP_Admin_Page::render(), which sets $reachable
 * (bool) and $ranges (CCWP_History_Db::RANGES) before including this file.
 * Everything inside #ccwp-app is populated client-side by assets/js/admin.js
 * via the AJAX endpoints in CCWP_Ajax_Controller — this template only lays
 * out the static skeleton and loading placeholders.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wrap ccwp-page">
	<h1><?php esc_html_e( 'Code Capsules — PHP Workers', 'code-capsules-performance-monitor' ); ?></h1>
	<p class="ccwp-subtitle">
		<?php esc_html_e( 'How many visitors your site can serve at once, and how fast each page is built.', 'code-capsules-performance-monitor' ); ?>
	</p>

	<?php if ( ! $reachable ) : ?>
		<?php include CCWP_PLUGIN_DIR . 'admin/views/partial-unsupported-host-notice.php'; ?>
	<?php else : ?>
		<div id="ccwp-app" class="ccwp-app" aria-live="polite" data-ccwp-status="loading">
			<?php include CCWP_PLUGIN_DIR . 'admin/views/partial-health-banner.php'; ?>
			<?php include CCWP_PLUGIN_DIR . 'admin/views/partial-stat-tiles.php'; ?>
			<?php include CCWP_PLUGIN_DIR . 'admin/views/partial-worker-grid.php'; ?>
			<?php include CCWP_PLUGIN_DIR . 'admin/views/partial-capacity-card.php'; ?>

			<div class="ccwp-grid-two">
				<?php include CCWP_PLUGIN_DIR . 'admin/views/partial-history-chart.php'; ?>
				<?php include CCWP_PLUGIN_DIR . 'admin/views/partial-what-this-means.php'; ?>
			</div>

			<?php include CCWP_PLUGIN_DIR . 'admin/views/partial-flow-diagram.php'; ?>
			<?php include CCWP_PLUGIN_DIR . 'admin/views/partial-worker-table.php'; ?>
		</div>
	<?php endif; ?>
</div>
