<?php
/**
 * Front-end payments dashboard: a full page at /{slug}/ for administrators,
 * with totals per currency, received per day, and the transaction list.
 *
 * The page is a shell; everything on it comes from the admin-only REST routes
 * below (cookie auth + wp_rest nonce + the plugin's capability).
 *
 * @package Cray_Payments
 */

defined( 'ABSPATH' ) || exit;

class Cray_Dashboard {

	const QUERY_VAR    = 'cray_dashboard';
	const DEFAULT_SLUG = 'payments-dashboard';
	const MAX_DAYS     = 366;
	const PER_PAGE     = 25;

	public static function init() {
		add_action( 'init', array( __CLASS__, 'rewrite' ) );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_action( 'template_redirect', array( __CLASS__, 'render' ), 0 );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	// ------------------------------------------------------------------ URL

	public static function slug() {
		$slug = sanitize_title( (string) Cray_Settings::get( 'dashboard_slug' ) );
		return '' !== $slug ? $slug : self::DEFAULT_SLUG;
	}

	/** Pretty URL when permalinks are on; ?cray_dashboard=1 always works too. */
	public static function url() {
		if ( get_option( 'permalink_structure' ) ) {
			return home_url( user_trailingslashit( self::slug() ) );
		}
		return add_query_arg( self::QUERY_VAR, '1', home_url( '/' ) );
	}

	/** Why a slug cannot be used, or '' when it can. */
	public static function slug_problem( $slug ) {
		if ( '' === $slug ) {
			return __( 'The dashboard address cannot be empty.', 'cray-payments' );
		}
		$page = get_page_by_path( $slug, OBJECT, array( 'page', 'post' ) );
		if ( $page && 'trash' !== $page->post_status ) {
			/* translators: %s: page title */
			return sprintf( __( 'The page “%s” already uses that address.', 'cray-payments' ), $page->post_title );
		}
		if ( in_array( $slug, array( 'wp-admin', 'wp-json', 'wp-login', 'feed', 'page', 'category', 'tag', 'author', 'search' ), true ) ) {
			return __( 'WordPress already uses that address.', 'cray-payments' );
		}
		return '';
	}

	public static function rewrite() {
		$slug = self::slug();
		add_rewrite_rule( '^' . preg_quote( $slug, '/' ) . '/?$', 'index.php?' . self::QUERY_VAR . '=1', 'top' );
		// The plugin is updated in place, so activation alone cannot be relied on to flush.
		$stamp = $slug . '|' . CRAY_PAYMENTS_VERSION;
		if ( get_option( 'cray_payments_rewrite' ) !== $stamp ) {
			flush_rewrite_rules( false );
			update_option( 'cray_payments_rewrite', $stamp, true );
		}
	}

	public static function query_vars( $vars ) {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	// ------------------------------------------------------------------ page

	public static function render() {
		if ( ! get_query_var( self::QUERY_VAR ) ) {
			return;
		}
		if ( ! is_user_logged_in() ) {
			nocache_headers();
			wp_safe_redirect( wp_login_url( self::url() ) );
			exit;
		}
		if ( ! current_user_can( Cray_Admin::CAP ) ) {
			wp_die( esc_html__( 'Only site administrators can open the payments dashboard.', 'cray-payments' ), esc_html__( 'Not allowed', 'cray-payments' ), array( 'response' => 403 ) );
		}

		global $wp_query;
		$wp_query->is_404 = false;
		status_header( 200 );
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow', true );
		header( 'Content-Type: text/html; charset=' . get_bloginfo( 'charset' ) );

		$look     = Cray_Appearance::resolve();
		$env      = Cray_Settings::environment();
		$methods  = Cray_Currencies::method_labels();
		$config   = array(
			'rest'       => esc_url_raw( rest_url( 'cray-payments/v1/admin/' ) ),
			'nonce'      => wp_create_nonce( 'wp_rest' ),
			'env'        => $env,
			'envs'       => array(
				'sandbox' => Cray_Admin::env_label( 'sandbox' ),
				'live'    => Cray_Admin::env_label( 'live' ),
			),
			'today'      => wp_date( 'Y-m-d' ),
			'weekStart'  => (int) get_option( 'start_of_week', 1 ),
			'timezone'   => wp_timezone_string(),
			'locale'     => str_replace( '_', '-', get_user_locale() ),
			'methods'    => $methods,
			'symbols'    => Cray_Currencies::symbols(),
			'zeroDec'    => Cray_Currencies::ZERO_DECIMAL,
			'currencies' => array_values( array_unique( array_merge( Cray_Currencies::SUPPORTED, array( 'USDT' ) ) ) ),
			'statuses'   => self::status_labels(),
			'perPage'    => self::PER_PAGE,
			'maxDays'    => self::MAX_DAYS,
			'links'      => array(
				'settings' => admin_url( 'admin.php?page=' . Cray_Admin::SLUG ),
				'admin'    => admin_url(),
			),
			'restRoot'   => esc_url_raw( rest_url() ),
		);
		$theme  = array(
			'prefs'   => self::prefs(),
			'schemes' => self::SCHEMES,
			'brand'   => $look['brand_color'] ? $look['brand_color'] : '',
		);
		$css    = self::asset( 'assets/css/cray-dashboard.css' );
		$js     = self::asset( 'assets/js/cray-dashboard.js' );
		$js2    = self::asset( 'assets/js/cray-dashboard-admin.js' );
		$tjs    = self::asset( 'assets/js/cray-dashboard-theme.js' );
		$title  = sprintf(
			/* translators: %s: business name */
			__( 'Payments · %s', 'cray-payments' ),
			$look['business']
		);
		?><!DOCTYPE html>
<html <?php language_attributes(); ?> data-theme="<?php echo esc_attr( $theme['prefs']['theme'] ); ?>">
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html( $title ); ?></title>
<link rel="stylesheet" href="<?php echo esc_url( $css ); ?>">
<script id="cd-theme" type="application/json"><?php echo wp_json_encode( $theme, JSON_HEX_TAG | JSON_HEX_AMP ); ?></script>
<script src="<?php echo esc_url( $tjs ); ?>"></script>
</head>
<body class="cd">
<div class="cd-app" id="cd-app" aria-busy="true">
	<header class="cd-top">
		<div class="cd-brand">
			<?php if ( $look['logo_url'] ) : ?>
				<img class="cd-logo" src="<?php echo esc_url( $look['logo_url'] ); ?>" alt="">
			<?php endif; ?>
			<div>
				<h1 class="cd-title"><?php esc_html_e( 'Payments', 'cray-payments' ); ?></h1>
				<p class="cd-sub"><?php echo esc_html( $look['business'] ); ?></p>
			</div>
		</div>
		<nav class="cd-views" id="cd-views" aria-label="<?php esc_attr_e( 'Dashboard sections', 'cray-payments' ); ?>">
			<a href="#view=overview" data-view="overview"><?php esc_html_e( 'Overview', 'cray-payments' ); ?></a>
			<a href="#view=settings" data-view="settings"><?php esc_html_e( 'Settings', 'cray-payments' ); ?></a>
			<a href="#view=form" data-view="form"><?php esc_html_e( 'Payment form', 'cray-payments' ); ?></a>
			<a href="#view=logs" data-view="logs"><?php esc_html_e( 'Logs', 'cray-payments' ); ?></a>
		</nav>
		<div class="cd-tools" id="cd-tools">
			<a class="cd-wplink" href="<?php echo esc_url( admin_url() ); ?>"><?php esc_html_e( 'WordPress admin', 'cray-payments' ); ?></a>
		</div>
	</header>
	<noscript><p class="cd-empty"><?php esc_html_e( 'The dashboard needs JavaScript.', 'cray-payments' ); ?></p></noscript>
</div>
<script id="cd-config" type="application/json"><?php echo wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ); ?></script>
<script src="<?php echo esc_url( $js ); ?>"></script>
<script src="<?php echo esc_url( $js2 ); ?>"></script>
</body>
</html>
		<?php
		exit;
	}

	/** Asset URL versioned by file time, so an edited file is never served stale. */
	private static function asset( $path ) {
		$time = @filemtime( CRAY_PAYMENTS_DIR . $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return CRAY_PAYMENTS_URL . $path . '?ver=' . rawurlencode( CRAY_PAYMENTS_VERSION . ( $time ? '.' . $time : '' ) );
	}

	public static function status_labels() {
		return array(
			'paid'      => __( 'Paid', 'cray-payments' ),
			'pending'   => __( 'Waiting', 'cray-payments' ),
			'review'    => __( 'Needs attention', 'cray-payments' ),
			'failed'    => __( 'Failed', 'cray-payments' ),
			'expired'   => __( 'Expired', 'cray-payments' ),
			'cancelled' => __( 'Cancelled', 'cray-payments' ),
		);
	}

	// ------------------------------------------------------------------ REST

	public static function routes() {
		$ns    = 'cray-payments/v1';
		$allow = array( __CLASS__, 'allowed' );
		$range = array(
			'env'  => array( 'type' => 'string', 'enum' => Cray_Settings::ENVIRONMENTS ),
			'from' => array( 'type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$' ),
			'to'   => array( 'type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$' ),
		);
		$list  = $range + array(
			'status'   => array( 'type' => 'string', 'enum' => array_merge( array( '' ), array_keys( self::status_labels() ) ) ),
			'method'   => array( 'type' => 'string', 'enum' => array_merge( array( '' ), array_keys( Cray_Currencies::method_labels() ) ) ),
			'currency' => array( 'type' => 'string', 'pattern' => '^[A-Za-z]{0,10}$' ),
			'search'   => array( 'type' => 'string', 'maxLength' => 100 ),
			'page'     => array( 'type' => 'integer', 'minimum' => 1, 'default' => 1 ),
		);
		register_rest_route( $ns, '/admin/summary', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'summary' ), 'permission_callback' => $allow, 'args' => $range ) );
		register_rest_route( $ns, '/admin/transactions', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'transactions' ), 'permission_callback' => $allow, 'args' => $list ) );
		register_rest_route(
			$ns,
			'/admin/logs',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'logs' ),
				'permission_callback' => $allow,
				'args'                => array(
					'show'   => array( 'type' => 'string', 'enum' => array( '', 'webhooks', 'problems' ), 'default' => '' ),
					'search' => array( 'type' => 'string', 'maxLength' => 100, 'default' => '' ),
					'page'   => array( 'type' => 'integer', 'minimum' => 1, 'default' => 1 ),
				),
			)
		);
		register_rest_route( $ns, '/admin/export', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'export' ), 'permission_callback' => $allow, 'args' => $list ) );
		register_rest_route( $ns, '/admin/transactions/(?P<id>\d+)/recheck', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'recheck' ), 'permission_callback' => $allow ) );
		register_rest_route( $ns, '/admin/transactions/(?P<id>\d+)/deposit', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'deposit' ), 'permission_callback' => $allow ) );
		register_rest_route( $ns, '/admin/transactions/(?P<id>\d+)/received', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'received' ), 'permission_callback' => $allow ) );

		// Settings and payment form, shared with wp-admin through Cray_Settings_Actions.
		$env_arg = array( 'env' => array( 'type' => 'string', 'enum' => Cray_Settings::ENVIRONMENTS, 'required' => true ) );
		register_rest_route( $ns, '/admin/settings', array(
			array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'get_settings' ), 'permission_callback' => $allow ),
			array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'save_settings' ), 'permission_callback' => $allow ),
		) );
		register_rest_route( $ns, '/admin/connection/(?P<env>sandbox|live)/(?P<action>test|subaccounts)', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'connection' ), 'permission_callback' => $allow ) );
		register_rest_route( $ns, '/admin/connection/(?P<env>sandbox|live)/usdt', array(
			array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'usdt_request' ), 'permission_callback' => $allow ),
			array( 'methods' => 'DELETE', 'callback' => array( __CLASS__, 'usdt_remove' ), 'permission_callback' => $allow ),
		) );
		register_rest_route( $ns, '/admin/form', array(
			array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'get_form' ), 'permission_callback' => $allow ),
			array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'save_form' ), 'permission_callback' => $allow ),
		) );
		register_rest_route( $ns, '/admin/prefs', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'save_prefs' ), 'permission_callback' => $allow ) );
		unset( $env_arg );
	}

	public static function allowed() {
		return current_user_can( Cray_Admin::CAP );
	}

	/** Local calendar dates → UTC bounds. Returns [from_utc, to_utc_exclusive, list of local days]. */
	private static function range( WP_REST_Request $r ) {
		$tz    = wp_timezone();
		$today = new DateTimeImmutable( 'today', $tz );
		$from  = $r['from'] ? DateTimeImmutable::createFromFormat( '!Y-m-d', $r['from'], $tz ) : $today->modify( '-29 days' );
		$to    = $r['to'] ? DateTimeImmutable::createFromFormat( '!Y-m-d', $r['to'], $tz ) : $today;
		if ( ! $from || ! $to ) {
			return new WP_Error( 'cray_bad_range', __( 'Choose a valid date range.', 'cray-payments' ), array( 'status' => 400 ) );
		}
		if ( $from > $to ) {
			list( $from, $to ) = array( $to, $from );
		}
		if ( (int) $from->diff( $to )->days + 1 > self::MAX_DAYS ) {
			$from = $to->modify( '-' . ( self::MAX_DAYS - 1 ) . ' days' );
		}
		$days = array();
		for ( $d = $from; $d <= $to; $d = $d->modify( '+1 day' ) ) {
			$days[] = $d->format( 'Y-m-d' );
		}
		$utc = new DateTimeZone( 'UTC' );
		return array(
			$from->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
			$to->modify( '+1 day' )->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
			$days,
		);
	}

	private static function filters( WP_REST_Request $r, $with_list_filters = true ) {
		$range = self::range( $r );
		if ( is_wp_error( $range ) ) {
			return $range;
		}
		$args = array(
			'environment' => in_array( $r['env'], Cray_Settings::ENVIRONMENTS, true ) ? $r['env'] : Cray_Settings::environment(),
			'from'        => $range[0],
			'to'          => $range[1],
		);
		if ( $with_list_filters ) {
			$args['status']   = (string) $r['status'];
			$args['method']   = (string) $r['method'];
			$args['currency'] = strtoupper( (string) $r['currency'] );
			$args['search']   = trim( (string) $r['search'] );
		}
		return array( $args, $range[2] );
	}

	public static function summary( WP_REST_Request $r ) {
		$f = self::filters( $r, false );
		if ( is_wp_error( $f ) ) {
			return $f;
		}
		list( $args, $days ) = $f;
		$raw = Cray_Transactions::summary_rows( $args );

		$statuses = array_fill_keys( array_keys( self::status_labels() ), 0 );
		$received = array();
		$methods  = array();
		foreach ( $raw['groups'] as $g ) {
			$status              = $g['status'];
			$statuses[ $status ] = ( isset( $statuses[ $status ] ) ? $statuses[ $status ] : 0 ) + (int) $g['n'];
			if ( 'paid' !== $status ) {
				continue;
			}
			$cur = strtoupper( $g['cur'] );
			if ( ! isset( $received[ $cur ] ) ) {
				$received[ $cur ] = array( 'currency' => $cur, 'total' => 0.0, 'count' => 0 );
			}
			$received[ $cur ]['total'] += (float) $g['total'];
			$received[ $cur ]['count'] += (int) $g['n'];
			$key = $cur . '|' . $g['method'];
			if ( ! isset( $methods[ $key ] ) ) {
				$methods[ $key ] = array( 'currency' => $cur, 'method' => $g['method'], 'total' => 0.0, 'count' => 0 );
			}
			$methods[ $key ]['total'] += (float) $g['total'];
			$methods[ $key ]['count'] += (int) $g['n'];
		}

		// Paid quarter-hours (UTC) → local calendar days.
		$tz    = wp_timezone();
		$utc   = new DateTimeZone( 'UTC' );
		$daily = array();
		foreach ( $raw['slots'] as $s ) {
			$cur = strtoupper( $s['cur'] );
			$day = ( new DateTimeImmutable( $s['slot'], $utc ) )->setTimezone( $tz )->format( 'Y-m-d' );
			if ( ! isset( $daily[ $cur ] ) ) {
				$daily[ $cur ] = array_fill_keys( $days, array( 0.0, 0 ) );
			}
			if ( isset( $daily[ $cur ][ $day ] ) ) {
				$daily[ $cur ][ $day ][0] += (float) $s['total'];
				$daily[ $cur ][ $day ][1] += (int) $s['n'];
			}
		}
		$series = array();
		foreach ( $daily as $cur => $map ) {
			foreach ( $map as $day => $v ) {
				$series[ $cur ][] = array(
					'day'   => $day,
					'total' => round( $v[0], 8 ),
					'count' => $v[1],
				);
			}
		}

		$received = array_values( $received );
		usort(
			$received,
			function ( $a, $b ) {
				return $b['count'] - $a['count'] ?: strcmp( $a['currency'], $b['currency'] );
			}
		);
		$methods = array_values( $methods );
		usort(
			$methods,
			function ( $a, $b ) {
				return $b['total'] <=> $a['total'];
			}
		);

		return rest_ensure_response(
			array(
				'env'      => $args['environment'],
				'from'     => reset( $days ),
				'to'       => end( $days ),
				'days'     => $days,
				'received' => $received,
				'statuses' => $statuses,
				'methods'  => $methods,
				'daily'    => (object) $series,
			)
		);
	}

	public static function transactions( WP_REST_Request $r ) {
		$f = self::filters( $r );
		if ( is_wp_error( $f ) ) {
			return $f;
		}
		$args             = $f[0];
		$args['page']     = max( 1, (int) $r['page'] );
		$args['per_page'] = self::PER_PAGE;
		$list             = Cray_Transactions::query_list( $args );
		return rest_ensure_response(
			array(
				'items' => array_map( array( __CLASS__, 'public_row' ), $list['items'] ),
				'total' => $list['total'],
				'pages' => max( 1, (int) ceil( $list['total'] / self::PER_PAGE ) ),
				'page'  => $args['page'],
			)
		);
	}

	/** Webhooks received and plugin activity, newest first. */
	public static function logs( WP_REST_Request $r ) {
		$page  = max( 1, (int) $r['page'] );
		$found = Cray_Logs::query( array( 'show' => (string) $r['show'], 'search' => trim( sanitize_text_field( (string) $r['search'] ) ), 'page' => $page ) );
		$items = array();
		foreach ( $found['items'] as $row ) {
			$context = $row['context'] ? json_decode( $row['context'], true ) : null;
			$items[] = array(
				'id'          => (int) $row['id'],
				'when'        => wp_date( get_option( 'date_format' ) . ' H:i:s', strtotime( $row['created_at'] . ' UTC' ) ),
				'webhook'     => 'activity' !== $row['kind'],
				'level'       => $row['level'],
				'environment' => $row['environment'],
				'reference'   => $row['reference'],
				'message'     => $row['message'],
				'signature'   => isset( $context['signature'] ) && 'activity' !== $row['kind'] ? $context['signature'] : '',
				'outcome'     => isset( $context['outcome'] ) && 'activity' !== $row['kind'] ? $context['outcome'] : '',
				'details'     => $context ? wp_json_encode( $context, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) : '',
			);
		}
		return rest_ensure_response(
			array(
				'items'       => $items,
				'total'       => $found['total'],
				'pages'       => max( 1, (int) ceil( $found['total'] / Cray_Logs::PER_PAGE ) ),
				'page'        => $page,
				'keep_days'   => Cray_Logs::KEEP_DAYS,
				'logging'     => Cray_Settings::logging(),
				'webhook_url' => Cray_Settings::webhook_url(),
				'https'       => is_ssl(),
			)
		);
	}

	private static function local_time( $utc ) {
		if ( ! $utc ) {
			return '';
		}
		$ts = strtotime( $utc . ' UTC' );
		return $ts ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) : '';
	}

	/** What the dashboard may see of a row: no public token, no raw meta. */
	public static function public_row( array $t ) {
		$methods = Cray_Currencies::method_labels();
		$paid    = 'paid' === $t['status'];
		$order   = '';
		if ( $t['order_id'] && function_exists( 'wc_get_order' ) ) {
			$o     = wc_get_order( $t['order_id'] );
			$order = $o ? $o->get_edit_order_url() : '';
		}
		$pay_cur = $t['pay_currency'] ? $t['pay_currency'] : $t['currency'];
		$pay_amt = '' !== (string) $t['pay_amount'] ? $t['pay_amount'] : $t['amount'];
		return array(
			'id'                 => (int) $t['id'],
			'reference'          => $t['reference'],
			'status'             => $t['status'],
			'status_note'        => $t['status_note'],
			'method'             => $t['method'],
			'method_label'       => isset( $methods[ $t['method'] ] ) ? $methods[ $t['method'] ] : $t['method'],
			'provider'           => $t['provider'],
			'amount'             => (string) $t['amount'],
			'currency'           => $t['currency'],
			'pay_amount'         => (string) $pay_amt,
			'pay_currency'       => $pay_cur,
			'amount_received'    => (string) $t['amount_received'],
			'pay_to'             => $t['pay_to'],
			'provider_reference' => (string) $t['provider_reference'],
			'source'             => $t['source'],
			'order_id'           => (int) $t['order_id'],
			'order_url'          => $order,
			'customer_name'      => $t['customer_name'],
			'customer_email'     => $t['customer_email'],
			'customer_phone'     => $t['customer_phone'],
			'description'        => $t['description'],
			'environment'        => $t['environment'],
			'created'            => self::local_time( $t['created_at'] ),
			'paid'               => $paid ? self::local_time( $t['paid_at'] ) : '',
			'expires'            => self::local_time( $t['expires_at'] ),
			'checked'            => self::local_time( $t['last_checked_at'] ),
			'when'               => self::local_time( $paid && $t['paid_at'] ? $t['paid_at'] : $t['created_at'] ),
			'can_recheck'        => ! $paid && 'usdt_deposit' !== $t['source'],
			'can_link'           => Cray_Payment_Service::can_link_deposit( $t ),
			'can_mark'           => 'usdt' === $t['method'] && in_array( $t['status'], array( 'pending', 'review', 'expired' ), true ),
		);
	}

	public static function recheck( WP_REST_Request $r ) {
		$txn = Cray_Transactions::get( (int) $r['id'] );
		if ( ! $txn ) {
			return new WP_Error( 'cray_not_found', __( 'Transaction not found.', 'cray-payments' ), array( 'status' => 404 ) );
		}
		$row = self::public_row( $txn );
		if ( ! $row['can_recheck'] ) {
			return new WP_Error( 'cray_no_recheck', __( 'This payment cannot be checked with Cray.', 'cray-payments' ), array( 'status' => 400 ) );
		}
		$service = new Cray_Payment_Service();
		return rest_ensure_response( self::public_row( $service->confirm( $txn ) ) );
	}

	/** Confirm a bank transfer with the transaction ID shown in the Cray dashboard. */
	public static function deposit( WP_REST_Request $r ) {
		$txn = Cray_Transactions::get( (int) $r['id'] );
		if ( ! $txn ) {
			return new WP_Error( 'cray_not_found', __( 'Transaction not found.', 'cray-payments' ), array( 'status' => 404 ) );
		}
		$in      = self::body( $r );
		$id      = isset( $in['transaction_id'] ) && is_string( $in['transaction_id'] ) ? $in['transaction_id'] : '';
		$service = new Cray_Payment_Service();
		$result  = $service->confirm_by_transaction_id( $txn, $id, get_current_user_id() );
		return is_wp_error( $result ) ? $result : rest_ensure_response( self::public_row( $result ) );
	}

	public static function received( WP_REST_Request $r ) {
		$txn = Cray_Transactions::get( (int) $r['id'] );
		if ( ! $txn ) {
			return new WP_Error( 'cray_not_found', __( 'Transaction not found.', 'cray-payments' ), array( 'status' => 404 ) );
		}
		if ( ! Cray_Payment_Service::mark_received_manually( $txn, get_current_user_id() ) ) {
			return new WP_Error( 'cray_no_mark', __( 'This payment cannot be marked as received.', 'cray-payments' ), array( 'status' => 400 ) );
		}
		return rest_ensure_response( self::public_row( Cray_Transactions::get( $txn['id'] ) ) );
	}

	// ------------------------------------------------------- settings API

	/** Request body as unslashed array (REST already unslashes JSON and form bodies). */
	private static function body( WP_REST_Request $r ) {
		$json = $r->get_json_params();
		$in   = is_array( $json ) ? $json : $r->get_body_params();
		return is_array( $in ) ? $in : array();
	}

	/**
	 * Everything the settings screens show. Secrets are reported by state only
	 * (constant, saved, unreadable, empty), never by value; subaccounts by an
	 * opaque id, never by token.
	 */
	public static function settings_payload() {
		$s    = Cray_Settings::all();
		$envs = array();
		foreach ( Cray_Settings::ENVIRONMENTS as $env ) {
			$p       = $env . '_';
			$secrets = array();
			foreach ( array( 'api_key', 'webhook_keys', 'signing_key' ) as $key ) {
				$secrets[ $key ] = array(
					'state'    => Cray_Settings::secret_state( $env, $key ),
					'constant' => Cray_Settings::constant_for( $env, $key ),
				);
			}
			$token = (string) Cray_Settings::get_for( $env, 'subaccount_token' );
			$subs  = array();
			foreach ( Cray_Settings::subaccounts( $env ) as $sub ) {
				$subs[] = array(
					'id'    => Cray_Settings_Actions::subaccount_id( $sub['token'] ),
					'name'  => $sub['name'],
					'email' => $sub['email'],
				);
			}
			$wallet   = Cray_Settings::usdt_wallet( $env );
			$networks = array();
			foreach ( Cray_Settings::usdt_networks() as $key => $net ) {
				$networks[] = array( 'key' => $key, 'label' => $net['label'] );
			}
			$envs[ $env ] = array(
				'label'            => Cray_Admin::env_label( $env ),
				'configured'       => Cray_Settings::is_configured( $env ),
				'base_url'         => (string) $s[ $p . 'base_url' ],
				'sign_requests'    => (int) $s[ $p . 'sign_requests' ],
				'signing_key_id'   => Cray_Settings::is_constant( $env, 'signing_key_id' ) ? '' : (string) $s[ $p . 'signing_key_id' ],
				'signing_key_id_constant' => Cray_Settings::is_constant( $env, 'signing_key_id' ) ? Cray_Settings::constant_for( $env, 'signing_key_id' ) : '',
				'secrets'          => $secrets,
				'subaccounts'      => $subs,
				'subaccount'       => '' !== $token ? Cray_Settings_Actions::subaccount_id( $token ) : '',
				'subaccount_set'   => '' !== $token,
				'subaccount_constant' => Cray_Settings::is_constant( $env, 'subaccount_token' ) ? Cray_Settings::constant_for( $env, 'subaccount_token' ) : '',
				'usdt_network'     => (string) $s[ $p . 'usdt_network' ],
				'usdt_networks'    => $networks,
				'wallet'           => $wallet ? array( 'address' => $wallet['address'], 'network' => $wallet['network_label'], 'asset' => $wallet['asset_id'] ) : null,
			);
		}

		$labels     = Cray_Currencies::method_labels();
		$names      = Cray_Currencies::names();
		$offered    = Cray_Settings::offered_currencies();
		$currencies = array();
		foreach ( Cray_Currencies::SUPPORTED as $code ) {
			$ok  = array();
			$why = array();
			foreach ( Cray_Currencies::availability( $code ) as $m => $reason ) {
				if ( '' === $reason ) {
					$ok[] = $labels[ $m ];
				} else {
					$why[] = $labels[ $m ] . ': ' . $reason;
				}
			}
			$currencies[] = array( 'code' => $code, 'name' => $names[ $code ], 'offered' => in_array( $code, $offered, true ), 'ways' => $ok, 'missing' => $why );
		}
		$pages = array();
		foreach ( get_pages( array( 'post_status' => 'publish', 'sort_column' => 'post_title' ) ) as $page ) {
			$pages[] = array( 'id' => (int) $page->ID, 'title' => $page->post_title ? $page->post_title : '#' . $page->ID );
		}

		return array(
			'environment'       => Cray_Settings::environment(),
			'envs'              => $envs,
			'webhook_url'       => Cray_Settings::webhook_url(),
			'https'             => is_ssl(),
			'methods'           => array_values( (array) $s['methods'] ),
			'method_labels'     => $labels,
			'currencies'        => $currencies,
			'card_currencies'   => (string) $s['card_currencies'],
			'fee_bearer'        => (string) $s['fee_bearer'],
			'va_provider'       => (string) $s['va_provider'],
			'va_expiry_seconds' => (int) $s['va_expiry_seconds'],
			'usdt_rates'        => (string) $s['usdt_rates'],
			'business_name'     => (string) $s['business_name'],
			'success_page_id'   => (int) $s['success_page_id'],
			'pages'             => $pages,
			'logging'           => Cray_Settings::logging(),
			'debug'             => (int) $s['debug'],
			'dashboard_slug'    => self::slug(),
			'dashboard_url'     => self::url(),
			'home'              => trailingslashit( home_url() ),
			'key_failed'        => Cray_Crypto::$failed,
			'key_source'        => Cray_Crypto::key_source(),
		);
	}

	public static function get_settings() {
		return rest_ensure_response( self::settings_payload() );
	}

	public static function save_settings( WP_REST_Request $r ) {
		$in = self::body( $r );
		// Only the settings this screen knows; anything else in the body is ignored.
		$result             = Cray_Settings_Actions::apply_settings( $in );
		$result['settings'] = self::settings_payload();
		$result['dashboard_url'] = self::url();
		return rest_ensure_response( $result );
	}

	public static function connection( WP_REST_Request $r ) {
		$env    = $r['env'];
		$result = 'test' === $r['action'] ? Cray_Settings_Actions::test_connection( $env ) : Cray_Settings_Actions::load_subaccounts( $env );
		$result['settings'] = self::settings_payload();
		return rest_ensure_response( $result );
	}

	public static function usdt_request( WP_REST_Request $r ) {
		$result             = Cray_Settings_Actions::request_usdt( $r['env'] );
		$result['settings'] = self::settings_payload();
		return rest_ensure_response( $result );
	}

	public static function usdt_remove( WP_REST_Request $r ) {
		$result             = Cray_Settings_Actions::forget_usdt( $r['env'] );
		$result['settings'] = self::settings_payload();
		return rest_ensure_response( $result );
	}

	public static function form_payload() {
		$look    = Cray_Appearance::saved();
		$form    = Cray_Form_Config::saved();
		$names   = Cray_Currencies::names();
		$offered = Cray_Settings::offered_currencies();
		$codes   = $offered;
		if ( ! in_array( $form['form_currency'], $codes, true ) ) {
			array_unshift( $codes, $form['form_currency'] );
		}
		$presets = array();
		foreach ( (array) $form['form_presets'] as $code => $list ) {
			$presets[ $code ] = array_values( array_filter( array_map(
				function ( $v ) {
					return false !== strpos( $v, '.' ) ? rtrim( rtrim( $v, '0' ), '.' ) : $v;
				},
				explode( ',', (string) $list )
			), 'strlen' ) );
		}
		$custom = Cray_Texts::custom();
		$groups = array();
		foreach ( Cray_Texts::groups() as $gkey => $group ) {
			$fields = array();
			foreach ( $group['fields'] as $key => $f ) {
				$fields[] = array(
					'key'     => $key,
					'label'   => $f[0],
					'default' => $f[1],
					'note'    => isset( $f[2] ) ? $f[2] : '',
					'value'   => isset( $custom[ $key ] ) ? (string) $custom[ $key ] : '',
					'long'    => strlen( $f[1] ) > 60 || 'formDescription' === $key,
				);
			}
			$groups[] = array( 'key' => $gkey, 'title' => $group['title'], 'fields' => $fields );
		}
		$img = function ( $id ) {
			$src = $id ? wp_get_attachment_image_url( (int) $id, 'medium' ) : '';
			return $src ? $src : '';
		};
		return array(
			'look'       => array_merge( $look, array( 'logo_url' => $img( $look['logo_id'] ), 'panel_image_url' => $img( $look['panel_image_id'] ) ) ),
			'designs'    => Cray_Appearance::labels(),
			'business'   => (string) Cray_Settings::get( 'business_name' ),
			'form'       => array_merge( $form, array( 'form_presets' => (object) $presets, 'form_minimums' => (object) $form['form_minimums'] ) ),
			'codes'      => array_values( $codes ),
			'names'      => $names,
			'presetSlots' => Cray_Form_Config::PRESETS,
			'texts'      => $groups,
			'preview'    => add_query_arg( 'cray_preview', wp_create_nonce( 'cray_payments_preview' ), home_url( '/' ) ),
			'media'      => esc_url_raw( rest_url( 'wp/v2/media' ) ),
			'canUpload'  => current_user_can( 'upload_files' ),
		);
	}

	public static function get_form() {
		return rest_ensure_response( self::form_payload() );
	}

	public static function save_form( WP_REST_Request $r ) {
		$result         = Cray_Settings_Actions::apply_form( self::body( $r ) );
		$result['form'] = self::form_payload();
		return rest_ensure_response( $result );
	}

	// -------------------------------------------------------- preferences

	const SCHEMES = array(
		'brand'    => '',
		'blue'     => '#1f5fbf',
		'teal'     => '#0f766e',
		'green'    => '#15803d',
		'violet'   => '#6d28d9',
		'rose'     => '#be123c',
		'amber'    => '#b45309',
		'graphite' => '#3f4652',
	);

	public static function prefs() {
		$p = get_user_meta( get_current_user_id(), 'cray_dashboard_prefs', true );
		$p = is_array( $p ) ? $p : array();
		return array(
			'theme'  => isset( $p['theme'] ) && in_array( $p['theme'], array( 'system', 'light', 'dark' ), true ) ? $p['theme'] : 'system',
			'scheme' => isset( $p['scheme'] ) && ( isset( self::SCHEMES[ $p['scheme'] ] ) || 'custom' === $p['scheme'] ) ? $p['scheme'] : 'brand',
			'custom' => isset( $p['custom'] ) ? (string) sanitize_hex_color( $p['custom'] ) : '',
		);
	}

	public static function save_prefs( WP_REST_Request $r ) {
		$in  = self::body( $r );
		$cur = self::prefs();
		$new = array(
			'theme'  => isset( $in['theme'] ) && in_array( $in['theme'], array( 'system', 'light', 'dark' ), true ) ? $in['theme'] : $cur['theme'],
			'scheme' => isset( $in['scheme'] ) && ( isset( self::SCHEMES[ $in['scheme'] ] ) || 'custom' === $in['scheme'] ) ? $in['scheme'] : $cur['scheme'],
			'custom' => isset( $in['custom'] ) ? (string) sanitize_hex_color( (string) $in['custom'] ) : $cur['custom'],
		);
		update_user_meta( get_current_user_id(), 'cray_dashboard_prefs', $new );
		return rest_ensure_response( $new );
	}

	/** Spreadsheet apps run cells that start with these as formulas; payers control names. */
	private static function cell( $value ) {
		$value = (string) $value;
		return ( '' !== $value && false !== strpos( "=+-@\t\r", $value[0] ) ) ? "'" . $value : $value;
	}

	public static function export( WP_REST_Request $r ) {
		$f = self::filters( $r );
		if ( is_wp_error( $f ) ) {
			return $f;
		}
		$args = $f[0];
		$name = sprintf( 'cray-payments-%s-%s-to-%s.csv', $args['environment'], reset( $f[1] ), end( $f[1] ) );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // So Excel reads ₦, ₵ and names correctly.
		fputcsv( $out, array( 'Date', 'Reference', 'Status', 'Method', 'Provider', 'Price', 'Price currency', 'Amount to pay', 'Pay currency', 'Amount received', 'Payer name', 'Payer email', 'Payer phone', 'Description', 'Cray reference', 'Order', 'Environment', 'Note' ) );
		foreach ( Cray_Transactions::each_matching( $args ) as $t ) {
			$row = self::public_row( $t );
			fputcsv(
				$out,
				array_map(
					array( __CLASS__, 'cell' ),
					array( $row['when'], $row['reference'], $row['status'], $row['method_label'], $row['provider'], $row['amount'], $row['currency'], $row['pay_amount'], $row['pay_currency'], $row['amount_received'], $row['customer_name'], $row['customer_email'], $row['customer_phone'], $row['description'], $row['provider_reference'], $row['order_id'] ? $row['order_id'] : '', $row['environment'], $row['status_note'] )
				)
			);
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}
}
