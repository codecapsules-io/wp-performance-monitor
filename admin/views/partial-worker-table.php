<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="ccwp-card">
	<div class="ccwp-card__head">
		<h2><?php esc_html_e( 'Per-worker detail', 'code-capsules-performance-monitor' ); ?></h2>
		<p class="ccwp-card__desc">
			<?php esc_html_e( 'Drill into each worker\'s last request. Handy for spotting one worker stuck on a slow plugin. Request paths only — never query strings, which can carry sensitive tokens.', 'code-capsules-performance-monitor' ); ?>
		</p>
	</div>
	<table class="wp-list-table widefat fixed striped ccwp-worker-table">
		<thead>
			<tr>
				<th scope="col"><?php esc_html_e( 'Worker', 'code-capsules-performance-monitor' ); ?></th>
				<th scope="col"><?php esc_html_e( 'State', 'code-capsules-performance-monitor' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Last build', 'code-capsules-performance-monitor' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Memory', 'code-capsules-performance-monitor' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Requests served', 'code-capsules-performance-monitor' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Last path', 'code-capsules-performance-monitor' ); ?></th>
			</tr>
		</thead>
		<tbody id="ccwp-worker-table-body" data-field="worker-table-body">
			<tr>
				<td colspan="6" class="ccwp-placeholder"><?php esc_html_e( 'Loading…', 'code-capsules-performance-monitor' ); ?></td>
			</tr>
		</tbody>
	</table>
	<p class="ccwp-worker-table-empty-notice" id="ccwp-worker-table-empty-notice" hidden>
		<?php esc_html_e( 'Per-worker detail is unavailable right now — showing pool-level totals only above.', 'code-capsules-performance-monitor' ); ?>
	</p>
</div>
