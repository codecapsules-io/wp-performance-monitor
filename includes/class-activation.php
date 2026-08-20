<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CCWP_Activation {

	public static function activate() {
		$history = new CCWP_History_Db();
		$history->install();

		CCWP_Sampler_Cron::schedule();
	}

	/**
	 * Only unschedules the sampler — history data is intentionally kept
	 * across a deactivate/reactivate cycle. uninstall.php (triggered by
	 * "Delete" from the Plugins screen, not deactivation) is what removes
	 * data permanently.
	 */
	public static function deactivate() {
		CCWP_Sampler_Cron::unschedule();
	}
}
