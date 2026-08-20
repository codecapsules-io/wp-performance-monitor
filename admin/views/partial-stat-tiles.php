<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$ccwp_tiles = array(
	'workers-busy' => __( 'Workers busy now', 'code-capsules-performance-monitor' ),
	'build-time'   => __( 'Page build time', 'code-capsules-performance-monitor' ),
	'queue'        => __( 'Visitors waiting', 'code-capsules-performance-monitor' ),
	'memory'       => __( 'Memory per page', 'code-capsules-performance-monitor' ),
);
?>
<div class="ccwp-stat-tiles">
	<?php foreach ( $ccwp_tiles as $ccwp_key => $ccwp_label ) : ?>
		<div class="ccwp-stat-tile" data-tile="<?php echo esc_attr( $ccwp_key ); ?>">
			<div class="ccwp-stat-tile__head">
				<span class="ccwp-stat-tile__label"><?php echo esc_html( $ccwp_label ); ?></span>
				<span class="ccwp-stat-tile__pill" data-field="pill">—</span>
			</div>
			<div class="ccwp-stat-tile__value" data-field="value">—</div>
			<div class="ccwp-stat-tile__sub" data-field="sub"></div>
		</div>
	<?php endforeach; ?>
</div>
