<?php
/**
 * Front end: the [cray_payment_form] shortcode, the payment status screen, and
 * the method picker shared with the WooCommerce gateway.
 *
 * Shortcode attributes:
 *   amount="5000"            fixed amount (ignored when custom="yes")
 *   currency="NGN"           the currency the form opens in
 *   currencies="NGN,USD"     currencies the payer may switch between (custom="yes" only);
 *                            "all" or empty = every currency ticked in settings
 *   custom="yes"             let the payer type the amount (e.g. donations)
 *   min="100"                minimum in the opening currency
 *   presets="1000,5000"      quick-pick amounts in the opening currency
 *   presets_usd="10,25,50"   quick-pick amounts for another currency (any code)
 *   min_usd="5"              minimum for another currency (any code)
 *   methods="card,mobile_money"  limit the methods offered
 *   description="Donation"   narration shown to the payer and sent to Cray
 *   title="Support us"       heading above the form
 *   button="Donate"          submit button label
 *
 * @package CrayPayments
 */

defined( 'ABSPATH' ) || exit;

class Cray_Frontend {

	public static function init() {
		add_shortcode( 'cray_payment_form', array( __CLASS__, 'shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
	}

	public static function register_assets() {
		wp_register_style( 'cray-payments', CRAY_PAYMENTS_URL . 'assets/css/cray-payments.css', array(), CRAY_PAYMENTS_VERSION );
		wp_register_script( 'cray-qr', CRAY_PAYMENTS_URL . 'assets/js/cray-qr.js', array(), CRAY_PAYMENTS_VERSION, true );
		wp_register_script( 'cray-payments', CRAY_PAYMENTS_URL . 'assets/js/cray-payments.js', array( 'cray-qr' ), CRAY_PAYMENTS_VERSION, true );
		wp_localize_script( 'cray-payments', 'CrayPayments', self::script_data() );
	}

	public static function enqueue() {
		if ( ! wp_script_is( 'cray-payments', 'registered' ) ) {
			self::register_assets();
		}
		wp_enqueue_style( 'cray-payments' );
		wp_enqueue_script( 'cray-payments' );
	}

	public static function script_data() {
		$success_page = (int) Cray_Settings::get( 'success_page_id' );
		$wallet       = Cray_Settings::usdt_wallet();
		$names        = Cray_Currencies::names();
		$symbols      = Cray_Currencies::symbols();
		$currencies   = array();
		foreach ( Cray_Currencies::SUPPORTED as $code ) {
			$currencies[ $code ] = array(
				'name'     => $names[ $code ],
				'symbol'   => $symbols[ $code ],
				'decimals' => Cray_Currencies::decimals( $code ),
			);
		}
		return array(
			'restUrl'    => esc_url_raw( rest_url( 'cray-payments/v1/' ) ),
			'nonce'      => wp_create_nonce( 'wp_rest' ),
			'successUrl' => $success_page ? get_permalink( $success_page ) : '',
			'currencies' => $currencies,
			'usdtRates'  => Cray_Settings::usdt_rates(),
			'wallet'     => $wallet ? array(
				'address' => $wallet['address'],
				'network' => $wallet['network_label'],
			) : null,
			'momo'       => array(
				'providers'    => Cray_Currencies::momo_providers(),
				'xofCountries' => Cray_Currencies::momo_xof_countries(),
			),
			'i18n'       => Cray_Texts::js(),
		);
	}

	private static function admin_notice( $text ) {
		return current_user_can( 'manage_options' ) ? '<p class="cray-pay-error">' . esc_html( $text ) . '</p>' : '';
	}

	private static function parse_amounts( $list, $currency ) {
		$out = array();
		foreach ( array_filter( array_map( 'trim', explode( ',', (string) $list ) ) ) as $value ) {
			if ( is_numeric( $value ) && (float) $value > 0 ) {
				$out[] = Cray_Currencies::normalize_amount( $value, $currency );
			}
		}
		return $out;
	}

	/**
	 * [cray_payment_form] — takes no attributes. Amount, currency, methods,
	 * design and every word come from the plugin settings (Cray Payments →
	 * Payment form and Settings), so every form on the site is the same.
	 */
	public static function shortcode( $atts = array() ) {
		unset( $atts ); // Deliberately ignored: the settings decide everything.

		self::enqueue();
		$look = Cray_Appearance::resolve();
		$form = Cray_Form_Config::saved();

		// Returning from Cray (card / redirect wallets): show the status screen.
		if ( isset( $_GET['cray_txn'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$txn = Cray_Transactions::get_by_token( sanitize_text_field( wp_unslash( $_GET['cray_txn'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( $txn ) {
				return self::status_markup( $txn, $look );
			}
		}

		if ( ! Cray_Settings::is_configured() ) {
			return self::admin_notice( __( 'Cray Payments: add the API key for the active environment in the plugin settings.', 'cray-payments' ) );
		}

		$atts = array(
			'title'       => Cray_Texts::get( 'formTitle' ),
			'description' => Cray_Texts::get( 'formDescription' ),
			'button'      => Cray_Texts::get( 'button' ),
		);
		$default = $form['form_currency'];
		$custom  = 'fixed' !== $form['form_amount_mode'];
		$amount  = $custom ? '' : (string) $form['form_fixed_amount'];
		$allowed = array(); // Methods come from Settings → Payment methods.
		if ( ! $custom && (float) $amount <= 0 ) {
			return self::admin_notice( __( 'Cray Payments: set the fixed amount under Cray Payments → Payment form, or let payers enter their own amount.', 'cray-payments' ) );
		}

		// A fixed amount belongs to one currency: switching would change its value.
		$codes = ( $custom && $form['form_switch'] ) ? Cray_Settings::offered_currencies() : array( $default );
		if ( ! in_array( $default, $codes, true ) ) {
			array_unshift( $codes, $default );
		}

		$currencies = array();
		foreach ( Cray_Currencies::SUPPORTED as $code ) {
			if ( ! in_array( $code, $codes, true ) ) {
				continue;
			}
			$methods = Cray_Currencies::methods_for( $code );
			if ( empty( $methods ) ) {
				continue;
			}
			$min                 = isset( $form['form_minimums'][ $code ] ) ? $form['form_minimums'][ $code ] : '';
			$currencies[ $code ] = array(
				'methods' => $methods,
				'presets' => self::parse_amounts( isset( $form['form_presets'][ $code ] ) ? $form['form_presets'][ $code ] : '', $code ),
				'min'     => is_numeric( $min ) ? (float) $min : 0,
			);
		}
		if ( empty( $currencies ) ) {
			return self::admin_notice( __( 'Cray Payments: no payment method works for the form\'s currencies. Check Payment methods and Currencies offered in the settings.', 'cray-payments' ) );
		}
		if ( ! isset( $currencies[ $default ] ) ) {
			if ( ! $custom ) {
				return self::admin_notice( __( 'Cray Payments: no payment method works for the fixed amount\'s currency.', 'cray-payments' ) );
			}
			$default = key( $currencies );
		}

		$signed = Cray_Rest::sign_config(
			array(
				'amount'      => $amount,
				'currency'    => $default,
				'currencies'  => array_keys( $currencies ),
				'mins'        => wp_list_pluck( $currencies, 'min' ),
				'custom'      => $custom ? 1 : 0,
				'methods'     => $allowed,
				'description' => sanitize_text_field( $atts['description'] ),
			)
		);

		$all_methods = array();
		foreach ( $currencies as $row ) {
			$all_methods = array_merge( $all_methods, $row['methods'] );
		}
		$all_methods = array_values( array_intersect( array_keys( Cray_Currencies::method_labels() ), $all_methods ) );

		$names   = Cray_Currencies::names();
		$symbols = Cray_Currencies::symbols();
		$id      = 'cray-pay-' . wp_generate_password( 6, false, false );
		$form    = array(
			'currencies' => $currencies,
			'default'    => $default,
			'custom'     => $custom,
			'amount'     => $amount,
			'button'     => $atts['button'],
		);

		ob_start();
		?>
			<form class="cray-pay-form" novalidate data-form="<?php echo esc_attr( wp_json_encode( $form ) ); ?>">
				<?php if ( '' !== $atts['title'] || '' !== $atts['description'] ) : ?>
					<div class="cray-pay-head">
						<?php if ( '' !== $atts['title'] ) : ?>
							<h3 class="cray-pay-title"><?php echo esc_html( $atts['title'] ); ?></h3>
						<?php endif; ?>
						<?php if ( '' !== $atts['description'] ) : ?>
							<p class="cray-pay-desc"><?php echo esc_html( $atts['description'] ); ?></p>
						<?php endif; ?>
					</div>
				<?php endif; ?>
				<input type="hidden" name="config" value="<?php echo esc_attr( $signed['config'] ); ?>">
				<input type="hidden" name="sig" value="<?php echo esc_attr( $signed['sig'] ); ?>">

				<div class="cray-pay-amount-field">
					<label class="cray-pay-label" for="<?php echo esc_attr( $id ); ?>-amount"><?php echo esc_html( Cray_Texts::get( 'amountLabel' ) ); ?></label>
					<div class="cray-pay-amount-box<?php echo $custom ? '' : ' is-fixed'; ?>">
						<span class="cray-pay-symbol" aria-hidden="true"><?php echo esc_html( $symbols[ $default ] ); ?></span>
						<?php if ( $custom ) : ?>
							<input type="text" inputmode="decimal" autocomplete="off" id="<?php echo esc_attr( $id ); ?>-amount" name="amount" class="cray-pay-amount-input" placeholder="0" required aria-describedby="<?php echo esc_attr( $id ); ?>-amount-hint">
						<?php else : ?>
							<output id="<?php echo esc_attr( $id ); ?>-amount" class="cray-pay-amount-fixed"><?php echo esc_html( number_format_i18n( (float) $amount, Cray_Currencies::decimals( $default ) ) ); ?></output>
						<?php endif; ?>
						<?php if ( count( $currencies ) > 1 ) : ?>
							<span class="cray-pay-currency-wrap">
								<label class="cray-pay-sr" for="<?php echo esc_attr( $id ); ?>-currency"><?php esc_html_e( 'Currency', 'cray-payments' ); ?></label>
								<select id="<?php echo esc_attr( $id ); ?>-currency" name="currency" class="cray-pay-currency">
									<?php foreach ( $currencies as $code => $row ) : ?>
										<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $code, $default ); ?>><?php echo esc_html( $code ); ?></option>
									<?php endforeach; ?>
								</select>
								<svg class="cray-pay-caret" viewBox="0 0 12 12" width="12" height="12" aria-hidden="true"><path d="M2.5 4.5 6 8l3.5-3.5" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
							</span>
						<?php else : ?>
							<input type="hidden" name="currency" value="<?php echo esc_attr( $default ); ?>">
							<span class="cray-pay-currency-static"><?php echo esc_html( $default ); ?></span>
						<?php endif; ?>
					</div>
					<p class="cray-pay-currency-name" aria-live="polite"><?php echo esc_html( $names[ $default ] ); ?></p>
					<div class="cray-pay-presets" role="group" aria-label="<?php esc_attr_e( 'Suggested amounts', 'cray-payments' ); ?>"></div>
					<p class="cray-pay-hint" id="<?php echo esc_attr( $id ); ?>-amount-hint"></p>
				</div>

				<div class="cray-pay-grid">
					<div class="cray-pay-field">
						<label class="cray-pay-label" for="<?php echo esc_attr( $id ); ?>-name"><?php echo esc_html( Cray_Texts::get( 'nameLabel' ) ); ?></label>
						<input type="text" id="<?php echo esc_attr( $id ); ?>-name" name="name" autocomplete="name" required>
					</div>
					<div class="cray-pay-field">
						<label class="cray-pay-label" for="<?php echo esc_attr( $id ); ?>-email"><?php echo esc_html( Cray_Texts::get( 'emailLabel' ) ); ?></label>
						<input type="email" id="<?php echo esc_attr( $id ); ?>-email" name="email" autocomplete="email" required>
					</div>
				</div>

				<?php self::method_fields( $default, $all_methods, $id, $currencies[ $default ]['methods'] ); ?>

				<div class="cray-pay-message" role="alert" aria-live="polite"></div>
				<button type="submit" class="cray-pay-submit"><?php echo esc_html( $atts['button'] ); ?></button>
				<p class="cray-pay-secure">
					<svg viewBox="0 0 16 16" width="13" height="13" aria-hidden="true"><path fill="currentColor" d="M8 1a3.5 3.5 0 0 0-3.5 3.5V6H4a1 1 0 0 0-1 1v7a1 1 0 0 0 1 1h8a1 1 0 0 0 1-1V7a1 1 0 0 0-1-1h-.5V4.5A3.5 3.5 0 0 0 8 1Zm-2 5V4.5a2 2 0 1 1 4 0V6H6Z"/></svg>
					<?php echo esc_html( Cray_Texts::get( 'secureNote' ) ); ?>
				</p>
			</form>
			<div class="cray-pay-status" hidden></div>
		<?php
		$method_labels = array_map( array( __CLASS__, 'method_title' ), $all_methods );
		return Cray_Appearance::frame( $look, ob_get_clean(), $id, array_values( $method_labels ) );
	}

	/** Small line icons for the method tiles. */
	private static function icon( $method ) {
		$paths = array(
			'card'          => '<rect x="2.5" y="5" width="19" height="14" rx="2.5"/><path d="M2.5 9.5h19M6 15h4"/>',
			'bank_transfer' => '<path d="M3 9.5 12 4l9 5.5M5 10v7M9.5 10v7M14.5 10v7M19 10v7M3 20h18"/>',
			'mobile_money'  => '<rect x="6.5" y="2.5" width="11" height="19" rx="2.5"/><path d="M10.5 18.5h3"/>',
			'eft'           => '<path d="M3 9.5 12 4l9 5.5M5 10v7M19 10v7M3 20h18"/><path d="m9 14 2 2 4-4"/>',
			'usdt'          => '<circle cx="12" cy="12" r="9"/><path d="M8 8h8M12 8v9M8.5 11.2c1 .5 2.2.8 3.5.8s2.5-.3 3.5-.8"/>',
		);
		return '<svg class="cray-pay-method-icon" viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ( isset( $paths[ $method ] ) ? $paths[ $method ] : '' ) . '</svg>';
	}

	/** Tile title for a method, from the editable texts. */
	public static function method_title( $method ) {
		$keys = array(
			'card'          => 'methodCard',
			'bank_transfer' => 'methodBank',
			'mobile_money'  => 'methodMomo',
			'eft'           => 'methodEft',
			'usdt'          => 'methodUsdt',
		);
		return isset( $keys[ $method ] ) ? Cray_Texts::get( $keys[ $method ] ) : $method;
	}

	private static function method_hint( $method ) {
		switch ( $method ) {
			case 'card':
				return Cray_Texts::get( 'hintCard' );
			case 'bank_transfer':
				return Cray_Texts::get( 'hintBank' );
			case 'mobile_money':
				return Cray_Texts::get( 'hintMomo' );
			case 'eft':
				return Cray_Texts::get( 'hintEft' );
			case 'usdt':
				return Cray_Settings::usdt_network_label();
		}
		return '';
	}

	/**
	 * Method tiles plus the mobile money and USDT panels. Field names are shared
	 * with the WooCommerce gateway: cray_method, cray_momo_country,
	 * cray_momo_provider, cray_phone.
	 *
	 * @param string        $currency  Currency the fields open in.
	 * @param string[]      $methods   Every method that may be shown.
	 * @param string        $id_prefix Unique id prefix.
	 * @param string[]|null $visible   Methods shown for $currency (default: all of $methods).
	 */
	public static function method_fields( $currency, array $methods, $id_prefix, $visible = null ) {
		$labels    = Cray_Currencies::method_labels();
		$visible   = null === $visible ? $methods : $visible;
		$countries = Cray_Currencies::momo_countries_for( 'XOF' );
		$providers = 'XOF' === $currency ? array() : Cray_Currencies::momo_providers_for( $currency, 'XAF' === $currency ? 'cameroon' : '' );
		$wallet    = Cray_Settings::usdt_wallet();
		$first     = true;
		?>
		<fieldset class="cray-pay-methods" data-currency="<?php echo esc_attr( $currency ); ?>">
			<legend class="cray-pay-label"><?php echo esc_html( Cray_Texts::get( 'payWith' ) ); ?></legend>
			<div class="cray-pay-tiles">
				<?php foreach ( $methods as $method ) : ?>
					<?php
					$shown = in_array( $method, $visible, true );
					$check = $shown && $first;
					if ( $check ) {
						$first = false;
					}
					?>
					<label class="cray-pay-method" data-method="<?php echo esc_attr( $method ); ?>" <?php echo $shown ? '' : 'hidden'; ?>>
						<input type="radio" name="cray_method" value="<?php echo esc_attr( $method ); ?>" <?php checked( $check ); ?> <?php disabled( ! $shown ); ?>>
						<?php echo self::icon( $method ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?>
						<span class="cray-pay-method-text">
							<span class="cray-pay-method-label"><?php echo esc_html( self::method_title( $method ) ); ?></span>
							<span class="cray-pay-method-hint"><?php echo esc_html( self::method_hint( $method ) ); ?></span>
						</span>
					</label>
				<?php endforeach; ?>
			</div>
		</fieldset>

		<?php if ( in_array( 'mobile_money', $methods, true ) ) : ?>
			<div class="cray-pay-extra" data-for="mobile_money" hidden>
				<div class="cray-pay-field cray-pay-country-field" <?php echo 'XOF' === $currency ? '' : 'hidden'; ?>>
					<label class="cray-pay-label" for="<?php echo esc_attr( $id_prefix ); ?>-country"><?php echo esc_html( Cray_Texts::get( 'countryLabel' ) ); ?></label>
					<select id="<?php echo esc_attr( $id_prefix ); ?>-country" name="cray_momo_country" class="cray-pay-country" <?php disabled( 'XOF' !== $currency ); ?>>
						<option value=""><?php echo esc_html( Cray_Texts::get( 'chooseCountry' ) ); ?></option>
						<?php foreach ( $countries as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<?php if ( 'XAF' === $currency ) : ?>
					<input type="hidden" name="cray_momo_country" value="cameroon" class="cray-pay-country-fixed">
				<?php endif; ?>
				<div class="cray-pay-grid">
					<div class="cray-pay-field">
						<label class="cray-pay-label" for="<?php echo esc_attr( $id_prefix ); ?>-provider"><?php echo esc_html( Cray_Texts::get( 'providerLabel' ) ); ?></label>
						<select id="<?php echo esc_attr( $id_prefix ); ?>-provider" name="cray_momo_provider" class="cray-pay-provider">
							<option value=""><?php echo esc_html( Cray_Texts::get( 'selectProvider' ) ); ?></option>
							<?php foreach ( $providers as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
					<div class="cray-pay-field">
						<label class="cray-pay-label" for="<?php echo esc_attr( $id_prefix ); ?>-phone"><?php echo esc_html( Cray_Texts::get( 'phoneLabel' ) ); ?></label>
						<input type="tel" id="<?php echo esc_attr( $id_prefix ); ?>-phone" name="cray_phone" autocomplete="tel" inputmode="tel" placeholder="233201234567" aria-describedby="<?php echo esc_attr( $id_prefix ); ?>-phone-hint">
					</div>
				</div>
				<p class="cray-pay-hint" id="<?php echo esc_attr( $id_prefix ); ?>-phone-hint"><?php echo esc_html( Cray_Texts::get( 'phoneHint' ) ); ?></p>
			</div>
		<?php endif; ?>

		<?php if ( in_array( 'usdt', $methods, true ) && $wallet ) : ?>
			<div class="cray-pay-extra cray-pay-usdt" data-for="usdt" hidden>
				<div class="cray-pay-qr" data-qr="<?php echo esc_attr( $wallet['address'] ); ?>"></div>
				<div class="cray-pay-usdt-body">
					<p class="cray-pay-label"><?php echo esc_html( Cray_Texts::get( 'usdtAddressLabel' ) ); ?> <span class="cray-pay-chip"><?php echo esc_html( $wallet['network_label'] ); ?></span></p>
					<p class="cray-pay-address"><code><?php echo esc_html( $wallet['address'] ); ?></code></p>
					<button type="button" class="cray-pay-copy" data-copy="<?php echo esc_attr( $wallet['address'] ); ?>"><?php echo esc_html( Cray_Texts::get( 'copyAddress' ) ); ?></button>
					<p class="cray-pay-hint cray-pay-usdt-estimate"></p>
					<p class="cray-pay-warn">
						<?php
						/* translators: %s: blockchain network */
						echo esc_html( sprintf( Cray_Texts::get( 'cryptoWarning' ), $wallet['network_label'] ) );
						?>
					</p>
				</div>
			</div>
		<?php endif; ?>
		<?php
	}

	/** Status screen for an attempt (returning from Cray, or WooCommerce thank-you page). */
	public static function status_markup( array $txn, $look = null ) {
		self::enqueue();
		if ( null === $look ) {
			// WooCommerce and other callers: brand colours, but always the plain card.
			$look           = Cray_Appearance::resolve();
			$look['design'] = 'classic';
		}
		$inner = '<div class="cray-pay-status" data-token="' . esc_attr( $txn['public_token'] ) . '" data-initial="' . esc_attr( wp_json_encode( Cray_Payment_Service::public_view( $txn ) ) ) . '"></div>';
		return Cray_Appearance::frame( $look, $inner );
	}
}
