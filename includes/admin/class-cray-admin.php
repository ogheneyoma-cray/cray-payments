<?php
/**
 * Admin screens: Settings (environment switch, per-environment connections,
 * connection test, subaccount lookup) and Transactions.
 *
 * @package CrayPayments
 */

defined( 'ABSPATH' ) || exit;

class Cray_Admin {

	const CAP  = 'manage_options';
	const SLUG = 'cray-payments';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_cray_payments_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_cray_payments_save_appearance', array( __CLASS__, 'save_appearance' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_post_cray_payments_test', array( __CLASS__, 'test_connection' ) );
		add_action( 'admin_post_cray_payments_subaccounts', array( __CLASS__, 'fetch_subaccounts' ) );
		add_action( 'admin_post_cray_payments_recheck', array( __CLASS__, 'recheck' ) );
		add_action( 'admin_post_cray_payments_usdt_wallet', array( __CLASS__, 'usdt_wallet' ) );
		add_action( 'admin_post_cray_payments_usdt_forget', array( __CLASS__, 'usdt_forget' ) );
		add_action( 'admin_post_cray_payments_deposit', array( __CLASS__, 'deposit' ) );
		add_action( 'admin_post_cray_payments_mark_received', array( __CLASS__, 'mark_received' ) );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 100 );
		add_action( 'admin_notices', array( __CLASS__, 'key_notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CRAY_PAYMENTS_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function env_label( $env ) {
		return 'live' === $env ? __( 'Live', 'cray-payments' ) : __( 'Test', 'cray-payments' );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Settings', 'cray-payments' ) . '</a>' );
		return $links;
	}

	/** Always-visible reminder of which Cray environment is taking payments. */
	public static function admin_bar( $bar ) {
		if ( ! current_user_can( self::CAP ) || ! is_admin() ) {
			return;
		}
		$env = Cray_Settings::environment();
		$bar->add_node(
			array(
				'id'    => 'cray-payments-env',
				'title' => sprintf(
					'<span style="display:inline-block;padding:0 8px;border-radius:3px;background:%1$s;color:#fff;font-weight:600">%2$s</span>',
					'live' === $env ? '#008a20' : '#b26200',
					/* translators: %s: environment name */
					esc_html( sprintf( __( 'Cray: %s', 'cray-payments' ), 'live' === $env ? __( 'Live', 'cray-payments' ) : __( 'Test mode', 'cray-payments' ) ) )
				),
				'href'  => admin_url( 'admin.php?page=' . self::SLUG ),
			)
		);
	}

	public static function menu() {
		add_menu_page( __( 'Cray Payments', 'cray-payments' ), __( 'Cray Payments', 'cray-payments' ), self::CAP, self::SLUG, array( __CLASS__, 'render_settings' ), 'dashicons-money-alt', 56 );
		add_submenu_page( self::SLUG, __( 'Settings', 'cray-payments' ), __( 'Settings', 'cray-payments' ), self::CAP, self::SLUG, array( __CLASS__, 'render_settings' ) );
		add_submenu_page( self::SLUG, __( 'Payment form', 'cray-payments' ), __( 'Payment form', 'cray-payments' ), self::CAP, self::SLUG . '-appearance', array( __CLASS__, 'render_appearance' ) );
		add_submenu_page( self::SLUG, __( 'Transactions', 'cray-payments' ), __( 'Transactions', 'cray-payments' ), self::CAP, self::SLUG . '-transactions', array( __CLASS__, 'render_transactions' ) );
		// A full URL as the menu slug makes WordPress link straight to the front-end dashboard.
		add_submenu_page( self::SLUG, __( 'Dashboard', 'cray-payments' ), __( 'Dashboard ↗', 'cray-payments' ), self::CAP, Cray_Dashboard::url() );
	}

	private static function notice_redirect( $type, $message, $page = self::SLUG ) {
		set_transient( 'cray_payments_notice_' . get_current_user_id(), array( 'type' => $type, 'message' => $message ), 60 );
		$url = admin_url( 'admin.php?page=' . $page );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks which tab to reopen.
		$tab = isset( $_REQUEST['cray_tab'] ) ? sanitize_key( $_REQUEST['cray_tab'] ) : ( isset( $_GET['env'] ) ? sanitize_key( $_GET['env'] ) : '' );
		if ( self::SLUG === $page && in_array( $tab, Cray_Settings::ENVIRONMENTS, true ) ) {
			$url = add_query_arg( 'tab', $tab, $url );
		}
		wp_safe_redirect( $url );
		exit;
	}

	private static function show_notice() {
		$key    = 'cray_payments_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! $notice ) {
			return;
		}
		delete_transient( $key );
		printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $notice['type'] ), wp_kses_post( $notice['message'] ) );
	}

	private static function env_from_request() {
		$env = isset( $_GET['env'] ) ? sanitize_key( $_GET['env'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked by caller.
		return in_array( $env, Cray_Settings::ENVIRONMENTS, true ) ? $env : Cray_Settings::environment();
	}

	// ---------------------------------------------------------------- actions

	/** Presents a shared action's result as a wp-admin notice and goes back. */
	private static function finish( array $r, $page = self::SLUG ) {
		self::notice_redirect( $r['type'], esc_html( $r['message'] ), $page );
	}

	public static function save() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'cray-payments' ) );
		}
		check_admin_referer( 'cray_payments_save' );
		$in = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised field by field in apply_settings().
		$in = is_array( $in ) ? $in : array();
		// This page posts the whole form: an unticked box or empty list is absent, so make it explicit.
		$in += array(
			'environment' => 'sandbox',
			'methods'     => array(),
			'currencies'  => array(),
			'debug'       => 0,
		);
		foreach ( Cray_Settings::ENVIRONMENTS as $env ) {
			$in += array( $env . '_sign_requests' => 0 );
		}
		self::finish( Cray_Settings_Actions::apply_settings( $in ) );
	}

	public static function test_connection() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'cray-payments' ) );
		}
		check_admin_referer( 'cray_payments_test' );
		self::finish( Cray_Settings_Actions::test_connection( self::env_from_request() ) );
	}

	public static function fetch_subaccounts() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'cray-payments' ) );
		}
		check_admin_referer( 'cray_payments_subaccounts' );
		self::finish( Cray_Settings_Actions::load_subaccounts( self::env_from_request() ) );
	}

	public static function usdt_wallet() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'cray-payments' ) );
		}
		check_admin_referer( 'cray_payments_usdt_wallet' );
		self::finish( Cray_Settings_Actions::request_usdt( self::env_from_request() ) );
	}

	public static function usdt_forget() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'cray-payments' ) );
		}
		check_admin_referer( 'cray_payments_usdt_forget' );
		self::finish( Cray_Settings_Actions::forget_usdt( self::env_from_request() ) );
	}

	public static function mark_received() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'cray-payments' ) );
		}
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		check_admin_referer( 'cray_payments_mark_received_' . $id );
		$txn = Cray_Transactions::get( $id );
		if ( $txn && Cray_Payment_Service::mark_received_manually( $txn, get_current_user_id() ) ) {
			self::notice_redirect( 'success', __( 'Marked as received.', 'cray-payments' ), self::SLUG . '-transactions' );
		}
		self::notice_redirect( 'error', __( 'This transaction cannot be marked as received.', 'cray-payments' ), self::SLUG . '-transactions' );
	}

	/** Confirm a bank transfer with the transaction ID shown in the Cray dashboard. */
	public static function deposit() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'cray-payments' ) );
		}
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		check_admin_referer( 'cray_payments_deposit_' . $id );
		$txn = Cray_Transactions::get( $id );
		if ( ! $txn ) {
			self::notice_redirect( 'error', __( 'Transaction not found.', 'cray-payments' ), self::SLUG . '-transactions' );
		}
		$service = new Cray_Payment_Service();
		$result  = $service->confirm_by_transaction_id( $txn, isset( $_POST['transaction_id'] ) ? sanitize_text_field( wp_unslash( $_POST['transaction_id'] ) ) : '', get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			self::notice_redirect( 'error', esc_html( $result->get_error_message() ), self::SLUG . '-transactions' );
		}
		/* translators: %s: status */
		self::notice_redirect( 'info', sprintf( __( 'Checked with Cray. Status: %s', 'cray-payments' ), esc_html( $result['status'] ) ), self::SLUG . '-transactions' );
	}

	public static function recheck() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'cray-payments' ) );
		}
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		check_admin_referer( 'cray_payments_recheck_' . $id );
		$txn = Cray_Transactions::get( $id );
		if ( $txn ) {
			$service = new Cray_Payment_Service();
			$txn     = $service->confirm( $txn );
			/* translators: %s: status */
			self::notice_redirect( 'info', sprintf( __( 'Checked with Cray. Status: %s', 'cray-payments' ), esc_html( $txn['status'] ) ), self::SLUG . '-transactions' );
		}
		self::notice_redirect( 'error', __( 'Transaction not found.', 'cray-payments' ), self::SLUG . '-transactions' );
	}

	// ---------------------------------------------------------------- screens

	/** Warns when saved keys cannot be decrypted, or when the encryption key lives in the database. */
	public static function key_notice() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		Cray_Settings::all(); // Loads (and decrypts) the settings, so a failure is known.
		$screen  = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$on_ours = $screen && false !== strpos( (string) $screen->id, self::SLUG );
		if ( Cray_Crypto::$failed ) {
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Cray Payments cannot read its saved keys.', 'cray-payments' ) . '</strong> ';
			esc_html_e( 'They were encrypted with a different key, which happens when the WordPress security keys in wp-config.php are changed or the database is moved to another site. Payments stay off until you enter the Cray keys again.', 'cray-payments' );
			echo ' <a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Open settings', 'cray-payments' ) . '</a></p></div>';
		} elseif ( $on_ours && 'database' === Cray_Crypto::key_source() ) {
			echo '<div class="notice notice-warning"><p>';
			esc_html_e( 'Your Cray keys are encrypted, but wp-config.php has no security keys, so the encryption key is kept in the database next to them. Add a CRAY_PAYMENTS_ENCRYPTION_KEY line to wp-config.php, then enter the Cray keys again.', 'cray-payments' );
			echo '</p></div>';
		}
	}

	private static function secret_field( $env, $key, $label, $help, $multiline = false ) {
		$name     = $env . '_' . $key;
		$state    = Cray_Settings::secret_state( $env, $key );
		$saved    = 'saved' === $state || 'unreadable' === $state;
		$constant = 'constant' === $state;
		?>
		<tr>
			<th scope="row"><label for="cray-<?php echo esc_attr( $name ); ?>"><?php echo esc_html( $label ); ?></label></th>
			<td>
				<?php if ( $constant ) : ?>
					<p><code><?php echo esc_html( Cray_Settings::constant_for( $env, $key ) ); ?></code> <?php esc_html_e( 'is set in wp-config.php.', 'cray-payments' ); ?></p>
				<?php else : ?>
					<?php if ( $saved ) : ?>
						<p class="cray-saved"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> <?php echo 'unreadable' === $state ? esc_html__( 'Saved, but cannot be decrypted. Enter it again or remove it.', 'cray-payments' ) : esc_html__( 'Saved, encrypted', 'cray-payments' ); ?></p>
					<?php endif; ?>
					<?php if ( $multiline ) : ?>
						<textarea id="cray-<?php echo esc_attr( $name ); ?>" name="<?php echo esc_attr( $name ); ?>" rows="4" class="large-text code" autocomplete="off" placeholder="<?php echo $saved ? esc_attr__( 'Paste a new value to replace the saved one', 'cray-payments' ) : ''; ?>"></textarea>
					<?php else : ?>
						<input type="password" id="cray-<?php echo esc_attr( $name ); ?>" name="<?php echo esc_attr( $name ); ?>" class="regular-text code" autocomplete="new-password" placeholder="<?php echo $saved ? esc_attr__( 'Enter a new value to replace the saved one', 'cray-payments' ) : ''; ?>">
					<?php endif; ?>
					<?php if ( $saved ) : ?>
						<br><label><input type="checkbox" name="clear_<?php echo esc_attr( $name ); ?>" value="1"> <?php esc_html_e( 'Remove saved value', 'cray-payments' ); ?></label>
					<?php endif; ?>
				<?php endif; ?>
				<?php if ( $help ) : ?>
					<p class="description"><?php echo wp_kses_post( $help ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	private static function connection_section( $env, array $s, $shown ) {
		$p           = $env . '_';
		$active      = Cray_Settings::environment() === $env;
		$subaccounts = Cray_Settings::subaccounts( $env );
		$configured  = Cray_Settings::is_configured( $env );
		?>
		<div class="cray-env-card cray-env-card--<?php echo esc_attr( $env ); ?>" id="cray-panel-<?php echo esc_attr( $env ); ?>" role="tabpanel" aria-labelledby="cray-tab-<?php echo esc_attr( $env ); ?>" data-env="<?php echo esc_attr( $env ); ?>" <?php echo $shown ? '' : 'hidden'; ?>>
			<div class="cray-env-head">
				<h2>
					<?php
					/* translators: %s: environment name */
					echo esc_html( sprintf( __( '%s settings', 'cray-payments' ), self::env_label( $env ) ) );
					?>
				</h2>
				<span class="cray-state <?php echo $configured ? 'is-ok' : 'is-missing'; ?>"><?php echo $configured ? esc_html__( 'API key set', 'cray-payments' ) : esc_html__( 'API key missing', 'cray-payments' ); ?></span>
			</div>
			<p class="cray-env-note" data-in-use="<?php esc_attr_e( 'Payments are using these settings now.', 'cray-payments' ); ?>" data-not-in-use="<?php echo esc_attr( 'live' === $env ? __( 'Payments are not using these settings. Turn on Live mode above to use them.', 'cray-payments' ) : __( 'Payments are not using these settings. Turn off Live mode above to use them.', 'cray-payments' ) ); ?>">
				<?php
				if ( $active ) {
					esc_html_e( 'Payments are using these settings now.', 'cray-payments' );
				} elseif ( 'live' === $env ) {
					esc_html_e( 'Payments are not using these settings. Turn on Live mode above to use them.', 'cray-payments' );
				} else {
					esc_html_e( 'Payments are not using these settings. Turn off Live mode above to use them.', 'cray-payments' );
				}
				?>
			</p>
			<p class="cray-env-actions">
				<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=cray_payments_test&env=' . $env ), 'cray_payments_test' ) ); ?>"><?php esc_html_e( 'Test connection', 'cray-payments' ); ?></a>
				<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=cray_payments_subaccounts&env=' . $env ), 'cray_payments_subaccounts' ) ); ?>"><?php esc_html_e( 'Load subaccounts', 'cray-payments' ); ?></a>
				<span class="description"><?php esc_html_e( 'Uses the saved values. Save first after changing anything.', 'cray-payments' ); ?></span>
			</p>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="cray-<?php echo esc_attr( $p ); ?>base_url"><?php esc_html_e( 'API base URL', 'cray-payments' ); ?></label></th>
					<td>
						<input type="url" id="cray-<?php echo esc_attr( $p ); ?>base_url" name="<?php echo esc_attr( $p ); ?>base_url" class="regular-text code" value="<?php echo esc_attr( $s[ $p . 'base_url' ] ); ?>">
						<p class="description"><?php echo 'live' === $env ? esc_html__( 'Cray production API. Requests go to this URL plus the endpoint path, e.g. …/api/balance.', 'cray-payments' ) : esc_html__( 'Cray staging API. No real money moves here.', 'cray-payments' ); ?></p>
					</td>
				</tr>
				<?php self::secret_field( $env, 'api_key', __( 'API key', 'cray-payments' ), 'live' === $env ? __( 'Your live key from the Cray dashboard (collection scope). Never use it on sandbox.', 'cray-payments' ) : __( 'Your staging key from the Cray dashboard.', 'cray-payments' ) ); ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Request signing', 'cray-payments' ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $p ); ?>sign_requests" value="1" <?php checked( 1, (int) $s[ $p . 'sign_requests' ] ); ?>> <?php esc_html_e( 'Sign every request with an ES256 key (X-Signature)', 'cray-payments' ); ?></label>
						<p class="description"><?php esc_html_e( 'Turn on if Test connection reports SIGNATURE_REQUIRED.', 'cray-payments' ); ?></p>
					</td>
				</tr>
				<?php self::secret_field( $env, 'signing_key', __( 'Signing private key (PEM)', 'cray-payments' ), __( 'Only needed with request signing. Generate it with <code>openssl ecparam -name prime256v1 -genkey -noout -out cray-signing-key.pem</code> and register the public key in the dashboard.', 'cray-payments' ), true ); ?>
				<tr>
					<th scope="row"><label for="cray-<?php echo esc_attr( $p ); ?>signing_key_id"><?php esc_html_e( 'Signing key ID (kid)', 'cray-payments' ); ?></label></th>
					<td><input type="text" id="cray-<?php echo esc_attr( $p ); ?>signing_key_id" name="<?php echo esc_attr( $p ); ?>signing_key_id" class="regular-text code" value="<?php echo esc_attr( Cray_Settings::is_constant( $env, 'signing_key_id' ) ? '' : $s[ $p . 'signing_key_id' ] ); ?>" <?php disabled( Cray_Settings::is_constant( $env, 'signing_key_id' ) ); ?>></td>
				</tr>
				<?php self::secret_field( $env, 'webhook_keys', __( 'Previous API key (optional)', 'cray-payments' ), __( 'Webhooks are verified with the API key above, because Cray signs them with your Secret Key. Only fill this in while rotating keys, so webhooks signed with the old key still verify. Clear it once the rotation is done.', 'cray-payments' ), true ); ?>
				<tr>
					<th scope="row"><label for="cray-<?php echo esc_attr( $p ); ?>subaccount_token"><?php esc_html_e( 'Card subaccount', 'cray-payments' ); ?></label></th>
					<td>
						<?php if ( Cray_Settings::is_constant( $env, 'subaccount_token' ) ) : ?>
							<p><code><?php echo esc_html( Cray_Settings::constant_for( $env, 'subaccount_token' ) ); ?></code> <?php esc_html_e( 'is set in wp-config.php.', 'cray-payments' ); ?></p>
						<?php elseif ( ! empty( $subaccounts ) ) : ?>
							<select id="cray-<?php echo esc_attr( $p ); ?>subaccount_token" name="<?php echo esc_attr( $p ); ?>subaccount_token">
								<option value=""><?php esc_html_e( 'Select a subaccount', 'cray-payments' ); ?></option>
								<?php foreach ( $subaccounts as $sub ) : ?>
									<option value="<?php echo esc_attr( $sub['token'] ); ?>" <?php selected( $s[ $p . 'subaccount_token' ], $sub['token'] ); ?>><?php echo esc_html( trim( $sub['name'] . ' ' . $sub['email'] ) ); ?></option>
								<?php endforeach; ?>
							</select>
						<?php else : ?>
							<input type="text" id="cray-<?php echo esc_attr( $p ); ?>subaccount_token" name="<?php echo esc_attr( $p ); ?>subaccount_token" class="regular-text code" value="<?php echo esc_attr( $s[ $p . 'subaccount_token' ] ); ?>">
						<?php endif; ?>
						<p class="description"><?php esc_html_e( 'Card payments use Cray Hosted Checkout and need a subaccount. Use "Load subaccounts" to pick one.', 'cray-payments' ); ?></p>
					</td>
				</tr>
				<?php $wallet = Cray_Settings::usdt_wallet( $env ); ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'USDT address', 'cray-payments' ); ?></th>
					<td>
						<?php if ( $wallet ) : ?>
							<div class="cray-wallet">
								<code class="cray-wallet-address"><?php echo esc_html( $wallet['address'] ); ?></code>
								<span class="cray-wallet-meta">
									<?php
									/* translators: 1: network, 2: asset id */
									echo esc_html( sprintf( __( 'Permanent · %1$s · asset %2$s', 'cray-payments' ), $wallet['network_label'], $wallet['asset_id'] ) );
									?>
								</span>
							</div>
							<input type="hidden" name="<?php echo esc_attr( $p ); ?>usdt_network" value="<?php echo esc_attr( $wallet['network'] ); ?>">
							<p class="description"><?php esc_html_e( 'Shown to every payer who picks USDT. Each payment is given a slightly different USDT amount so deposits can be matched to it.', 'cray-payments' ); ?>
								<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=cray_payments_usdt_forget&env=' . $env ), 'cray_payments_usdt_forget' ) ); ?>" class="cray-danger-link" onclick="return confirm('<?php echo esc_js( __( 'Remove this USDT address from the plugin? Payers will no longer see it and new deposits to it will not be matched.', 'cray-payments' ) ); ?>');"><?php esc_html_e( 'Remove address', 'cray-payments' ); ?></a>
							</p>
						<?php else : ?>
							<label for="cray-<?php echo esc_attr( $p ); ?>usdt_network" class="screen-reader-text"><?php esc_html_e( 'USDT network', 'cray-payments' ); ?></label>
							<select id="cray-<?php echo esc_attr( $p ); ?>usdt_network" name="<?php echo esc_attr( $p ); ?>usdt_network">
								<?php foreach ( Cray_Settings::usdt_networks() as $key => $network ) : ?>
									<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $s[ $p . 'usdt_network' ], $key ); ?>><?php echo esc_html( $network['label'] ); ?></option>
								<?php endforeach; ?>
							</select>
							<?php if ( $configured ) : ?>
								<a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=cray_payments_usdt_wallet&env=' . $env ), 'cray_payments_usdt_wallet' ) ); ?>"><?php esc_html_e( 'Request permanent USDT address', 'cray-payments' ); ?></a>
							<?php else : ?>
								<button type="button" class="button" disabled><?php esc_html_e( 'Request permanent USDT address', 'cray-payments' ); ?></button>
								<strong class="cray-state is-missing"><?php esc_html_e( 'Save this environment\'s API key first.', 'cray-payments' ); ?></strong>
							<?php endif; ?>
							<p class="description"><?php esc_html_e( 'Creates one permanent deposit address in Cray on the chosen network (save first if you changed the network). USDT is offered to payers once it exists.', 'cray-payments' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
			</table>
		</div>
		<?php
	}

	public static function render_settings() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$s      = Cray_Settings::all();
		$env    = Cray_Settings::environment();
		$labels = Cray_Currencies::method_labels();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks which tab to show.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : '';
		$tab = in_array( $tab, Cray_Settings::ENVIRONMENTS, true ) ? $tab : $env;
		?>
		<style>
			.cray-mode{display:flex;align-items:center;gap:16px;flex-wrap:wrap;margin:12px 0 4px;padding:14px 18px;border:1px solid #c3c4c7;border-left:4px solid #b26200;border-radius:6px;background:#fff;max-width:760px}
			.cray-mode.is-live{border-left-color:#008a20}
			.cray-toggle{position:relative;display:inline-flex;align-items:center;gap:10px;cursor:pointer;font-weight:600;font-size:14px}
			.cray-toggle input{position:absolute;width:44px;height:24px;margin:0;opacity:0;cursor:pointer}
			.cray-toggle-track{position:relative;flex:none;width:44px;height:24px;border-radius:12px;background:#b26200;transition:background .15s}
			.cray-toggle-track::after{content:"";position:absolute;top:3px;left:3px;width:18px;height:18px;border-radius:50%;background:#fff;box-shadow:0 1px 2px rgba(0,0,0,.3);transition:transform .15s}
			.cray-toggle input:checked + .cray-toggle-track{background:#008a20}
			.cray-toggle input:checked + .cray-toggle-track::after{transform:translateX(20px)}
			.cray-toggle input:focus-visible + .cray-toggle-track{outline:2px solid #2271b1;outline-offset:2px}
			.cray-mode-text{margin:0;color:#50575e}
			.cray-mode-text strong{color:#1d2327}
			.cray-mode-warn{flex-basis:100%;margin:0;color:#b32d2e}
			.cray-tabs{margin-top:24px}
			.cray-tabs .nav-tab{display:inline-flex;align-items:center;gap:6px;cursor:pointer}
			.cray-tab-dot{width:8px;height:8px;border-radius:50%;background:transparent}
			.cray-tabs .nav-tab.is-in-use .cray-tab-dot{background:#008a20}
			.cray-env-card{margin:0 0 20px;padding:4px 20px 8px;border:1px solid #c3c4c7;border-top:0;background:#fff}
			.cray-env-card[hidden]{display:none}
			.cray-env-note{margin:0 0 8px;color:#50575e}
			.cray-env-card--live .cray-env-head h2{color:#006b19}
			@media (prefers-reduced-motion:reduce){.cray-toggle-track,.cray-toggle-track::after{transition:none}}
			.cray-env-head{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
			.cray-env-head h2{margin:14px 0}
			.cray-badge{padding:2px 8px;border-radius:3px;color:#fff;font-weight:600;font-size:12px}
			.cray-badge--sandbox{background:#b26200}
			.cray-badge--live{background:#008a20}
			.cray-state{font-size:12px}
			.cray-state.is-ok{color:#008a20}
			.cray-state.is-missing{color:#b32d2e}
			.cray-env-actions{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
			.cray-saved{margin:0 0 6px;color:#008a20}
			.cray-wallet{display:flex;flex-direction:column;gap:4px;margin-bottom:6px}
			.cray-wallet-address{font-size:13px;padding:6px 8px;word-break:break-all;align-self:flex-start}
			.cray-wallet-meta{color:#50575e;font-size:12px}
			.cray-danger-link{color:#b32d2e;margin-left:6px}
			.cray-currency-table{max-width:900px}
			.cray-currency-table td,.cray-currency-table th{vertical-align:middle}
			.cray-saved .dashicons{font-size:16px;width:16px;height:16px;vertical-align:-3px}
		</style>
		<div class="wrap">
			<h1><?php esc_html_e( 'Cray Payments', 'cray-payments' ); ?></h1>
			<?php self::show_notice(); ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cray_payments_save">
				<?php wp_nonce_field( 'cray_payments_save' ); ?>

				<input type="hidden" name="cray_tab" id="cray-tab-field" value="<?php echo esc_attr( $tab ); ?>">
				<div class="cray-mode<?php echo 'live' === $env ? ' is-live' : ''; ?>" id="cray-mode">
					<label class="cray-toggle">
						<input type="checkbox" role="switch" name="environment" value="live" id="cray-live-switch" <?php checked( 'live', $env ); ?> aria-describedby="cray-mode-text">
						<span class="cray-toggle-track" aria-hidden="true"></span>
						<?php esc_html_e( 'Live mode', 'cray-payments' ); ?>
					</label>
					<p class="cray-mode-text" id="cray-mode-text"
						data-test="<?php esc_attr_e( 'Off: payments use the Test settings (Cray staging). No real money moves.', 'cray-payments' ); ?>"
						data-live="<?php esc_attr_e( 'On: payments use the Live settings and real money moves.', 'cray-payments' ); ?>">
						<?php echo 'live' === $env ? esc_html__( 'On: payments use the Live settings and real money moves.', 'cray-payments' ) : esc_html__( 'Off: payments use the Test settings (Cray staging). No real money moves.', 'cray-payments' ); ?>
					</p>
					<p class="cray-mode-warn" id="cray-mode-warn" <?php echo Cray_Settings::is_configured( 'live' ) ? '' : 'data-live-missing="1"'; ?> <?php echo ( 'live' === $env && ! Cray_Settings::is_configured( 'live' ) ) ? '' : 'hidden'; ?>><?php esc_html_e( 'The Live API key is not saved yet. Until it is, the payment form and checkout stay hidden in Live mode.', 'cray-payments' ); ?></p>
					<p class="description" style="flex-basis:100%;margin:0"><?php esc_html_e( 'The change takes effect when you save.', 'cray-payments' ); ?></p>
				</div>

				<?php if ( ! is_ssl() ) : ?>
					<div class="notice notice-warning inline"><p><?php esc_html_e( 'Cray only delivers webhooks to HTTPS URLs. This site is on HTTP, so webhooks cannot reach it. Card and mobile money still settle through status checks. Bank transfers and USDT need the webhook: without it, confirm bank transfers with their Cray transaction ID, and mark USDT received by hand. Use HTTPS or a tunnel (Local Live Link, ngrok) to test webhooks.', 'cray-payments' ); ?></p></div>
				<?php endif; ?>
				<p><?php esc_html_e( 'Webhook URL for the Cray dashboard (both environments):', 'cray-payments' ); ?> <code><?php echo esc_html( Cray_Settings::webhook_url() ); ?></code></p>

				<nav class="nav-tab-wrapper cray-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Environment settings', 'cray-payments' ); ?>">
					<?php foreach ( Cray_Settings::ENVIRONMENTS as $tab_env ) : ?>
						<a href="<?php echo esc_url( add_query_arg( array( 'page' => self::SLUG, 'tab' => $tab_env ), admin_url( 'admin.php' ) ) ); ?>"
							class="nav-tab<?php echo $tab === $tab_env ? ' nav-tab-active' : ''; ?><?php echo $env === $tab_env ? ' is-in-use' : ''; ?>"
							id="cray-tab-<?php echo esc_attr( $tab_env ); ?>" role="tab" data-env="<?php echo esc_attr( $tab_env ); ?>"
							aria-controls="cray-panel-<?php echo esc_attr( $tab_env ); ?>" aria-selected="<?php echo $tab === $tab_env ? 'true' : 'false'; ?>" tabindex="<?php echo $tab === $tab_env ? '0' : '-1'; ?>">
							<span class="cray-tab-dot" aria-hidden="true"></span>
							<?php
							/* translators: %s: environment name */
							echo esc_html( sprintf( __( '%s settings', 'cray-payments' ), self::env_label( $tab_env ) ) );
							?>
						</a>
					<?php endforeach; ?>
				</nav>
				<?php
				foreach ( Cray_Settings::ENVIRONMENTS as $panel_env ) {
					self::connection_section( $panel_env, $s, $tab === $panel_env );
				}
				?>
				<script>
				( function () {
					var tabs = Array.prototype.slice.call( document.querySelectorAll( '.cray-tabs [role="tab"]' ) );
					var field = document.getElementById( 'cray-tab-field' );
					var toggle = document.getElementById( 'cray-live-switch' );
					var mode = document.getElementById( 'cray-mode' );
					var text = document.getElementById( 'cray-mode-text' );
					var warn = document.getElementById( 'cray-mode-warn' );
					function show( env, focus ) {
						tabs.forEach( function ( t ) {
							var on = t.getAttribute( 'data-env' ) === env;
							t.classList.toggle( 'nav-tab-active', on );
							t.setAttribute( 'aria-selected', on ? 'true' : 'false' );
							t.tabIndex = on ? 0 : -1;
							document.getElementById( t.getAttribute( 'aria-controls' ) ).hidden = ! on;
							if ( on && focus ) { t.focus(); }
						} );
						field.value = env;
						if ( window.history && history.replaceState ) {
							var u = new URL( window.location.href );
							u.searchParams.set( 'tab', env );
							history.replaceState( null, '', u );
						}
					}
					tabs.forEach( function ( t, i ) {
						t.addEventListener( 'click', function ( e ) { e.preventDefault(); show( t.getAttribute( 'data-env' ) ); } );
						t.addEventListener( 'keydown', function ( e ) {
							var d = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0;
							if ( d ) { e.preventDefault(); show( tabs[ ( i + d + tabs.length ) % tabs.length ].getAttribute( 'data-env' ), true ); }
						} );
					} );
					toggle.addEventListener( 'change', function () {
						var env = toggle.checked ? 'live' : 'sandbox';
						mode.classList.toggle( 'is-live', toggle.checked );
						text.textContent = text.getAttribute( toggle.checked ? 'data-live' : 'data-test' );
						warn.hidden = ! ( toggle.checked && warn.hasAttribute( 'data-live-missing' ) );
						tabs.forEach( function ( t ) { t.classList.toggle( 'is-in-use', t.getAttribute( 'data-env' ) === env ); } );
						document.querySelectorAll( '.cray-env-note' ).forEach( function ( n ) {
							n.textContent = n.getAttribute( n.closest( '[data-env]' ).getAttribute( 'data-env' ) === env ? 'data-in-use' : 'data-not-in-use' );
						} );
						show( env );
					} );
				}() );
				</script>

				<h2><?php esc_html_e( 'Payment methods', 'cray-payments' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Enabled methods', 'cray-payments' ); ?></th>
						<td>
							<?php foreach ( $labels as $key => $label ) : ?>
								<label style="display:block"><input type="checkbox" name="methods[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, (array) $s['methods'], true ) ); ?>> <?php echo esc_html( $label ); ?></label>
							<?php endforeach; ?>
							<p class="description"><?php esc_html_e( 'Each payment only shows the methods that work for its currency: bank transfer (NGN), mobile money (NGN, GHS, KES, ZMW, XOF, XAF, MZN), Instant EFT (ZAR; Cray must turn on EFT for your account), card (the card currencies below), USDT (USDT, and currencies with a USDT rate).', 'cray-payments' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Currencies offered', 'cray-payments' ); ?></th>
						<td>
							<?php
							$offered = Cray_Settings::offered_currencies();
							$names   = Cray_Currencies::names();
							$mlabels = Cray_Currencies::method_labels();
							?>
							<table class="widefat striped cray-currency-table">
								<thead><tr>
									<th class="check-column"></th>
									<th><?php esc_html_e( 'Currency', 'cray-payments' ); ?></th>
									<th><?php esc_html_e( 'Ways to pay now', 'cray-payments' ); ?></th>
									<th><?php esc_html_e( 'Not available', 'cray-payments' ); ?></th>
								</tr></thead>
								<tbody>
								<?php foreach ( Cray_Currencies::SUPPORTED as $code ) : ?>
									<?php
									$ok  = array();
									$why = array();
									foreach ( Cray_Currencies::availability( $code ) as $m => $reason ) {
										if ( '' === $reason ) {
											$ok[] = $mlabels[ $m ];
										} else {
											$why[] = $mlabels[ $m ] . ': ' . $reason;
										}
									}
									?>
									<tr>
										<th scope="row" class="check-column"><input type="checkbox" name="currencies[]" value="<?php echo esc_attr( $code ); ?>" id="cray-cur-<?php echo esc_attr( $code ); ?>" <?php checked( in_array( $code, $offered, true ) ); ?>></th>
										<td><label for="cray-cur-<?php echo esc_attr( $code ); ?>"><strong><?php echo esc_html( $code ); ?></strong> <span class="description"><?php echo esc_html( $names[ $code ] ); ?></span></label></td>
										<td><?php echo $ok ? esc_html( implode( ', ', $ok ) ) : '<span class="cray-state is-missing">' . esc_html__( 'None: payers will not see this currency', 'cray-payments' ) . '</span>'; ?></td>
										<td class="description"><?php echo esc_html( implode( ' · ', $why ) ); ?></td>
									</tr>
								<?php endforeach; ?>
								</tbody>
							</table>
							<p class="description"><?php esc_html_e( 'Payers choose from the ticked currencies on forms with a custom amount. A currency only appears when at least one way to pay works for it in the active environment.', 'cray-payments' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cray-card_currencies"><?php esc_html_e( 'Card currencies', 'cray-payments' ); ?></label></th>
						<td><input type="text" id="cray-card_currencies" name="card_currencies" class="regular-text" value="<?php echo esc_attr( $s['card_currencies'] ); ?>">
							<p class="description"><?php esc_html_e( 'Comma-separated, e.g. NGN,USD. Only list currencies Cray has enabled for card on your account.', 'cray-payments' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="cray-fee_bearer"><?php esc_html_e( 'Card fees paid by', 'cray-payments' ); ?></label></th>
						<td><select id="cray-fee_bearer" name="fee_bearer">
							<option value="merchant" <?php selected( 'merchant', $s['fee_bearer'] ); ?>><?php esc_html_e( 'Merchant (you)', 'cray-payments' ); ?></option>
							<option value="customer" <?php selected( 'customer', $s['fee_bearer'] ); ?>><?php esc_html_e( 'Customer', 'cray-payments' ); ?></option>
						</select></td>
					</tr>
					<tr>
						<th scope="row"><label for="cray-va_provider"><?php esc_html_e( 'Bank transfer provider', 'cray-payments' ); ?></label></th>
						<td>
							<select id="cray-va_provider" name="va_provider">
								<option value="bloc" <?php selected( 'bloc', $s['va_provider'] ); ?>>Bloc</option>
								<option value="palmpay" <?php selected( 'palmpay', $s['va_provider'] ); ?>>PalmPay</option>
							</select>
							<label><?php esc_html_e( 'PalmPay account lifetime (seconds)', 'cray-payments' ); ?> <input type="number" name="va_expiry_seconds" min="1800" max="86400" value="<?php echo esc_attr( $s['va_expiry_seconds'] ); ?>" class="small-text"></label>
							<p class="description"><?php esc_html_e( 'Each bank transfer gets its own one-time NGN account. Bloc accounts expire after about 30 minutes.', 'cray-payments' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cray-usdt_rates"><?php esc_html_e( 'USDT rates', 'cray-payments' ); ?></label></th>
						<td>
							<textarea id="cray-usdt_rates" name="usdt_rates" rows="4" cols="30" class="code"><?php echo esc_textarea( $s['usdt_rates'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'One per line: currency units per 1 USDT, e.g. USD=1 or NGN=1600. Payers in these currencies can pay in USDT (USDT itself is always 1). Keep rates current.', 'cray-payments' ); ?></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Display', 'cray-payments' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="cray-business_name"><?php esc_html_e( 'Business name', 'cray-payments' ); ?></label></th>
						<td><input type="text" id="cray-business_name" name="business_name" class="regular-text" value="<?php echo esc_attr( $s['business_name'] ); ?>">
							<p class="description"><?php esc_html_e( 'Used as the virtual account name and on the OPay checkout page.', 'cray-payments' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="cray-success_page_id"><?php esc_html_e( 'After payment, go to', 'cray-payments' ); ?></label></th>
						<td>
							<?php
							wp_dropdown_pages(
								array(
									'name'              => 'success_page_id',
									'id'                => 'cray-success_page_id',
									'selected'          => (int) $s['success_page_id'],
									'show_option_none'  => __( 'Stay on the form page', 'cray-payments' ),
									'option_none_value' => 0,
								)
							);
							?>
							<p class="description"><?php esc_html_e( 'Payment form only. WooCommerce orders use the order-received page.', 'cray-payments' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cray-dashboard-slug"><?php esc_html_e( 'Payments dashboard', 'cray-payments' ); ?></label></th>
						<td>
							<code><?php echo esc_html( trailingslashit( home_url() ) ); ?></code><input type="text" class="regular-text code" style="max-width:16em" id="cray-dashboard-slug" name="dashboard_slug" value="<?php echo esc_attr( Cray_Dashboard::slug() ); ?>">
							<p class="description"><?php esc_html_e( 'A page on your site where administrators see every payment, totals per currency and money received per day. Only administrators can open it; everyone else is sent to log in.', 'cray-payments' ); ?> <a href="<?php echo esc_url( Cray_Dashboard::url() ); ?>"><?php esc_html_e( 'Open dashboard', 'cray-payments' ); ?></a></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cray-logging"><?php esc_html_e( 'Logging', 'cray-payments' ); ?></label></th>
						<td>
							<select id="cray-logging" name="logging">
								<option value="full" <?php selected( 'full', Cray_Settings::logging() ); ?>><?php esc_html_e( 'Everything', 'cray-payments' ); ?></option>
								<option value="private" <?php selected( 'private', Cray_Settings::logging() ); ?>><?php esc_html_e( 'Without personal details', 'cray-payments' ); ?></option>
								<option value="off" <?php selected( 'off', Cray_Settings::logging() ); ?>><?php esc_html_e( 'Off', 'cray-payments' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'What the payments dashboard keeps under Logs: webhooks received and what the plugin did. "Without personal details" hides who paid but keeps amounts and transaction IDs. Applies to new entries. Payments are confirmed the same way whatever you choose.', 'cray-payments' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Debug log', 'cray-payments' ); ?></th>
						<td><label><input type="checkbox" name="debug" value="1" <?php checked( 1, (int) $s['debug'] ); ?>> <?php esc_html_e( 'Log API requests and responses (secrets are redacted)', 'cray-payments' ); ?></label></td>
					</tr>
				</table>

				<?php submit_button(); ?>
			</form>

			<h2><?php esc_html_e( 'Payment form', 'cray-payments' ); ?></h2>
			<p>
				<?php esc_html_e( 'Put this shortcode on any page:', 'cray-payments' ); ?> <code>[cray_payment_form]</code>
				<?php
				/* translators: %s: link to the Payment form page */
				printf( esc_html__( 'Its amount, currency, design and wording are set on the %s page.', 'cray-payments' ), '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . '-appearance' ) ) . '">' . esc_html__( 'Payment form', 'cray-payments' ) . '</a>' );
				?>
			</p>
		</div>
		<?php
	}

	// ------------------------------------------------------------- appearance

	public static function enqueue( $hook ) {
		if ( false === strpos( (string) $hook, self::SLUG . '-appearance' ) ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_script( 'wp-color-picker' );
	}

	public static function save_appearance() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'cray-payments' ) );
		}
		check_admin_referer( 'cray_payments_save_appearance' );
		$in = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised field by field in apply_form().
		$in = is_array( $in ) ? $in : array();
		// This page posts the whole form: unticked boxes and emptied preset tables are absent.
		$in += array(
			'logo_plate'    => 0,
			'form_switch'   => 0,
			'form_presets'  => array(),
			'form_minimums' => array(),
		);
		self::finish( Cray_Settings_Actions::apply_form( $in ), self::SLUG . '-appearance' );
	}

	/** A token for the preview URL, so only this admin's browser can open it. */
	private static function preview_url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'cray_preview' => wp_create_nonce( 'cray_payments_preview' ) ), $args ), home_url( '/' ) );
	}

	/**
	 * Front-end preview of a payment form with the theme's styles, for the
	 * Appearance page's iframe. Query args override the saved look, so the
	 * preview follows the form before it is saved. Submitting is disabled.
	 */
	public static function render_preview() {
		if ( ! isset( $_GET['cray_preview'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( ! current_user_can( self::CAP ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['cray_preview'] ) ), 'cray_payments_preview' ) ) {
			wp_die( esc_html__( 'This preview link has expired. Reopen the Appearance page.', 'cray-payments' ), '', array( 'response' => 403 ) );
		}
		$atts = array(
			'custom'     => 'yes',
			'currency'   => 'NGN',
			'title'      => '',
			'button'     => '',
		);
		// The Appearance page posts its unsaved values here (texts make them too long for a URL).
		$req = array_merge( wp_unslash( $_GET ), wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification -- verified above.
		// The form's current (unsaved) values replace the saved look entirely, empty ones included.
		$map = array(
			'design'      => 'design',
			'color'       => 'brand_color',
			'panel_color' => 'panel_color',
			'logo'        => 'logo_id',
			'image'       => 'panel_image_id',
			'plate'       => 'logo_plate',
			'headline'    => 'headline',
			'tagline'     => 'tagline',
			'corners'     => 'corners',
			'width'       => 'split_width',
		);
		$in  = Cray_Appearance::saved();
		foreach ( $map as $param => $key ) {
			if ( isset( $req[ $param ] ) && is_scalar( $req[ $param ] ) ) {
				$in[ $key ] = sanitize_textarea_field( (string) $req[ $param ] );
			}
		}
		$in['logo_plate']          = empty( $in['logo_plate'] ) ? 0 : 1;
		Cray_Appearance::$override = Cray_Appearance::sanitize( $in );
		if ( isset( $req['texts'] ) && is_array( $req['texts'] ) ) {
			Cray_Texts::$override = Cray_Texts::sanitize( $req['texts'] )[0];
		}
		if ( isset( $req['form_amount_mode'] ) ) {
			Cray_Form_Config::$override = Cray_Form_Config::sanitize( $req );
		}
		$screen = isset( $req['screen'] ) && is_string( $req['screen'] ) ? sanitize_key( $req['screen'] ) : 'form';

		show_admin_bar( false );
		nocache_headers();
		header( 'X-Robots-Tag: noindex' );
		?>
		<!DOCTYPE html>
		<html <?php language_attributes(); ?>>
		<head>
			<meta charset="<?php bloginfo( 'charset' ); ?>">
			<meta name="viewport" content="width=device-width, initial-scale=1">
			<meta name="robots" content="noindex">
			<?php wp_head(); ?>
			<style>html{margin-top:0!important}body{margin:0}.cray-preview-main{padding:2.5rem 1.25rem 3rem}</style>
		</head>
		<body <?php body_class( 'cray-preview' ); ?>>
			<main class="cray-preview-main wp-block-group is-layout-constrained has-global-padding">
				<?php
				$sample = self::sample_view( $screen );
				if ( $sample ) {
					Cray_Frontend::enqueue();
					$inner = '<div class="cray-pay-status" data-preview="1" data-token="preview" data-initial="' . esc_attr( wp_json_encode( $sample ) ) . '"></div>';
					echo Cray_Appearance::frame( Cray_Appearance::resolve(), $inner, '', array_map( array( 'Cray_Frontend', 'method_title' ), array( 'bank_transfer', 'mobile_money', 'usdt' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
				} else {
					echo Cray_Frontend::shortcode( $atts ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the shortcode escapes its output.
				}
				?>
			</main>
			<script>
				// A preview never starts a payment.
				document.addEventListener( 'submit', function ( e ) { e.preventDefault(); e.stopImmediatePropagation(); }, true );
			</script>
			<?php wp_footer(); ?>
		</body>
		</html>
		<?php
		exit;
	}

	/** Amount and currency: what [cray_payment_form] asks for. */
	private static function amount_section() {
		$form    = Cray_Form_Config::saved();
		$offered = Cray_Settings::offered_currencies();
		$names   = Cray_Currencies::names();
		$fixed   = 'fixed' === $form['form_amount_mode'];
		$codes   = $offered;
		if ( ! in_array( $form['form_currency'], $codes, true ) ) {
			array_unshift( $codes, $form['form_currency'] );
		}
		?>
		<h2><?php esc_html_e( 'Amount and currency', 'cray-payments' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Amount', 'cray-payments' ); ?></th>
				<td>
					<fieldset>
						<legend class="screen-reader-text"><?php esc_html_e( 'Amount', 'cray-payments' ); ?></legend>
						<label style="display:block;margin-bottom:6px"><input type="radio" name="form_amount_mode" value="custom" <?php checked( ! $fixed ); ?>> <?php esc_html_e( 'Payers enter their own amount (donations, tips, top-ups)', 'cray-payments' ); ?></label>
						<label style="display:block"><input type="radio" name="form_amount_mode" value="fixed" <?php checked( $fixed ); ?>> <?php esc_html_e( 'Everyone pays the same fixed amount (tickets, fees, dues)', 'cray-payments' ); ?></label>
					</fieldset>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="cray-form_currency"><?php esc_html_e( 'Currency', 'cray-payments' ); ?></label></th>
				<td>
					<select id="cray-form_currency" name="form_currency">
						<?php foreach ( $codes as $code ) : ?>
							<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $form['form_currency'], $code ); ?>><?php echo esc_html( $code . ' — ' . $names[ $code ] ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'The currency the form opens in. The list is the currencies ticked under Settings → Currencies offered.', 'cray-payments' ); ?></p>
				</td>
			</tr>
			<tr class="cray-if-fixed"<?php echo $fixed ? '' : ' hidden'; ?>>
				<th scope="row"><label for="cray-form_fixed_amount"><?php esc_html_e( 'Fixed amount', 'cray-payments' ); ?></label></th>
				<td><input type="text" inputmode="decimal" id="cray-form_fixed_amount" name="form_fixed_amount" class="small-text" style="width:10em" value="<?php echo esc_attr( $form['form_fixed_amount'] ); ?>">
					<p class="description"><?php esc_html_e( 'In the currency above. Payers cannot change it or the currency.', 'cray-payments' ); ?></p></td>
			</tr>
			<tr class="cray-if-custom"<?php echo $fixed ? ' hidden' : ''; ?>>
				<th scope="row"><?php esc_html_e( 'Other currencies', 'cray-payments' ); ?></th>
				<td><label><input type="checkbox" name="form_switch" value="1" <?php checked( 1, (int) $form['form_switch'] ); ?>> <?php esc_html_e( 'Let payers switch to any currency offered', 'cray-payments' ); ?></label></td>
			</tr>
			<tr class="cray-if-custom"<?php echo $fixed ? ' hidden' : ''; ?>>
				<th scope="row"><?php esc_html_e( 'Suggested amounts and minimums', 'cray-payments' ); ?></th>
				<td>
					<div class="cray-amounts-wrap">
					<table class="widefat striped cray-amounts">
						<thead><tr><th><?php esc_html_e( 'Currency', 'cray-payments' ); ?></th><th colspan="<?php echo (int) Cray_Form_Config::PRESETS; ?>"><?php esc_html_e( 'Suggested amounts', 'cray-payments' ); ?></th><th><?php esc_html_e( 'Minimum', 'cray-payments' ); ?></th></tr></thead>
						<tbody>
							<?php foreach ( $codes as $code ) : ?>
								<tr>
									<th scope="row"><?php echo esc_html( $code ); ?></th>
									<?php
									$presets = isset( $form['form_presets'][ $code ] ) && '' !== $form['form_presets'][ $code ] ? explode( ',', $form['form_presets'][ $code ] ) : array();
									for ( $i = 0; $i < Cray_Form_Config::PRESETS; $i++ ) :
										$preset = isset( $presets[ $i ] ) ? $presets[ $i ] : '';
										?>
										<td><input type="text" inputmode="decimal" name="form_presets[<?php echo esc_attr( $code ); ?>][]" value="<?php echo esc_attr( false !== strpos( $preset, '.' ) ? rtrim( rtrim( $preset, '0' ), '.' ) : $preset ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: 1: number, 2: currency */ __( 'Suggested amount %1$d in %2$s', 'cray-payments' ), $i + 1, $code ) ); ?>"></td>
									<?php endfor; ?>
									<td><input type="text" inputmode="decimal" name="form_minimums[<?php echo esc_attr( $code ); ?>]" value="<?php echo esc_attr( isset( $form['form_minimums'][ $code ] ) ? $form['form_minimums'][ $code ] : '' ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: currency */ __( 'Minimum in %s', 'cray-payments' ), $code ) ); ?>"></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					</div>
					<p class="description"><?php esc_html_e( 'Suggested amounts appear as one-tap buttons, one amount per box (5,000 and 5000 both work). Leave boxes empty for none. Some payment methods have their own minimum on top, e.g. PalmPay 100 NGN.', 'cray-payments' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/** Made-up payment states for previewing the screens a payer sees after submitting. */
	private static function sample_view( $screen ) {
		$base   = array(
			'token'        => 'preview',
			'method'       => 'bank_transfer',
			'amount'       => '5000.00',
			'currency'     => 'NGN',
			'pay_amount'   => '5000.00',
			'pay_currency' => 'NGN',
			'reference'    => 'wp-preview-0001',
			'message'      => '',
			'return_url'   => home_url( '/' ),
			'instructions' => array(),
		);
		$wallet = Cray_Settings::usdt_wallet();
		switch ( $screen ) {
			case 'bank':
				return array_merge( $base, array( 'status' => 'pending', 'instructions' => array( 'type' => 'bank_transfer', 'amount' => '5000.00', 'currency' => 'NGN', 'account_number' => '1000000000', 'bank' => 'Sample Bank', 'account_name' => (string) Cray_Settings::get( 'business_name' ), 'expires_at' => gmdate( 'c', time() + 1800 ) ) ) );
			case 'usdt':
				return array_merge( $base, array( 'status' => 'pending', 'method' => 'usdt', 'amount' => '10.00', 'currency' => 'USD', 'pay_amount' => '10.01', 'pay_currency' => 'USDT', 'instructions' => array( 'type' => 'crypto', 'amount' => '10.01', 'address' => $wallet ? $wallet['address'] : '0x0000000000000000000000000000000000000000', 'network' => $wallet ? $wallet['network_label'] : 'TRON (TRC-20)' ) ) );
			case 'phone':
				return array_merge( $base, array( 'status' => 'pending', 'method' => 'mobile_money', 'amount' => '50.00', 'currency' => 'GHS', 'instructions' => array( 'type' => 'mobile_money_prompt', 'phone' => '233241234567', 'provider' => 'MTN' ) ) );
			case 'return':
				return array_merge( $base, array( 'status' => 'pending', 'method' => 'mobile_money', 'instructions' => array( 'type' => 'redirect', 'redirect_url' => home_url( '/' ) ) ) );
			case 'paid':
				return array_merge( $base, array( 'status' => 'paid' ) );
			case 'failed':
				return array_merge( $base, array( 'status' => 'failed' ) );
		}
		return null;
	}

	private static function design_thumb( $design ) {
		// Small schematic of each layout: brand panel in the panel colour, form lines in grey.
		$thumbs = array(
			'classic'   => '<rect x="34" y="8" width="52" height="64" rx="5" fill="#fff" stroke="#c3c4c7"/><rect x="41" y="16" width="26" height="5" rx="2" fill="#1d2327"/><rect x="41" y="28" width="38" height="3" rx="1.5" fill="#c3c4c7"/><rect x="41" y="36" width="38" height="3" rx="1.5" fill="#c3c4c7"/><rect x="41" y="44" width="38" height="8" rx="2" fill="#dcdcde"/><rect x="41" y="58" width="38" height="7" rx="2" fill="#1d2327"/>',
			'split'     => '<rect x="4" y="8" width="112" height="64" rx="5" fill="#fff" stroke="#c3c4c7"/><path d="M9 8h51v64H9a5 5 0 0 1-5-5V13a5 5 0 0 1 5-5z" fill="var(--thumb-panel)"/><rect x="11" y="15" width="14" height="8" rx="2" fill="#fff"/><rect x="11" y="48" width="36" height="5" rx="2" fill="#fff"/><rect x="11" y="57" width="26" height="3" rx="1.5" fill="#fff" opacity=".7"/><rect x="70" y="22" width="38" height="3" rx="1.5" fill="#c3c4c7"/><rect x="70" y="30" width="38" height="3" rx="1.5" fill="#c3c4c7"/><rect x="70" y="38" width="38" height="8" rx="2" fill="#dcdcde"/><rect x="70" y="52" width="38" height="7" rx="2" fill="#1d2327"/>',
			'spotlight' => '<rect x="28" y="4" width="64" height="72" rx="5" fill="#fff" stroke="#c3c4c7"/><path d="M33 4h54a5 5 0 0 1 5 5v14H28V9a5 5 0 0 1 5-5z" fill="var(--thumb-panel)"/><rect x="50" y="15" width="20" height="16" rx="4" fill="#fff" stroke="#c3c4c7"/><rect x="45" y="36" width="30" height="4" rx="2" fill="#1d2327"/><rect x="36" y="46" width="48" height="3" rx="1.5" fill="#c3c4c7"/><rect x="36" y="53" width="48" height="7" rx="2" fill="#dcdcde"/><rect x="36" y="64" width="48" height="6" rx="2" fill="#1d2327"/>',
		);
		return '<svg viewBox="0 0 120 80" width="120" height="80" aria-hidden="true" focusable="false">' . $thumbs[ $design ] . '</svg>';
	}

	private static function image_field( $name, $id, $label, $help ) {
		$src = $id ? wp_get_attachment_image_url( $id, 'medium' ) : '';
		?>
		<div class="cray-image-field" data-name="<?php echo esc_attr( $name ); ?>">
			<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( (string) $id ); ?>">
			<div class="cray-image-preview"<?php echo $src ? '' : ' hidden'; ?>><img src="<?php echo esc_url( (string) $src ); ?>" alt=""></div>
			<button type="button" class="button cray-image-choose" data-title="<?php echo esc_attr( $label ); ?>"><?php echo $src ? esc_html__( 'Replace', 'cray-payments' ) : esc_html__( 'Choose image', 'cray-payments' ); ?></button>
			<button type="button" class="button-link cray-image-remove"<?php echo $src ? '' : ' hidden'; ?>><?php esc_html_e( 'Remove', 'cray-payments' ); ?></button>
			<p class="description"><?php echo esc_html( $help ); ?></p>
		</div>
		<?php
	}

	public static function render_appearance() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$look   = Cray_Appearance::saved();
		$labels = Cray_Appearance::labels();
		$about  = array(
			'classic'   => __( 'The form on its own card. Fits anywhere, including narrow columns.', 'cray-payments' ),
			'split'     => __( 'Half the block is a brand panel with your logo, headline and the ways to pay; the form sits beside it. Stacks on phones.', 'cray-payments' ),
			'spotlight' => __( 'A brand band across the top with your logo on its edge, then the form. Centred and compact.', 'cray-payments' ),
		);
		?>
		<style>
			.cray-look{display:grid;grid-template-columns:minmax(0,1fr);gap:24px;margin-top:16px}
			@media (min-width:1200px){.cray-look{grid-template-columns:minmax(0,500px) minmax(0,1fr)}.cray-look-preview{position:sticky;top:46px;align-self:start}}
			.cray-look-form .form-table th{width:130px}
			.cray-designs{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;margin:0;padding:0;border:0}
			.cray-design{position:relative;display:grid;gap:6px;padding:10px;border:1px solid #c3c4c7;border-radius:8px;background:#fff;cursor:pointer;--thumb-panel:<?php echo esc_attr( $look['panel_color'] ); ?>}
			.cray-design input{position:absolute;opacity:0}
			.cray-design svg{width:100%;height:auto}
			.cray-design strong{font-size:13px}
			.cray-design:has(input:checked){border-color:#2271b1;box-shadow:0 0 0 1px #2271b1}
			.cray-design:has(input:focus-visible){outline:2px solid #2271b1;outline-offset:2px}
			.cray-design-about{margin:8px 0 0;color:#50575e}
			.cray-image-preview{margin-bottom:8px}
			.cray-image-preview img{display:block;max-width:220px;max-height:90px;padding:6px;border:1px solid #dcdcde;border-radius:4px;background:repeating-conic-gradient(#f0f0f1 0 25%,#fff 0 50%) 50%/14px 14px}
			.cray-image-remove{margin-left:8px!important;color:#b32d2e!important}
			.cray-look-preview{border:1px solid #c3c4c7;border-radius:8px;background:#fff;overflow:hidden}
			.cray-look-preview-bar{display:flex;align-items:center;justify-content:space-between;gap:8px;padding:8px 12px;border-bottom:1px solid #dcdcde;background:#f6f7f7}
			.cray-look-preview-bar .button-group .button.is-active{background:#2271b1;border-color:#2271b1;color:#fff}
			.cray-look-frame-wrap{position:relative;overflow:hidden;height:760px;background:#f0f0f1}
			.cray-look-frame-wrap iframe{position:absolute;top:0;left:0;display:block;width:1280px;height:1000px;border:0;background:#fff;transform-origin:0 0}
			.cray-look-frame-wrap.is-phone iframe{left:50%;width:390px;height:760px;transform:translateX(-50%)!important;border-inline:1px solid #dcdcde}
.cray-embed{max-width:760px;margin:12px 0 0;padding:4px 16px;border:1px solid #c3c4c7;border-left:4px solid #2271b1;border-radius:6px;background:#fff}
			.cray-embed code{font-size:14px;padding:4px 8px}
			.cray-amounts{max-width:100%}
			.cray-amounts td,.cray-amounts th{padding:6px 8px;vertical-align:middle}
			.cray-amounts input{width:100%;min-width:4.5em}
			.cray-look-form{min-width:0}
			.cray-look-form > .form-table{table-layout:fixed;width:100%}
			.cray-amounts-wrap{max-width:100%;overflow-x:auto}
			.cray-texts{margin:0 0 8px;border:1px solid #dcdcde;border-radius:6px;background:#fff}
			.cray-texts summary{padding:10px 12px;cursor:pointer;font-weight:600}
			.cray-texts[open] summary{border-bottom:1px solid #f0f0f1}
			.cray-texts .form-table{margin:0 12px;width:calc(100% - 24px)}
			.cray-texts .form-table th{width:150px;font-weight:400}
			.cray-texts-count{margin-left:6px;padding:1px 7px;border-radius:10px;background:#2271b1;color:#fff;font-size:11px;font-weight:600}
			.cray-look-preview-bar{flex-wrap:wrap}
			.cray-look-preview-bar select{min-height:30px}
		</style>
		<div class="wrap">
			<h1><?php esc_html_e( 'Payment form', 'cray-payments' ); ?></h1>
			<?php self::show_notice(); ?>
			<div class="cray-embed">
				<p><?php esc_html_e( 'Put this shortcode on any page where you want the form:', 'cray-payments' ); ?></p>
				<p><code id="cray-embed-code">[cray_payment_form]</code> <button type="button" class="button button-small" id="cray-embed-copy"><?php esc_html_e( 'Copy', 'cray-payments' ); ?></button></p>
				<p class="description"><?php esc_html_e( 'It has no options. Everything below decides what it asks for and how it looks, on every page that shows it. The preview updates as you change things; nothing goes live until you save.', 'cray-payments' ); ?></p>
			</div>

			<div class="cray-look">
				<form class="cray-look-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="cray-look-form">
					<input type="hidden" name="action" value="cray_payments_save_appearance">
					<?php wp_nonce_field( 'cray_payments_save_appearance' ); ?>

					<?php self::amount_section(); ?>

					<h2><?php esc_html_e( 'Design', 'cray-payments' ); ?></h2>
					<fieldset class="cray-designs">
						<legend class="screen-reader-text"><?php esc_html_e( 'Design', 'cray-payments' ); ?></legend>
						<?php foreach ( $labels as $key => $label ) : ?>
							<label class="cray-design">
								<input type="radio" name="design" value="<?php echo esc_attr( $key ); ?>" data-about="<?php echo esc_attr( $about[ $key ] ); ?>" <?php checked( $look['design'], $key ); ?>>
								<?php echo self::design_thumb( $key ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?>
								<strong><?php echo esc_html( $label ); ?></strong>
							</label>
						<?php endforeach; ?>
					</fieldset>
					<p class="cray-design-about" id="cray-design-about"><?php echo esc_html( $about[ $look['design'] ] ); ?></p>

					<h2><?php esc_html_e( 'Brand', 'cray-payments' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Logo', 'cray-payments' ); ?></th>
							<td>
								<?php self::image_field( 'logo_id', (int) $look['logo_id'], __( 'Choose a logo', 'cray-payments' ), __( 'PNG or SVG with a transparent background works best. Without one, the first letter of your business name is shown.', 'cray-payments' ) ); ?>
								<label><input type="checkbox" name="logo_plate" value="1" <?php checked( 1, (int) $look['logo_plate'] ); ?>> <?php esc_html_e( 'Put the logo on a white plate (keeps a dark logo visible on a dark panel)', 'cray-payments' ); ?></label>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="cray-brand_color"><?php esc_html_e( 'Brand colour', 'cray-payments' ); ?></label></th>
							<td>
								<input type="text" id="cray-brand_color" name="brand_color" class="cray-color" value="<?php echo esc_attr( $look['brand_color'] ); ?>" data-default-color="">
								<p class="description"><?php esc_html_e( 'The Pay button, selected options and links. Leave empty for the original navy and green. Text on the button switches between black and white to stay readable.', 'cray-payments' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="cray-panel_color"><?php esc_html_e( 'Panel colour', 'cray-payments' ); ?></label></th>
							<td>
								<input type="text" id="cray-panel_color" name="panel_color" class="cray-color" value="<?php echo esc_attr( $look['panel_color'] ); ?>" data-default-color="<?php echo esc_attr( Cray_Appearance::DEFAULT_PANEL ); ?>">
								<p class="description"><?php esc_html_e( 'Background of the brand panel (Split screen) and band (Spotlight).', 'cray-payments' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Panel image', 'cray-payments' ); ?></th>
							<td><?php self::image_field( 'panel_image_id', (int) $look['panel_image_id'], __( 'Choose a panel image', 'cray-payments' ), __( 'Optional photo behind the panel. It is tinted with the panel colour so the text stays readable.', 'cray-payments' ) ); ?></td>
						</tr>
						<tr>
							<th scope="row"><label for="cray-headline"><?php esc_html_e( 'Headline', 'cray-payments' ); ?></label></th>
							<td><input type="text" id="cray-headline" name="headline" class="regular-text" value="<?php echo esc_attr( $look['headline'] ); ?>" placeholder="<?php echo esc_attr( (string) Cray_Settings::get( 'business_name' ) ); ?>">
								<p class="description"><?php esc_html_e( 'Shown in the panel. Empty uses your business name.', 'cray-payments' ); ?></p></td>
						</tr>
						<tr>
							<th scope="row"><label for="cray-tagline"><?php esc_html_e( 'Tagline', 'cray-payments' ); ?></label></th>
							<td><textarea id="cray-tagline" name="tagline" rows="3" class="large-text"><?php echo esc_textarea( $look['tagline'] ); ?></textarea>
								<p class="description"><?php esc_html_e( 'A sentence or two under the headline, e.g. what the money is for.', 'cray-payments' ); ?></p></td>
						</tr>
						<tr>
							<th scope="row"><label for="cray-corners"><?php esc_html_e( 'Corners', 'cray-payments' ); ?></label></th>
							<td>
								<select id="cray-corners" name="corners">
									<option value="square" <?php selected( $look['corners'], 'square' ); ?>><?php esc_html_e( 'Square', 'cray-payments' ); ?></option>
									<option value="soft" <?php selected( $look['corners'], 'soft' ); ?>><?php esc_html_e( 'Soft (default)', 'cray-payments' ); ?></option>
									<option value="round" <?php selected( $look['corners'], 'round' ); ?>><?php esc_html_e( 'Round', 'cray-payments' ); ?></option>
								</select>
							</td>
						</tr>
						<tr class="cray-only-split">
							<th scope="row"><label for="cray-split_width"><?php esc_html_e( 'Split width', 'cray-payments' ); ?></label></th>
							<td>
								<select id="cray-split_width" name="split_width">
									<option value="wide" <?php selected( $look['split_width'], 'wide' ); ?>><?php esc_html_e( 'Wide (theme wide width)', 'cray-payments' ); ?></option>
									<option value="full" <?php selected( $look['split_width'], 'full' ); ?>><?php esc_html_e( 'Full screen width', 'cray-payments' ); ?></option>
									<option value="content" <?php selected( $look['split_width'], 'content' ); ?>><?php esc_html_e( 'Content column', 'cray-payments' ); ?></option>
								</select>
								<p class="description"><?php esc_html_e( 'Wide and full need a theme that supports wide alignments (all block themes do). In a narrow space the two halves stack.', 'cray-payments' ); ?></p>
							</td>
						</tr>
					</table>

					<h2><?php esc_html_e( 'Text', 'cray-payments' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Change any wording the payer sees. Leave a box empty to use the default shown in grey. Opening the after-submit groups switches the preview to those screens.', 'cray-payments' ); ?></p>
					<?php
					$custom  = Cray_Settings::get( 'texts' );
					$custom  = is_array( $custom ) ? $custom : array();
					$screens = array( 'status' => 'bank', 'small' => 'bank' );
					foreach ( Cray_Texts::groups() as $group_key => $group ) :
						$changed = count( array_intersect_key( $custom, $group['fields'] ) );
						?>
						<details class="cray-texts" data-screen="<?php echo esc_attr( isset( $screens[ $group_key ] ) ? $screens[ $group_key ] : 'form' ); ?>">
							<summary>
								<?php echo esc_html( $group['title'] ); ?>
								<?php if ( $changed ) : ?>
									<span class="cray-texts-count">
										<?php
										/* translators: %d: number of changed texts */
										echo esc_html( sprintf( _n( '%d changed', '%d changed', $changed, 'cray-payments' ), $changed ) );
										?>
									</span>
								<?php endif; ?>
							</summary>
							<table class="form-table" role="presentation">
								<?php foreach ( $group['fields'] as $key => $field ) : ?>
									<?php
									$value = isset( $custom[ $key ] ) ? $custom[ $key ] : '';
									$long  = strlen( $field[1] ) > 60 || 'formDescription' === $key;
									?>
									<tr>
										<th scope="row"><label for="cray-text-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $field[0] ); ?></label></th>
										<td>
											<?php if ( $long ) : ?>
												<textarea id="cray-text-<?php echo esc_attr( $key ); ?>" name="texts[<?php echo esc_attr( $key ); ?>]" rows="2" class="large-text" placeholder="<?php echo esc_attr( $field[1] ); ?>"><?php echo esc_textarea( $value ); ?></textarea>
											<?php else : ?>
												<input type="text" id="cray-text-<?php echo esc_attr( $key ); ?>" name="texts[<?php echo esc_attr( $key ); ?>]" class="regular-text" value="<?php echo esc_attr( $value ); ?>" placeholder="<?php echo esc_attr( $field[1] ); ?>">
											<?php endif; ?>
											<?php if ( ! empty( $field[2] ) ) : ?>
												<p class="description"><?php echo esc_html( $field[2] ); ?></p>
											<?php endif; ?>
										</td>
									</tr>
								<?php endforeach; ?>
							</table>
						</details>
					<?php endforeach; ?>

					<?php submit_button( __( 'Save payment form', 'cray-payments' ) ); ?>
				</form>

				<div class="cray-look-preview">
					<div class="cray-look-preview-bar">
						<strong><?php esc_html_e( 'Preview', 'cray-payments' ); ?></strong>
						<label class="screen-reader-text" for="cray-look-screen"><?php esc_html_e( 'Screen', 'cray-payments' ); ?></label>
						<select id="cray-look-screen">
							<option value="form"><?php esc_html_e( 'Payment form', 'cray-payments' ); ?></option>
							<option value="bank"><?php esc_html_e( 'Bank transfer details', 'cray-payments' ); ?></option>
							<option value="usdt"><?php esc_html_e( 'USDT address', 'cray-payments' ); ?></option>
							<option value="phone"><?php esc_html_e( 'Approve on phone', 'cray-payments' ); ?></option>
							<option value="return"><?php esc_html_e( 'Back from a payment page', 'cray-payments' ); ?></option>
							<option value="paid"><?php esc_html_e( 'Payment received', 'cray-payments' ); ?></option>
							<option value="failed"><?php esc_html_e( 'Payment not completed', 'cray-payments' ); ?></option>
						</select>
						<span class="button-group" role="group" aria-label="<?php esc_attr_e( 'Preview size', 'cray-payments' ); ?>">
							<button type="button" class="button is-active" data-size="desktop" aria-pressed="true"><?php esc_html_e( 'Desktop', 'cray-payments' ); ?></button>
							<button type="button" class="button" data-size="phone" aria-pressed="false"><?php esc_html_e( 'Phone', 'cray-payments' ); ?></button>
						</span>
					</div>
					<div class="cray-look-frame-wrap" id="cray-look-frame-wrap">
						<iframe id="cray-look-frame" name="cray-look-frame" title="<?php esc_attr_e( 'Payment form preview', 'cray-payments' ); ?>" src="<?php echo esc_url( self::preview_url() ); ?>"></iframe>
					</div>
				</div>
			</div>
		</div>
		<script>
		// The colour picker and media library load in the footer, after this script.
		window.addEventListener( 'load', function () { ( function ( $ ) {
			var form = document.getElementById( 'cray-look-form' );
			var frame = document.getElementById( 'cray-look-frame' );
			var base = <?php echo wp_json_encode( self::preview_url() ); ?>;
			var timer;

			function values() {
				var fd = new FormData( form );
				return {
					design: fd.get( 'design' ) || 'classic',
					color: fd.get( 'brand_color' ) || '',
					panel_color: fd.get( 'panel_color' ) || '',
					logo: fd.get( 'logo_id' ) || '',
					image: fd.get( 'panel_image_id' ) || '',
					plate: fd.get( 'logo_plate' ) ? '1' : '0',
					headline: fd.get( 'headline' ) || '',
					tagline: fd.get( 'tagline' ) || '',
					corners: fd.get( 'corners' ) || 'soft',
					width: fd.get( 'split_width' ) || 'wide'
				};
			}
			function refresh() {
				clearTimeout( timer );
				timer = setTimeout( function () {
					var v = values();
					v.screen = document.getElementById( 'cray-look-screen' ).value;
					// POST into the iframe: the texts make the values too long for a URL.
					var post = document.createElement( 'form' );
					post.method = 'post';
					post.action = base;
					post.target = 'cray-look-frame';
					post.hidden = true;
					function add( name, value ) {
						var i = document.createElement( 'input' );
						i.type = 'hidden';
						i.name = name;
						i.value = value;
						post.appendChild( i );
					}
					Object.keys( v ).forEach( function ( k ) { add( k, v[ k ] ); } );
					form.querySelectorAll( '[name^="texts["], [name^="form_"]' ).forEach( function ( f ) {
						if ( ( f.type === 'radio' || f.type === 'checkbox' ) && ! f.checked ) {
							return;
						}
						add( f.name, f.value );
					} );
					var fixed = ( form.querySelector( '[name="form_amount_mode"]:checked' ) || {} ).value === 'fixed';
					form.querySelectorAll( '.cray-if-fixed' ).forEach( function ( r ) { r.hidden = ! fixed; } );
					form.querySelectorAll( '.cray-if-custom' ).forEach( function ( r ) { r.hidden = fixed; } );
					document.body.appendChild( post );
					post.submit();
					post.remove();
					document.querySelectorAll( '.cray-only-split' ).forEach( function ( r ) { r.hidden = v.design !== 'split'; } );
					var picked = form.querySelector( 'input[name="design"]:checked' );
					document.getElementById( 'cray-design-about' ).textContent = picked ? picked.getAttribute( 'data-about' ) : '';
					document.querySelectorAll( '.cray-design' ).forEach( function ( d ) { d.style.setProperty( '--thumb-panel', v.panel_color || '<?php echo esc_js( Cray_Appearance::DEFAULT_PANEL ); ?>' ); } );
				}, 350 );
			}
			form.addEventListener( 'input', refresh );
			document.getElementById( 'cray-embed-copy' ).addEventListener( 'click', function () {
				var b = this;
				navigator.clipboard.writeText( '[cray_payment_form]' ).then( function () {
					b.textContent = <?php echo wp_json_encode( __( 'Copied', 'cray-payments' ) ); ?>;
					setTimeout( function () { b.textContent = <?php echo wp_json_encode( __( 'Copy', 'cray-payments' ) ); ?>; }, 1500 );
				} );
			} );
			document.getElementById( 'cray-look-screen' ).addEventListener( 'change', refresh );
			// Opening a group of after-submit texts shows that screen in the preview.
			form.querySelectorAll( 'details.cray-texts' ).forEach( function ( d ) {
				d.addEventListener( 'toggle', function () {
					var pick = document.getElementById( 'cray-look-screen' );
					if ( d.open && d.getAttribute( 'data-screen' ) !== 'form' && pick.value === 'form' ) {
						pick.value = d.getAttribute( 'data-screen' );
						refresh();
					}
				} );
			} );
			form.addEventListener( 'change', refresh );

			$( '.cray-color' ).wpColorPicker( { change: refresh, clear: refresh } );

			document.querySelectorAll( '.cray-image-field' ).forEach( function ( field ) {
				var input = field.querySelector( 'input[type="hidden"]' );
				var preview = field.querySelector( '.cray-image-preview' );
				var choose = field.querySelector( '.cray-image-choose' );
				var remove = field.querySelector( '.cray-image-remove' );
				var media;
				choose.addEventListener( 'click', function () {
					if ( ! media ) {
						media = wp.media( { title: choose.getAttribute( 'data-title' ), library: { type: 'image' }, multiple: false } );
						media.on( 'select', function () {
							var a = media.state().get( 'selection' ).first().toJSON();
							input.value = a.id;
							preview.querySelector( 'img' ).src = ( a.sizes && a.sizes.medium ? a.sizes.medium.url : a.url );
							preview.hidden = false;
							remove.hidden = false;
							choose.textContent = <?php echo wp_json_encode( __( 'Replace', 'cray-payments' ) ); ?>;
							refresh();
						} );
					}
					media.open();
				} );
				remove.addEventListener( 'click', function () {
					input.value = '';
					preview.hidden = true;
					remove.hidden = true;
					choose.textContent = <?php echo wp_json_encode( __( 'Choose image', 'cray-payments' ) ); ?>;
					refresh();
				} );
			} );

			// Desktop: render the page at 1280px and scale it to the column, so wide layouts show as they really are.
			var wrap = document.getElementById( 'cray-look-frame-wrap' );
			function fit() {
				if ( wrap.classList.contains( 'is-phone' ) ) {
					wrap.style.height = '760px';
					return;
				}
				var k = Math.min( 1, wrap.clientWidth / 1280 );
				frame.style.transform = 'scale(' + k + ')';
				wrap.style.height = Math.round( 1000 * k ) + 'px';
			}
			window.addEventListener( 'resize', fit );
			fit();

			document.querySelectorAll( '.cray-look-preview-bar [data-size]' ).forEach( function ( b ) {
				b.addEventListener( 'click', function () {
					document.querySelectorAll( '.cray-look-preview-bar [data-size]' ).forEach( function ( o ) {
						o.classList.toggle( 'is-active', o === b );
						o.setAttribute( 'aria-pressed', o === b ? 'true' : 'false' );
					} );
					wrap.classList.toggle( 'is-phone', b.getAttribute( 'data-size' ) === 'phone' );
					fit();
				} );
			} );

			refresh();
		}( jQuery ) ); } );
		</script>
		<?php
	}

	public static function render_transactions() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$page   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$result = Cray_Transactions::query_list(
			array(
				'page'     => $page,
				'per_page' => 25,
				'status'   => $status,
				'search'   => $search,
			)
		);
		$labels = Cray_Currencies::method_labels();
		$pages  = (int) ceil( $result['total'] / 25 );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Cray transactions', 'cray-payments' ); ?></h1>
			<?php self::show_notice(); ?>
			<form method="get">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG . '-transactions' ); ?>">
				<select name="status">
					<option value=""><?php esc_html_e( 'All statuses', 'cray-payments' ); ?></option>
					<?php foreach ( array( 'pending', 'paid', 'failed', 'expired', 'review', 'cancelled' ) as $st ) : ?>
						<option value="<?php echo esc_attr( $st ); ?>" <?php selected( $status, $st ); ?>><?php echo esc_html( ucfirst( $st ) ); ?></option>
					<?php endforeach; ?>
				</select>
				<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Reference, email, account…', 'cray-payments' ); ?>">
				<?php submit_button( __( 'Filter', 'cray-payments' ), '', '', false ); ?>
			</form>
			<table class="widefat striped" style="margin-top:1em">
				<thead><tr>
					<th><?php esc_html_e( 'Date', 'cray-payments' ); ?></th>
					<th><?php esc_html_e( 'Reference', 'cray-payments' ); ?></th>
					<th><?php esc_html_e( 'Customer', 'cray-payments' ); ?></th>
					<th><?php esc_html_e( 'Method', 'cray-payments' ); ?></th>
					<th><?php esc_html_e( 'Amount', 'cray-payments' ); ?></th>
					<th><?php esc_html_e( 'Status', 'cray-payments' ); ?></th>
					<th><?php esc_html_e( 'Environment', 'cray-payments' ); ?></th>
					<th><?php esc_html_e( 'Source', 'cray-payments' ); ?></th>
					<th></th>
				</tr></thead>
				<tbody>
				<?php if ( empty( $result['items'] ) ) : ?>
					<tr><td colspan="9"><?php esc_html_e( 'No transactions yet.', 'cray-payments' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $result['items'] as $txn ) : ?>
					<tr>
						<td><?php echo esc_html( get_date_from_gmt( $txn['created_at'], 'Y-m-d H:i' ) ); ?></td>
						<td><code><?php echo esc_html( $txn['reference'] ); ?></code><?php echo $txn['provider_reference'] ? '<br><small>' . esc_html( $txn['provider_reference'] ) . '</small>' : ''; ?></td>
						<td><?php echo esc_html( $txn['customer_name'] ); ?><br><small><?php echo esc_html( $txn['customer_email'] ); ?></small></td>
						<td><?php echo esc_html( isset( $labels[ $txn['method'] ] ) ? $labels[ $txn['method'] ] : $txn['method'] ); ?><?php echo $txn['provider'] ? '<br><small>' . esc_html( $txn['provider'] ) . '</small>' : ''; ?></td>
						<td><?php echo esc_html( $txn['currency'] . ' ' . $txn['amount'] ); ?><?php echo 'USDT' === $txn['pay_currency'] ? '<br><small>' . esc_html( $txn['pay_amount'] . ' USDT' ) . '</small>' : ''; ?></td>
						<td><strong><?php echo esc_html( ucfirst( $txn['status'] ) ); ?></strong><?php echo $txn['status_note'] ? '<br><small>' . esc_html( $txn['status_note'] ) . '</small>' : ''; ?></td>
						<td><?php echo esc_html( self::env_label( $txn['environment'] ) ); ?></td>
						<td>
							<?php
							if ( $txn['order_id'] && function_exists( 'wc_get_order' ) ) {
								$order = wc_get_order( $txn['order_id'] );
								echo $order ? '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a>' : '#' . (int) $txn['order_id'];
							} else {
								echo esc_html( 'usdt_deposit' === $txn['source'] ? __( 'USDT deposit', 'cray-payments' ) : $txn['source'] );
							}
							?>
						</td>
						<td>
							<?php if ( 'paid' !== $txn['status'] && 'usdt_deposit' !== $txn['source'] ) : ?><a class="button button-small" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=cray_payments_recheck&id=' . $txn['id'] ), 'cray_payments_recheck_' . $txn['id'] ) ); ?>"><?php esc_html_e( 'Check status', 'cray-payments' ); ?></a><?php endif; ?>
							<?php if ( Cray_Payment_Service::can_link_deposit( $txn ) ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:6px" onsubmit="return confirm('<?php echo esc_js( sprintf( /* translators: 1: amount, 2: account number */ __( 'Only do this if your Cray dashboard shows this transaction paid %1$s into account %2$s. Continue?', 'cray-payments' ), $txn['currency'] . ' ' . $txn['amount'], $txn['pay_to'] ) ); ?>');">
									<input type="hidden" name="action" value="cray_payments_deposit">
									<input type="hidden" name="id" value="<?php echo (int) $txn['id']; ?>">
									<?php wp_nonce_field( 'cray_payments_deposit_' . $txn['id'], '_wpnonce', true ); ?>
									<input type="text" name="transaction_id" required maxlength="100" autocomplete="off" style="width:150px" placeholder="<?php esc_attr_e( 'Cray transaction ID', 'cray-payments' ); ?>" aria-label="<?php esc_attr_e( 'Cray transaction ID', 'cray-payments' ); ?>">
									<button class="button button-small"><?php esc_html_e( 'Confirm payment', 'cray-payments' ); ?></button>
								</form>
							<?php endif; ?>
							<?php if ( 'usdt' === $txn['method'] && in_array( $txn['status'], array( 'pending', 'review', 'expired' ), true ) ) : ?>
								<a class="button button-small" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=cray_payments_mark_received&id=' . $txn['id'] ), 'cray_payments_mark_received_' . $txn['id'] ) ); ?>" onclick="return confirm('<?php echo esc_js( __( 'Only do this after confirming the USDT arrived (amount and address) in your Cray dashboard. Mark as received?', 'cray-payments' ) ); ?>');"><?php esc_html_e( 'Mark as received', 'cray-payments' ); ?></a>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php if ( $pages > 1 ) : ?>
				<p>
				<?php
				echo wp_kses_post(
					paginate_links(
						array(
							'base'    => add_query_arg( 'paged', '%#%' ),
							'format'  => '',
							'current' => $page,
							'total'   => $pages,
						)
					)
				);
				?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}
}
