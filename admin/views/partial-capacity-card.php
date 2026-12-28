<?php
/**
 * What this capsule was sized to, and which limit is actually capping it.
 *
 * Every number here comes from the capsule's own startup sizing
 * (CC_SIZING_*, read in CCWP_Capsule_Sizing) rather than being inferred, so
 * the card can say plainly whether more CPU or more memory would add
 * workers. That turns the vaguest advice in the plugin — "consider scaling
 * up" — into something a site owner can act on without guessing.
 *
 * Hidden entirely when the sizing variables are absent, which is every host
 * that isn't a Code Capsules WordPress Capsule.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="ccwp-card ccwp-capacity" id="ccwp-capacity" hidden>
	<div class="ccwp-card__head">
		<h2><?php esc_html_e( 'What this capsule can handle', 'code-capsules-performance-monitor' ); ?></h2>
		<p class="ccwp-card__desc">
			<?php esc_html_e( 'The limits your capsule sized itself to when it started, and which one is holding you back.', 'code-capsules-performance-monitor' ); ?>
		</p>
	</div>

	<dl class="ccwp-capacity__facts">
		<div class="ccwp-capacity__fact">
			<dt><?php esc_html_e( 'Worker ceiling', 'code-capsules-performance-monitor' ); ?></dt>
			<dd data-field="capacity-max-workers">&mdash;</dd>
			<p class="ccwp-capacity__hint"><?php esc_html_e( 'Pages your site can build at the same time.', 'code-capsules-performance-monitor' ); ?></p>
		</div>
		<div class="ccwp-capacity__fact">
			<dt><?php esc_html_e( 'Admission limit', 'code-capsules-performance-monitor' ); ?></dt>
			<dd data-field="capacity-max-inflight">&mdash;</dd>
			<p class="ccwp-capacity__hint"><?php esc_html_e( 'Past this many PHP requests at once, new visitors get a "try again shortly" page instead of a slow one.', 'code-capsules-performance-monitor' ); ?></p>
		</div>
		<div class="ccwp-capacity__fact">
			<dt><?php esc_html_e( 'Capsule size', 'code-capsules-performance-monitor' ); ?></dt>
			<dd data-field="capacity-size">&mdash;</dd>
			<p class="ccwp-capacity__hint"><?php esc_html_e( 'Memory and CPU this capsule is allowed to use.', 'code-capsules-performance-monitor' ); ?></p>
		</div>
		<div class="ccwp-capacity__fact">
			<dt><?php esc_html_e( 'Page cache', 'code-capsules-performance-monitor' ); ?></dt>
			<dd data-field="capacity-cache">&mdash;</dd>
			<p class="ccwp-capacity__hint"><?php esc_html_e( 'Cached pages are served without using a worker at all.', 'code-capsules-performance-monitor' ); ?></p>
		</div>
	</dl>

	<div class="ccwp-capacity__constraint" id="ccwp-capacity-constraint" hidden>
		<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
		<p>
			<strong data-field="constraint-headline"></strong>
			<span data-field="constraint-text"></span>
		</p>
		<a class="ccwp-capacity__cta" href="https://docs.codecapsules.io/products/wordpress-capsule/scale/?utm_source=code-capsules-performance-monitor&amp;utm_medium=plugin&amp;utm_campaign=capacity_card" target="_blank" rel="noopener noreferrer">
			<?php esc_html_e( 'Learn about scaling', 'code-capsules-performance-monitor' ); ?> &rarr;
		</a>
	</div>
</div>
