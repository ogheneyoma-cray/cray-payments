<?php
/**
 * Log entries shown on the payments dashboard: every webhook the site receives,
 * and what the plugin did. Kept in the database because hosts often hide or
 * rotate PHP's own log. Secrets are redacted before anything is stored.
 *
 * @package CrayPayments
 */

defined( 'ABSPATH' ) || exit;

class Cray_Logs {

	const KEEP_DAYS = 30;
	const PER_PAGE  = 50;

	/** Most entries kept per kind. Unproven webhooks have their own limit so junk cannot push out real ones. */
	const LIMITS = array(
		'activity'   => 5000,
		'webhook'    => 5000,
		'unverified' => 500,
	);

	/** Anyone can call the webhook address, so unproven calls are recorded at most this often. */
	const UNVERIFIED_PER_MINUTE = 30;

	const MAX_CONTEXT = 8000;

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'cray_payments_logs';
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			kind varchar(12) NOT NULL DEFAULT 'activity',
			level varchar(10) NOT NULL DEFAULT 'info',
			environment varchar(10) NOT NULL DEFAULT '',
			reference varchar(100) NOT NULL DEFAULT '',
			message varchar(255) NOT NULL DEFAULT '',
			context longtext NULL,
			PRIMARY KEY  (id),
			KEY kind_id (kind, id),
			KEY created_at (created_at)
		) {$charset};"
		);
	}

	/**
	 * Store one entry. Logging must never break a payment, so failures are silent.
	 *
	 * @param string $kind    activity|webhook|unverified.
	 * @param string $level   debug|info|warning|error.
	 * @param string $message Short description.
	 * @param array  $context Details, already redacted.
	 */
	public static function add( $kind, $level, $message, array $context = array(), $reference = '', $environment = '' ) {
		global $wpdb;
		if ( 'off' === Cray_Settings::logging() ) {
			return;
		}
		if ( 'unverified' === $kind && self::too_many_unverified() ) {
			return;
		}
		$json = empty( $context ) ? null : wp_json_encode( $context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR );
		if ( is_string( $json ) && strlen( $json ) > self::MAX_CONTEXT ) {
			$json = wp_json_encode( array( 'shortened' => mb_strcut( $json, 0, self::MAX_CONTEXT, 'UTF-8' ) ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		}
		$quiet = $wpdb->suppress_errors( true );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			array(
				'created_at'  => gmdate( 'Y-m-d H:i:s' ),
				'kind'        => $kind,
				'level'       => $level,
				'environment' => (string) $environment,
				'reference'   => mb_substr( (string) $reference, 0, 100 ),
				'message'     => mb_substr( (string) $message, 0, 255 ),
				'context'     => $json,
			)
		);
		$wpdb->suppress_errors( $quiet );
	}

	private static function too_many_unverified() {
		$key  = 'cray_payments_log_' . gmdate( 'YmdHi' );
		$seen = (int) get_transient( $key );
		if ( $seen >= self::UNVERIFIED_PER_MINUTE ) {
			return true;
		}
		set_transient( $key, $seen + 1, 2 * MINUTE_IN_SECONDS );
		return false;
	}

	/** Remove entries past their age or their kind's limit. */
	public static function prune() {
		global $wpdb;
		$table = self::table();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB
		foreach ( self::LIMITS as $kind => $limit ) {
			$cut = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE kind = %s ORDER BY id DESC LIMIT 1 OFFSET %d", $kind, $limit ) ); // phpcs:ignore WordPress.DB
			if ( $cut ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE kind = %s AND id <= %d", $kind, $cut ) ); // phpcs:ignore WordPress.DB
			}
		}
	}

	/**
	 * @param array $args show (''|webhooks|problems), search, page.
	 * @return array{items:array[],total:int}
	 */
	public static function query( array $args ) {
		global $wpdb;
		$table  = self::table();
		$where  = array( '1=1' );
		$params = array();
		if ( 'webhooks' === $args['show'] ) {
			$where[] = "kind IN ('webhook','unverified')";
		} elseif ( 'problems' === $args['show'] ) {
			$where[] = "level IN ('warning','error')";
		}
		if ( '' !== $args['search'] ) {
			$like    = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where[] = '(message LIKE %s OR reference LIKE %s OR context LIKE %s)';
			array_push( $params, $like, $like, $like );
		}
		$sql   = implode( ' AND ', $where );
		$count = "SELECT COUNT(*) FROM {$table} WHERE {$sql}";
		$total = (int) $wpdb->get_var( $params ? $wpdb->prepare( $count, $params ) : $count ); // phpcs:ignore WordPress.DB
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare( "SELECT * FROM {$table} WHERE {$sql} ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( $params, array( self::PER_PAGE, ( $args['page'] - 1 ) * self::PER_PAGE ) ) ), // phpcs:ignore WordPress.DB
			ARRAY_A
		);
		return array(
			'items' => $rows ? $rows : array(),
			'total' => $total,
		);
	}
}
