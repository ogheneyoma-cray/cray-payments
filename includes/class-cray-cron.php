<?php
/**
 * Background sweep: re-checks pending attempts every five minutes so payments
 * still settle when the customer closes the page or a webhook is missed.
 *
 * @package CrayPayments
 */

defined( 'ABSPATH' ) || exit;

class Cray_Cron {

	const HOOK     = 'cray_payments_sweep';
	const INTERVAL = 'cray_payments_five_minutes';

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'add_interval' ) ); // phpcs:ignore WordPress.WP.CronInterval
		add_action( self::HOOK, array( __CLASS__, 'sweep' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	public static function add_interval( $schedules ) {
		$schedules[ self::INTERVAL ] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every five minutes (Cray Payments)', 'cray-payments' ),
		);
		return $schedules;
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			add_filter( 'cron_schedules', array( __CLASS__, 'add_interval' ) ); // phpcs:ignore WordPress.WP.CronInterval
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::INTERVAL, self::HOOK );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
		wp_unschedule_hook( Cray_Webhook::CONFIRM_HOOK );
		wp_unschedule_hook( Cray_Webhook::DEPOSIT_HOOK );
	}

	public static function sweep() {
		Cray_Logs::prune();
		if ( ! Cray_Settings::is_configured() ) {
			return;
		}
		$service = new Cray_Payment_Service();
		foreach ( Cray_Transactions::due_for_sweep( 25 ) as $txn ) {
			$service->confirm( $txn );
		}
	}
}
