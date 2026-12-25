<?php
/**
 * Updates from GitHub releases, through Plugin Update Checker (YahnisElsts, MIT).
 *
 * WordPress shows "Update available" for Cray Payments when a newer GitHub release exists
 * and installs the cray-payments.zip attached to it, like any wordpress.org plugin.
 *
 * Turn it off with define( 'CRAY_PAYMENTS_DISABLE_UPDATES', true ) in wp-config.php.
 *
 * @package Cray_Payments
 */

defined( 'ABSPATH' ) || exit;

final class Cray_Updater {

	/** Public repository the releases are published to. */
	const REPOSITORY = 'https://github.com/ogheneyoma-cray/cray-payments/';

	/** The release asset to install; the source zip GitHub adds to every release is only a fallback. */
	const ASSET = '/(^|\/)cray-payments\.zip($|[?&#])/i';

	/** @var object|null The update checker, once built. */
	public static $checker = null;

	public static function init() {
		if ( defined( 'CRAY_PAYMENTS_DISABLE_UPDATES' ) && CRAY_PAYMENTS_DISABLE_UPDATES ) {
			return;
		}
		$loader = CRAY_PAYMENTS_DIR . 'includes/vendor/plugin-update-checker/plugin-update-checker.php';
		if ( ! is_readable( $loader ) ) {
			return;
		}
		require_once $loader;

		$checker = \YahnisElsts\PluginUpdateChecker\v6\PucFactory::buildUpdateChecker(
			/**
			 * Repository to take updates from, e.g. a fork.
			 *
			 * @param string $url GitHub repository URL.
			 */
			apply_filters( 'cray_payments_update_repository', self::REPOSITORY ),
			CRAY_PAYMENTS_FILE,
			'cray-payments'
		);
		$checker->getVcsApi()->enableReleaseAssets( self::ASSET );
		self::$checker = $checker;
	}
}
