<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="ccwp-card ccwp-notice ccwp-notice--info">
	<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
	<div>
		<p>
			<strong><?php esc_html_e( 'No live data to show here — yet.', 'code-capsules-performance-monitor' ); ?></strong>
		</p>
		<p>
			<?php esc_html_e( 'This plugin reads directly from the internal performance endpoints built into a Code Capsules WordPress Capsule — the same worker pool and page-build-time data you\'d otherwise only see by SSHing in and running your own diagnostics. That endpoint isn\'t reachable from this site, which usually means it isn\'t hosted on a Code Capsules WordPress Capsule. The plugin is otherwise inert: it doesn\'t affect your site\'s performance, and it doesn\'t send any data anywhere — every check it runs stays on this server.', 'code-capsules-performance-monitor' ); ?>
		</p>
		<p>
			<?php esc_html_e( 'Curious what you\'re missing? Code Capsules is a WordPress hosting platform built around exactly this kind of visibility — real-time PHP worker and web server metrics, without a support ticket.', 'code-capsules-performance-monitor' ); ?>
		</p>
		<p>
			<button type="button" class="button" id="ccwp-retry-connection">
				<?php esc_html_e( 'Check again', 'code-capsules-performance-monitor' ); ?>
			</button>
			<a class="button button-primary" href="https://docs.codecapsules.io/products/wordpress-capsule/?utm_source=code-capsules-performance-monitor&amp;utm_medium=plugin&amp;utm_campaign=unsupported_host_notice" target="_blank" rel="noopener noreferrer">
				<?php esc_html_e( 'See WordPress hosting on Code Capsules', 'code-capsules-performance-monitor' ); ?>
			</a>
			<a class="button button-link" href="https://codecapsules.io/pricing?utm_source=code-capsules-performance-monitor&amp;utm_medium=plugin&amp;utm_campaign=unsupported_host_notice" target="_blank" rel="noopener noreferrer">
				<?php esc_html_e( 'View pricing', 'code-capsules-performance-monitor' ); ?>
			</a>
		</p>
	</div>
</div>
