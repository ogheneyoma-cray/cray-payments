<?php
/**
 * Every piece of wording the payer sees, editable on the Appearance page.
 * An empty value means "use the default" (which is translatable).
 * Strings with %s keep exactly that many %s: a custom text that drops or adds
 * one is not saved, so amounts, phone numbers and networks always appear.
 *
 * @package CrayPayments
 */

defined( 'ABSPATH' ) || exit;

class Cray_Texts {

	/** Set by the admin preview: unsaved texts standing in for the saved ones. */
	public static $override = null;

	/**
	 * Groups of editable texts: group => [ title, fields => key => [ label, default, note ] ].
	 * Keys double as the JavaScript i18n keys.
	 */
	public static function groups() {
		$note = function ( $what ) {
			/* translators: %s: what the placeholder is replaced with, e.g. "the phone number" */
			return sprintf( __( 'Keep %%s in the text: it is replaced by %s.', 'cray-payments' ), $what );
		};
		return array(
			'form'    => array(
				'title'  => __( 'Form', 'cray-payments' ),
				'fields' => array(
					'formTitle'       => array( __( 'Title', 'cray-payments' ), '', __( 'Above the amount. Leave empty for no title.', 'cray-payments' ) ),
					'formDescription' => array( __( 'Description', 'cray-payments' ), '', __( 'Under the title, and sent to Cray as the payment narration.', 'cray-payments' ) ),
					'amountLabel'     => array( __( 'Amount label', 'cray-payments' ), __( 'Amount', 'cray-payments' ) ),
					'nameLabel'       => array( __( 'Name label', 'cray-payments' ), __( 'Full name', 'cray-payments' ) ),
					'emailLabel'      => array( __( 'Email label', 'cray-payments' ), __( 'Email', 'cray-payments' ) ),
					'payWith'         => array( __( 'Payment options heading', 'cray-payments' ), __( 'Pay with', 'cray-payments' ) ),
					'button'          => array( __( 'Pay button', 'cray-payments' ), __( 'Pay', 'cray-payments' ), __( 'The amount is added after it, e.g. "Donate ₦5,000".', 'cray-payments' ) ),
					'transferButton'  => array( __( 'Button for bank transfer', 'cray-payments' ), __( 'Get account details', 'cray-payments' ) ),
					'usdtButton'      => array( __( 'Button for USDT', 'cray-payments' ), __( 'Get the USDT amount', 'cray-payments' ) ),
					'processing'      => array( __( 'Button while starting', 'cray-payments' ), __( 'Starting your payment…', 'cray-payments' ) ),
					'redirecting'     => array( __( 'Button while leaving', 'cray-payments' ), __( 'Opening the payment page…', 'cray-payments' ) ),
					'secureNote'      => array( __( 'Note under the button', 'cray-payments' ), __( 'Processed by Cray. Card details never touch this site.', 'cray-payments' ) ),
				),
			),
			'methods' => array(
				'title'  => __( 'Payment options', 'cray-payments' ),
				'fields' => array(
					'methodCard' => array( __( 'Card', 'cray-payments' ), __( 'Card', 'cray-payments' ) ),
					'hintCard'   => array( __( 'Card, small text', 'cray-payments' ), __( 'Debit or credit card', 'cray-payments' ) ),
					'methodBank' => array( __( 'Bank transfer', 'cray-payments' ), __( 'Bank transfer', 'cray-payments' ) ),
					'hintBank'   => array( __( 'Bank transfer, small text', 'cray-payments' ), __( 'One-time account, 30 minutes', 'cray-payments' ) ),
					'methodMomo' => array( __( 'Mobile money', 'cray-payments' ), __( 'Mobile money', 'cray-payments' ) ),
					'hintMomo'   => array( __( 'Mobile money, small text', 'cray-payments' ), __( 'Pay from your mobile wallet', 'cray-payments' ) ),
					'methodEft'  => array( __( 'Instant EFT (South Africa)', 'cray-payments' ), __( 'Instant EFT', 'cray-payments' ) ),
					'hintEft'    => array( __( 'Instant EFT, small text', 'cray-payments' ), __( 'Pay from your South African bank', 'cray-payments' ) ),
					'methodUsdt' => array( __( 'USDT', 'cray-payments' ), 'USDT', __( 'Its small text is always the network, so payers never send on the wrong one.', 'cray-payments' ) ),
				),
			),
			'fields'  => array(
				'title'  => __( 'Mobile money and USDT details', 'cray-payments' ),
				'fields' => array(
					'countryLabel'     => array( __( 'Country label', 'cray-payments' ), __( 'Country', 'cray-payments' ) ),
					'chooseCountry'    => array( __( 'Country placeholder', 'cray-payments' ), __( 'Choose your country', 'cray-payments' ) ),
					'providerLabel'    => array( __( 'Provider label', 'cray-payments' ), __( 'Provider', 'cray-payments' ) ),
					'selectProvider'   => array( __( 'Provider placeholder', 'cray-payments' ), __( 'Choose your provider', 'cray-payments' ) ),
					'phoneLabel'       => array( __( 'Phone label', 'cray-payments' ), __( 'Wallet phone number', 'cray-payments' ) ),
					'phoneHint'        => array( __( 'Phone hint', 'cray-payments' ), __( 'Include the country code, digits only.', 'cray-payments' ) ),
					'usdtAddressLabel' => array( __( 'USDT address heading', 'cray-payments' ), __( 'Our USDT address', 'cray-payments' ) ),
					/* translators: %s: estimated amount in USDT */
					'usdtEstimate'     => array( __( 'USDT estimate', 'cray-payments' ), __( 'About %s, plus a few cents that mark this payment as yours. You get the exact amount on the next step.', 'cray-payments' ), $note( __( 'the estimated USDT amount', 'cray-payments' ) ) ),
					/* translators: %s: blockchain network */
					'cryptoWarning'    => array( __( 'USDT network warning', 'cray-payments' ), __( 'Send only USDT on %s. Any other token or network is lost.', 'cray-payments' ), $note( __( 'the network name', 'cray-payments' ) ) ),
					'copyAddress'      => array( __( 'Copy address button', 'cray-payments' ), __( 'Copy address', 'cray-payments' ) ),
				),
			),
			'status'  => array(
				'title'  => __( 'After the payer submits', 'cray-payments' ),
				'fields' => array(
					'transferTitle' => array( __( 'Bank transfer: title', 'cray-payments' ), __( 'Transfer to this account', 'cray-payments' ) ),
					'transferBody'  => array( __( 'Bank transfer: text', 'cray-payments' ), __( 'Send the exact amount in one transfer from any Nigerian bank app.', 'cray-payments' ) ),
					'expiresIn'     => array( __( 'Bank transfer: countdown label', 'cray-payments' ), __( 'Account closes in', 'cray-payments' ) ),
					'closed'        => array( __( 'Bank transfer: account closed', 'cray-payments' ), __( 'This account has closed. Start again to get a new one.', 'cray-payments' ) ),
					'cryptoTitle'   => array( __( 'USDT: title', 'cray-payments' ), __( 'Send USDT to this address', 'cray-payments' ) ),
					/* translators: %s: amount in USDT */
					'cryptoBody'    => array( __( 'USDT: text', 'cray-payments' ), __( 'Send exactly %s, to the cent. That exact amount is how we know the payment is yours.', 'cray-payments' ), $note( __( 'the exact USDT amount', 'cray-payments' ) ) ),
					'momoTitle'     => array( __( 'Phone prompt: title', 'cray-payments' ), __( 'Approve on your phone', 'cray-payments' ) ),
					/* translators: %s: phone number */
					'momoBody'      => array( __( 'Phone prompt: text', 'cray-payments' ), __( 'We sent a payment request to %s. Enter your PIN on the prompt to approve it.', 'cray-payments' ), $note( __( 'the phone number', 'cray-payments' ) ) ),
					'confirmTitle'  => array( __( 'Back from a payment page: title', 'cray-payments' ), __( 'Confirming your payment', 'cray-payments' ) ),
					'confirmBody'   => array( __( 'Back from a payment page: text', 'cray-payments' ), __( 'If you have finished on the provider\'s page, there is nothing else to do.', 'cray-payments' ) ),
					'notPaidYet'    => array( __( 'Back from a payment page: link', 'cray-payments' ), __( 'Not paid yet? Open the payment page', 'cray-payments' ) ),
					'waiting'       => array( __( 'Waiting line', 'cray-payments' ), __( 'Waiting for your payment. This page updates by itself.', 'cray-payments' ) ),
					'paidTitle'     => array( __( 'Paid: title', 'cray-payments' ), __( 'Payment received', 'cray-payments' ) ),
					'paidBody'      => array( __( 'Paid: text', 'cray-payments' ), __( 'Thank you. Keep the reference below for your records.', 'cray-payments' ) ),
					'failedTitle'   => array( __( 'Failed: title', 'cray-payments' ), __( 'Payment not completed', 'cray-payments' ) ),
					'expiredTitle'  => array( __( 'Expired: title', 'cray-payments' ), __( 'This payment expired', 'cray-payments' ) ),
					'expiredBody'   => array( __( 'Expired: text', 'cray-payments' ), __( 'No money arrived before the time ran out. Nothing was charged.', 'cray-payments' ) ),
					'reviewTitle'   => array( __( 'Being checked: title', 'cray-payments' ), __( 'Payment received, being checked', 'cray-payments' ) ),
					'reviewBody'    => array( __( 'Being checked: text', 'cray-payments' ), __( 'Your money arrived but needs a quick manual check. We will contact you by email.', 'cray-payments' ) ),
					'tryAgain'      => array( __( 'Start again button', 'cray-payments' ), __( 'Start again', 'cray-payments' ) ),
				),
			),
			'small'   => array(
				'title'  => __( 'Labels and messages', 'cray-payments' ),
				'fields' => array(
					'amount'        => array( __( 'Amount (on slips)', 'cray-payments' ), __( 'Amount', 'cray-payments' ) ),
					'bank'          => array( __( 'Bank', 'cray-payments' ), __( 'Bank', 'cray-payments' ) ),
					'accountNumber' => array( __( 'Account number', 'cray-payments' ), __( 'Account number', 'cray-payments' ) ),
					'accountName'   => array( __( 'Account name', 'cray-payments' ), __( 'Account name', 'cray-payments' ) ),
					'provider'      => array( __( 'Wallet', 'cray-payments' ), __( 'Wallet', 'cray-payments' ) ),
					'network'       => array( __( 'Network', 'cray-payments' ), __( 'Network', 'cray-payments' ) ),
					'address'       => array( __( 'Address', 'cray-payments' ), __( 'Address', 'cray-payments' ) ),
					'reference'     => array( __( 'Reference', 'cray-payments' ), __( 'Reference', 'cray-payments' ) ),
					'copy'          => array( __( 'Copy button', 'cray-payments' ), __( 'Copy', 'cray-payments' ) ),
					'copied'        => array( __( 'After copying', 'cray-payments' ), __( 'Copied', 'cray-payments' ) ),
					'openPayment'   => array( __( 'Open payment page', 'cray-payments' ), __( 'Open payment page', 'cray-payments' ) ),
					'enterAmount'   => array( __( 'No amount entered', 'cray-payments' ), __( 'Enter an amount.', 'cray-payments' ) ),
					/* translators: %s: minimum amount */
					'minimum'       => array( __( 'Below the minimum', 'cray-payments' ), __( 'The minimum is %s.', 'cray-payments' ), $note( __( 'the minimum amount', 'cray-payments' ) ) ),
					'genericError'  => array( __( 'Could not start', 'cray-payments' ), __( 'The payment could not start. Check your details and try again.', 'cray-payments' ) ),
				),
			),
		);
	}

	/** key => default. */
	public static function defaults() {
		$out = array();
		foreach ( self::groups() as $group ) {
			foreach ( $group['fields'] as $key => $field ) {
				$out[ $key ] = $field[1];
			}
		}
		return $out;
	}

	/** Saved custom texts (only the ones that differ from the default). */
	public static function custom() {
		if ( is_array( self::$override ) ) {
			return self::$override;
		}
		$saved = Cray_Settings::get( 'texts' );
		return is_array( $saved ) ? $saved : array();
	}

	public static function get( $key ) {
		$custom = self::custom();
		if ( isset( $custom[ $key ] ) && '' !== trim( (string) $custom[ $key ] ) ) {
			return (string) $custom[ $key ];
		}
		$defaults = self::defaults();
		return isset( $defaults[ $key ] ) ? $defaults[ $key ] : '';
	}

	/** Everything the browser script needs. */
	public static function js() {
		$out = array();
		foreach ( array_keys( self::defaults() ) as $key ) {
			$out[ $key ] = self::get( $key );
		}
		return $out;
	}

	/**
	 * Clean posted texts. Returns [ clean, rejected-labels ]: empty or default
	 * values are dropped (so later default changes and translations apply), and
	 * texts that lose or add a %s are rejected.
	 */
	public static function sanitize( $in ) {
		$in       = is_array( $in ) ? $in : array();
		$clean    = array();
		$rejected = array();
		foreach ( self::groups() as $group ) {
			foreach ( $group['fields'] as $key => $field ) {
				if ( ! isset( $in[ $key ] ) ) {
					continue;
				}
				$value = trim( sanitize_textarea_field( (string) $in[ $key ] ) );
				if ( '' === $value || $value === $field[1] ) {
					continue;
				}
				$slots = substr_count( $field[1], '%s' );
				// Texts with a %s go through sprintf, so any other % would break them.
				if ( substr_count( $value, '%s' ) !== $slots || ( $slots && preg_match( '/%(?!s)/', $value ) ) ) {
					$rejected[] = $field[0];
					continue;
				}
				$clean[ $key ] = $value;
			}
		}
		return array( $clean, $rejected );
	}
}
