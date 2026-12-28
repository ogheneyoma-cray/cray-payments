<?php
/**
 * Storage for payment attempts. One row per attempt: a customer who retries
 * gets a new row (and a new Cray reference).
 *
 * Statuses: pending -> paid | failed | expired | review | cancelled.
 * `paid` is terminal and is only ever entered through mark_paid(), whose
 * conditional UPDATE guarantees the paid hooks fire exactly once.
 *
 * @package CrayPayments
 */

defined( 'ABSPATH' ) || exit;

class Cray_Transactions {

	const STATUS_PENDING   = 'pending';
	const STATUS_PAID      = 'paid';
	const STATUS_FAILED    = 'failed';
	const STATUS_EXPIRED   = 'expired';
	const STATUS_REVIEW    = 'review';
	const STATUS_CANCELLED = 'cancelled';

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'cray_payments_transactions';
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			public_token char(40) NOT NULL,
			reference varchar(100) NOT NULL,
			method varchar(20) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			amount varchar(32) NOT NULL,
			currency varchar(10) NOT NULL,
			pay_amount varchar(32) NOT NULL DEFAULT '',
			pay_currency varchar(10) NOT NULL DEFAULT '',
			amount_received varchar(32) NOT NULL DEFAULT '',
			provider varchar(40) NOT NULL DEFAULT '',
			pay_to varchar(128) NOT NULL DEFAULT '',
			provider_reference varchar(100) DEFAULT NULL,
			source varchar(20) NOT NULL DEFAULT 'form',
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			customer_name varchar(190) NOT NULL DEFAULT '',
			customer_email varchar(190) NOT NULL DEFAULT '',
			customer_phone varchar(32) NOT NULL DEFAULT '',
			description varchar(255) NOT NULL DEFAULT '',
			instructions longtext NULL,
			meta longtext NULL,
			status_note varchar(255) NOT NULL DEFAULT '',
			environment varchar(10) NOT NULL DEFAULT 'sandbox',
			expires_at datetime DEFAULT NULL,
			last_checked_at datetime DEFAULT NULL,
			paid_at datetime DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY public_token (public_token),
			UNIQUE KEY reference (reference),
			UNIQUE KEY provider_reference (provider_reference),
			KEY status_created (status, created_at),
			KEY pay_to (pay_to),
			KEY order_id (order_id)
		) {$charset};";

		dbDelta( $sql );
		update_option( 'cray_payments_db_version', CRAY_PAYMENTS_DB_VERSION, false );
	}

	private static function now() {
		return current_time( 'mysql', true );
	}

	private static function hydrate( $row ) {
		if ( ! $row ) {
			return null;
		}
		$row                 = (array) $row;
		$row['id']           = (int) $row['id'];
		$row['order_id']     = (int) $row['order_id'];
		$row['instructions'] = $row['instructions'] ? json_decode( $row['instructions'], true ) : array();
		$row['meta']         = $row['meta'] ? json_decode( $row['meta'], true ) : array();
		if ( ! is_array( $row['instructions'] ) ) {
			$row['instructions'] = array();
		}
		if ( ! is_array( $row['meta'] ) ) {
			$row['meta'] = array();
		}
		return $row;
	}

	/** Unique reference sent to Cray as reference / customer_reference. */
	public static function new_reference() {
		return 'wp' . substr( md5( home_url() ), 0, 6 ) . '-' . Cray_Signer::uuid4();
	}

	/**
	 * @param array $data Column values.
	 * @return array The stored row.
	 */
	public static function create( array $data ) {
		global $wpdb;
		$now  = self::now();
		$row  = array_merge(
			array(
				'public_token' => bin2hex( random_bytes( 20 ) ),
				'reference'    => self::new_reference(),
				'status'       => self::STATUS_PENDING,
				'environment'  => Cray_Settings::is_live() ? 'live' : 'sandbox',
				'created_at'   => $now,
				'updated_at'   => $now,
			),
			$data
		);
		foreach ( array( 'instructions', 'meta' ) as $json_col ) {
			if ( isset( $row[ $json_col ] ) && is_array( $row[ $json_col ] ) ) {
				$row[ $json_col ] = wp_json_encode( $row[ $json_col ] );
			}
		}
		$wpdb->insert( self::table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return self::get( (int) $wpdb->insert_id );
	}

	public static function get( $id ) {
		global $wpdb;
		$table = self::table();
		return self::hydrate( $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ) ); // phpcs:ignore WordPress.DB
	}

	public static function get_by_token( $token ) {
		global $wpdb;
		if ( ! preg_match( '/^[a-f0-9]{40}$/', (string) $token ) ) {
			return null;
		}
		$table = self::table();
		return self::hydrate( $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE public_token = %s", $token ) ) ); // phpcs:ignore WordPress.DB
	}

	public static function get_by_reference( $reference ) {
		global $wpdb;
		$table = self::table();
		return self::hydrate( $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE reference = %s", (string) $reference ) ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Latest attempt paying into an account number or crypto address.
	 *
	 * @param string $pay_to Account number or address.
	 * @param string $env    Only this environment: Test and Live account numbers can overlap.
	 * @param string $method Only this payment method.
	 */
	public static function get_by_pay_to( $pay_to, $env = '', $method = '' ) {
		global $wpdb;
		$pay_to = trim( (string) $pay_to );
		if ( '' === $pay_to ) {
			return null;
		}
		$table = self::table();
		if ( '' !== $env && '' !== $method ) {
			return self::hydrate( $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE pay_to = %s AND environment = %s AND method = %s ORDER BY id DESC LIMIT 1", $pay_to, $env, $method ) ) ); // phpcs:ignore WordPress.DB
		}
		return self::hydrate( $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE pay_to = %s ORDER BY id DESC LIMIT 1", $pay_to ) ) ); // phpcs:ignore WordPress.DB
	}

	public static function get_by_provider_reference( $provider_reference ) {
		global $wpdb;
		$table = self::table();
		return self::hydrate( $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE provider_reference = %s", (string) $provider_reference ) ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Pending USDT attempts paying into a shared permanent address, newest first.
	 *
	 * @param string $env     sandbox|live.
	 * @param string $address The permanent deposit address.
	 * @param int    $max_age Only attempts younger than this many seconds.
	 * @return array[]
	 */
	public static function pending_usdt( $env, $address, $max_age = DAY_IN_SECONDS ) {
		global $wpdb;
		$table = self::table();
		$since = gmdate( 'Y-m-d H:i:s', time() - (int) $max_age );
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE method = 'usdt' AND status = %s AND environment = %s AND pay_to = %s AND created_at >= %s ORDER BY id DESC", // phpcs:ignore WordPress.DB
				self::STATUS_PENDING,
				$env,
				$address,
				$since
			)
		);
		return array_map( array( __CLASS__, 'hydrate' ), $rows );
	}

	/**
	 * Amounts asked of USDT payers at this address recently, whatever happened to
	 * them since. A payer whose attempt expired can still send late, so an amount
	 * is not handed to anyone else until well after its window closed.
	 */
	public static function recent_usdt_amounts( $env, $address, $max_age = 2 * DAY_IN_SECONDS ) {
		global $wpdb;
		$table = self::table();
		return $wpdb->get_col( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT pay_amount FROM {$table} WHERE method = 'usdt' AND environment = %s AND pay_to = %s AND created_at >= %s AND pay_amount <> ''", // phpcs:ignore WordPress.DB
				$env,
				$address,
				gmdate( 'Y-m-d H:i:s', time() - (int) $max_age )
			)
		);
	}

	public static function latest_for_order( $order_id ) {
		global $wpdb;
		$table = self::table();
		return self::hydrate( $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE order_id = %d ORDER BY id DESC LIMIT 1", $order_id ) ) ); // phpcs:ignore WordPress.DB
	}

	/** Update non-status columns. */
	public static function update( $id, array $data ) {
		global $wpdb;
		foreach ( array( 'instructions', 'meta' ) as $json_col ) {
			if ( isset( $data[ $json_col ] ) && is_array( $data[ $json_col ] ) ) {
				$data[ $json_col ] = wp_json_encode( $data[ $json_col ] );
			}
		}
		unset( $data['status'] );
		$data['updated_at'] = self::now();
		$wpdb->update( self::table(), $data, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB
	}

	public static function merge_meta( $id, array $meta ) {
		$row = self::get( $id );
		if ( ! $row ) {
			return;
		}
		self::update( $id, array( 'meta' => array_merge( $row['meta'], $meta ) ) );
	}

	public static function touch_checked( $id ) {
		global $wpdb;
		$wpdb->update( self::table(), array( 'last_checked_at' => self::now() ), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Move to paid unless already paid. Returns true only for the call that
	 * actually made the transition.
	 */
	public static function mark_paid( $id, $provider_reference, $amount_received, $note = '' ) {
		global $wpdb;
		$table = self::table();
		$now   = self::now();
		// provider_reference is unique: a reference already credited elsewhere cannot be reused.
		$provider_reference = '' === (string) $provider_reference ? null : (string) $provider_reference;
		if ( null !== $provider_reference ) {
			$other = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE provider_reference = %s AND id <> %d", $provider_reference, $id ) ); // phpcs:ignore WordPress.DB
			if ( $other ) {
				Cray_Logger::warning( 'Provider reference already credited on another transaction', array( 'id' => $id, 'other' => $other ) );
				return false;
			}
		}
		// prepare() turns null into '', which would collide on the unique index, so NULL is written literally.
		$ref_sql = null === $provider_reference ? 'COALESCE(provider_reference, NULL)' : '%s';
		$args    = array( self::STATUS_PAID );
		if ( null !== $provider_reference ) {
			$args[] = $provider_reference;
		}
		$args    = array_merge( $args, array( (string) $amount_received, substr( (string) $note, 0, 255 ), $now, $now, $id, self::STATUS_PAID ) );
		$sql     = "UPDATE {$table} SET status = %s, provider_reference = {$ref_sql}, amount_received = %s, status_note = %s, paid_at = %s, updated_at = %s WHERE id = %d AND status <> %s";
		$updated = $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB
		return 1 === (int) $updated;
	}

	/**
	 * Move to a non-paid status, but only from one of $from. Returns true when
	 * the row changed.
	 */
	public static function transition( $id, $to, array $from, $note = '', $extra = array() ) {
		global $wpdb;
		$table        = self::table();
		$placeholders = implode( ',', array_fill( 0, count( $from ), '%s' ) );
		$set_extra    = '';
		$args         = array( $to, substr( (string) $note, 0, 255 ), self::now() );
		if ( isset( $extra['provider_reference'] ) && '' !== (string) $extra['provider_reference'] ) {
			// Never let a reference owned by another attempt block the status change (unique index).
			$taken = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE provider_reference = %s AND id <> %d", (string) $extra['provider_reference'], $id ) ); // phpcs:ignore WordPress.DB
			if ( ! $taken ) {
				$set_extra .= ', provider_reference = COALESCE(provider_reference, %s)';
				$args[]     = (string) $extra['provider_reference'];
			}
		}
		if ( isset( $extra['amount_received'] ) ) {
			$set_extra .= ', amount_received = %s';
			$args[]     = (string) $extra['amount_received'];
		}
		$args[] = $id;
		$args   = array_merge( $args, $from );
		$sql    = "UPDATE {$table} SET status = %s, status_note = %s, updated_at = %s{$set_extra} WHERE id = %d AND status IN ({$placeholders})";
		$updated = $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB
		return 1 === (int) $updated;
	}

	/** Attempts still waiting on Cray, oldest check first. */
	public static function due_for_sweep( $limit = 20 ) {
		global $wpdb;
		$table  = self::table();
		$since  = gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS );
		$before = gmdate( 'Y-m-d H:i:s', time() - 2 * MINUTE_IN_SECONDS );
		$rows   = $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE status = %s AND created_at >= %s AND (last_checked_at IS NULL OR last_checked_at <= %s) ORDER BY last_checked_at ASC LIMIT %d", // phpcs:ignore WordPress.DB
				self::STATUS_PENDING,
				$since,
				$before,
				$limit
			)
		);
		return array_map( array( __CLASS__, 'hydrate' ), $rows );
	}

	/**
	 * WHERE clause shared by the list, the totals and the CSV, so they always agree.
	 * Dates filter on COALESCE(paid_at, created_at), in UTC ('from' inclusive, 'to' exclusive).
	 *
	 * @return array{0:string,1:array}
	 */
	private static function where( array $args ) {
		global $wpdb;
		$where  = '1=1';
		$params = array();
		foreach ( array( 'status', 'environment', 'method' ) as $col ) {
			if ( ! empty( $args[ $col ] ) ) {
				$where   .= " AND {$col} = %s";
				$params[] = $args[ $col ];
			}
		}
		if ( ! empty( $args['currency'] ) ) {
			$where   .= " AND COALESCE(NULLIF(pay_currency, ''), currency) = %s";
			$params[] = $args['currency'];
		}
		if ( ! empty( $args['from'] ) ) {
			$where   .= ' AND COALESCE(paid_at, created_at) >= %s';
			$params[] = $args['from'];
		}
		if ( ! empty( $args['to'] ) ) {
			$where   .= ' AND COALESCE(paid_at, created_at) < %s';
			$params[] = $args['to'];
		}
		if ( ! empty( $args['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where   .= ' AND (reference LIKE %s OR customer_email LIKE %s OR customer_name LIKE %s OR provider_reference LIKE %s OR pay_to LIKE %s OR customer_phone LIKE %s)';
			$params   = array_merge( $params, array( $like, $like, $like, $like, $like, $like ) );
		}
		return array( $where, $params );
	}

	public static function query_list( $args = array() ) {
		global $wpdb;
		$table    = self::table();
		$per_page = isset( $args['per_page'] ) ? max( 1, (int) $args['per_page'] ) : 20;
		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		list( $where, $params ) = self::where( $args );
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where}";
		$total     = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : $wpdb->get_var( $count_sql ) ); // phpcs:ignore WordPress.DB
		$list_sql  = "SELECT * FROM {$table} WHERE {$where} ORDER BY COALESCE(paid_at, created_at) DESC, id DESC LIMIT %d OFFSET %d";
		$rows      = $wpdb->get_results( $wpdb->prepare( $list_sql, array_merge( $params, array( $per_page, ( $page - 1 ) * $per_page ) ) ) ); // phpcs:ignore WordPress.DB
		return array(
			'items' => array_map( array( __CLASS__, 'hydrate' ), $rows ),
			'total' => $total,
		);
	}

	/** Every row the filters match, oldest first, for the CSV export. Yields in batches. */
	public static function each_matching( array $args, $batch = 500 ) {
		global $wpdb;
		$table = self::table();
		list( $where, $params ) = self::where( $args );
		$last = 0;
		do {
			$sql  = "SELECT * FROM {$table} WHERE {$where} AND id > %d ORDER BY id ASC LIMIT %d";
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $params, array( $last, (int) $batch ) ) ) ); // phpcs:ignore WordPress.DB
			foreach ( $rows as $row ) {
				$last = (int) $row->id;
				yield self::hydrate( $row );
			}
		} while ( count( $rows ) === (int) $batch );
	}

	/**
	 * Raw material for the dashboard: per status/method/currency counts and sums,
	 * plus paid rows grouped by UTC quarter-hour (every time zone offset is a multiple
	 * of 15 minutes) so PHP can bucket them into local days.
	 *
	 * Money received is what arrived on the pay side: amount_received (falling back
	 * to pay_amount) in pay_currency (falling back to currency). A USD price paid in
	 * USDT is USDT received, cents included.
	 */
	public static function summary_rows( array $args ) {
		global $wpdb;
		$table = self::table();
		unset( $args['status'], $args['search'] );
		list( $where, $params ) = self::where( $args );
		$cur   = "COALESCE(NULLIF(pay_currency, ''), currency)";
		$value = "CAST(COALESCE(NULLIF(amount_received, ''), NULLIF(pay_amount, ''), amount) AS DECIMAL(24,8))";
		$prep  = function ( $sql ) use ( $wpdb, $params ) {
			return $params ? $wpdb->prepare( $sql, $params ) : str_replace( '%%', '%', $sql ); // phpcs:ignore WordPress.DB
		};
		$groups = $wpdb->get_results( $prep( "SELECT status, method, {$cur} AS cur, COUNT(*) AS n, SUM({$value}) AS total FROM {$table} WHERE {$where} GROUP BY status, method, cur" ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$hours  = $wpdb->get_results( $prep( "SELECT CONCAT(DATE_FORMAT(paid_at, '%%Y-%%m-%%d %%H:'), LPAD(FLOOR(MINUTE(paid_at) / 15) * 15, 2, '0'), ':00') AS slot, {$cur} AS cur, COUNT(*) AS n, SUM({$value}) AS total FROM {$table} WHERE {$where} AND status = 'paid' AND paid_at IS NOT NULL GROUP BY slot, cur" ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return array(
			'groups' => $groups ? $groups : array(),
			'slots'  => $hours ? $hours : array(),
		);
	}
}
