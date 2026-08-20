<?php
/**
 * Registers the admin menu page and enqueues its assets — scoped strictly
 * to this one screen, never loaded globally into wp-admin (a full CSS/JS
 * bundle loaded site-wide risks clobbering other plugins' admin UI).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CCWP_Admin_Page {

	const MENU_SLUG = 'code-capsules-performance-monitor';

	/** @var CCWP_Metrics_Snapshot */
	private $snapshot;

	/** @var string Hook suffix returned by add_menu_page(), used to scope asset enqueue. */
	private $hook_suffix;

	public function __construct( CCWP_Metrics_Snapshot $snapshot ) {
		$this->snapshot = $snapshot;

		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'maybe_enqueue_assets' ) );
	}

	public function register_menu() {
		$this->hook_suffix = add_menu_page(
			__( 'Code Capsules', 'code-capsules-performance-monitor' ),
			__( 'Code Capsules', 'code-capsules-performance-monitor' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render' ),
			'dashicons-chart-line',
			78 // just below Comments, alongside other monitoring-style plugins.
		);
	}

	public function maybe_enqueue_assets( $hook_suffix ) {
		if ( $hook_suffix !== $this->hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			'ccwp-admin',
			CCWP_PLUGIN_URL . 'assets/css/admin.css',
			array(),
			CCWP_VERSION
		);

		wp_enqueue_script(
			'ccwp-chartjs',
			CCWP_PLUGIN_URL . 'assets/js/vendor/chart.umd.min.js',
			array(),
			'4.4.3',
			true
		);

		wp_enqueue_script(
			'ccwp-admin',
			CCWP_PLUGIN_URL . 'assets/js/admin.js',
			array( 'ccwp-chartjs' ),
			CCWP_VERSION,
			true
		);

		wp_localize_script(
			'ccwp-admin',
			'ccwpAdmin',
			array(
				'ajaxUrl'          => admin_url( 'admin-ajax.php' ),
				'nonce'            => wp_create_nonce( CCWP_Ajax_Controller::NONCE_ACTION ),
				'liveRefreshMs'    => 12000,
				'defaultRange'     => '30m',
				'comfortZoneMs'    => CCWP_Metrics_Snapshot::COMFORT_ZONE_MS,
				'strings'          => array(
					'loading' => __( 'Loading…', 'code-capsules-performance-monitor' ),
				),
			)
		);
	}

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$reachable = $this->snapshot->is_reachable();
		$ranges    = CCWP_History_Db::RANGES;

		include CCWP_PLUGIN_DIR . 'admin/views/page-metrics.php';
	}
}
