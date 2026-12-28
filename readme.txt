=== Cray Payments ===
Requires at least: 6.2
Requires PHP: 7.4
Stable tag: 1.6.4
License: GPLv2 or later

Accept card, bank transfer (virtual account), mobile money, Instant EFT and USDT payments through the Cray Finance API (v1), in every currency Cray supports: NGN, USD, GBP, EUR, CAD, GHS, KES, ZAR, ZMW, XOF, XAF, MZN and USDT.

== Description ==

Works two ways:

* Standalone: put [cray_payment_form] on any page (donations, invoices, tickets). No WooCommerce needed.
* WooCommerce: enable "Cray" under WooCommerce → Settings → Payments. Works with the classic checkout and the Checkout block.

Methods and the currencies they appear for:

* Card: Cray Hosted Checkout, so card numbers never touch this site. Currencies set in "Card currencies" (default: all fiat; remove any your Cray account is not enabled for).
* Bank transfer: a one-time NGN virtual account per payment (Bloc or PalmPay), with countdown.
* Mobile money: NGN (OPay, PalmPay), GHS, KES, ZMW, XOF (Senegal, Côte d'Ivoire, Benin, Togo, Mali, Burkina Faso), XAF (Cameroon), MZN.
* Instant EFT: ZAR only. The payer approves the payment in their own South African bank on a page Cray provides (Ozow), then returns to the site. Off by default: Cray must enable EFT Collections for your account first, and Cray staging does not offer it yet.
* USDT: one permanent deposit address per environment, requested by the admin (Settings → "Request permanent USDT address") on TRC-20, BEP-20 or ERC-20. Payers see it with a QR code as soon as they pick USDT. Each payment is given a unique USDT amount (a few cents above the price) so a deposit can be matched to it; deposits are credited from a signed webhook after the plugin checks them with Cray, and anything that cannot be matched exactly is held for review ("Mark as received" in Transactions). Offered for USDT itself and for currencies with a USDT rate.

Mobile money uses POST /api/v2/momo/initiate, which is the path the Cray v1 documentation gives.
Instant EFT uses POST /api/v2/eft/initiate and GET /api/v2/eft/requery/{customer_reference} on the same v1 base URL.

How payments are confirmed: a payment is marked paid only after the plugin asks Cray for the
transaction status and the amount and currency match. Webhooks, the customer's return from Cray
and the status screen only trigger that check. A background job re-checks pending payments every
five minutes.

Bank transfers need the webhook: Cray looks a deposit up by its own ID, not by the plugin's reference,
and the signed collection.virtualaccount.successful webhook is what ties that ID to the account that was
paid. Without it, confirm a transfer by entering its Cray transaction ID on the payment.

== Setup ==

Step-by-step instructions: README.md, or https://github.com/ogheneyoma-cray/cray-payments#readme

1. Cray dashboard → Settings → Developer:
   * create an API key with the `collection` scope;
   * there is no separate webhook secret: Cray signs every webhook with this same Secret Key
     (`hash` = base64 HMAC-SHA256 of the `data` object), so the API key also verifies webhooks;
   * only if Test connection reports SIGNATURE_REQUIRED: register a request-signing key (below) and note its key ID.
2. Generate the signing key pair on your computer:
   openssl ecparam -name prime256v1 -genkey -noout -out cray-signing-key.pem
   openssl ec -in cray-signing-key.pem -pubout -out cray-signing-key.pub.pem
   Upload the .pub.pem, then confirm the challenge:
   printf '%s' "CHALLENGE" | openssl dgst -sha256 -sign cray-signing-key.pem | base64 | tr -d '\n'
3. WordPress → Cray Payments → Settings. There are two connections, each with its own URL and keys:
   - Sandbox (staging): https://dev-gateman.v3.connectramp.com/api with your staging key.
   - Live: https://pay.connectramp.com/api with your live key.
   Choose which one takes payments with the Live mode switch at the top (off = Test). Use
   "Test connection" and "Load subaccounts" on each. Every payment records its environment and is always checked
   against that environment, so switching never mixes sandbox and live payments.
4. Cray dashboard → Your Business → Webhook: set the URL shown on the settings page (HTTPS only).

wp-config.php constants (override the settings page). Use SANDBOX or LIVE:

  define( 'CRAY_PAYMENTS_LIVE_API_KEY', '...' );
  define( 'CRAY_PAYMENTS_LIVE_WEBHOOK_KEY', '...' );  // optional: previous Secret Key during a rotation
  define( 'CRAY_PAYMENTS_LIVE_SIGNING_KEY', "-----BEGIN EC PRIVATE KEY-----\n...\n-----END EC PRIVATE KEY-----" );
  define( 'CRAY_PAYMENTS_LIVE_SIGNING_KEY_ID', '...' );
  define( 'CRAY_PAYMENTS_LIVE_SUBACCOUNT_TOKEN', '...' );
  define( 'CRAY_PAYMENTS_SANDBOX_API_KEY', '...' );   // and so on

== Shortcode ==

[cray_payment_form]

That is all: the shortcode has no options. Every page that shows it gets the same form, set up under
Cray Payments → Payment form (amount, currency, design, wording) and Settings (keys, payment methods,
currencies offered). Attributes typed into the shortcode are ignored.

== Payment form ==

Cray Payments → Payment form: what the form asks for and how it looks, with a live desktop/phone
preview of the form and of every screen after submitting.

* Amount: payers enter their own (with optional suggested amounts and a minimum per currency, and
  optionally switching to any offered currency), or everyone pays one fixed amount in one currency.

* Classic: the form on its own card (the default).
* Split screen: a brand panel (logo, headline, tagline, ways to pay) beside the form. Wide or full
  width in themes that support wide alignments; the halves stack in narrow spaces and on phones.
* Spotlight: a brand band across the top with the logo on its edge, then the form, centred.

Brand colour (button, selected options, links; button text switches between dark and white to stay
readable), panel colour, optional panel image, logo (optionally on a white plate), headline, tagline,
corner style. WooCommerce checkout uses the colours and keeps its own layout.

Text: every word the payer sees (form labels, title and description, button wording, payment
option names and hints, mobile money and USDT fields, and every screen after submitting) can be
changed under Payment form → Text. Empty boxes use the default (translatable) wording. Texts with %s
must keep it exactly once: it is replaced by an amount, phone number or network.

== Key storage ==

Every Cray key the plugin saves (API Secret Key, previous key, signing key and its ID, subaccount token, and the fetched subaccount list) is stored encrypted with libsodium. The encryption key is never stored in the database: it comes from CRAY_PAYMENTS_ENCRYPTION_KEY in wp-config.php if you define one, otherwise from AUTH_KEY and SECURE_AUTH_KEY.

* Recommended: add define( 'CRAY_PAYMENTS_ENCRYPTION_KEY', '<a long random string>' ); to wp-config.php before entering keys. Then changing the WordPress security keys does not affect the Cray keys.
* If the encryption key changes (new WordPress security keys, or the database copied to another site), the saved Cray keys can no longer be read. Payments switch off and wp-admin asks you to enter the keys again; nothing is sent to Cray with a wrong key.
* Keys saved by older versions are encrypted automatically the first time the plugin reads them.
* Keys defined as constants in wp-config.php (CRAY_PAYMENTS_LIVE_API_KEY and friends) never touch the database and need no encryption.

Payer details (name, email, phone) in the transactions table are not encrypted, so they stay searchable on the dashboard.

== Payments dashboard ==

Administrators open /payments-dashboard/ on the site (the address is set in Cray Payments → Settings; "Dashboard ↗" in the admin menu links to it). Anyone else is sent to log in; logged-in users without the manage_options capability get a 403.

* Money received for any date range, one figure per currency. Currencies are never converted or added together.
* Received per day for the chosen currency, with a table view, and a breakdown by payment method.
* Counts of paid, waiting, needs-attention and failed attempts across all currencies.
* Every payment, with search and filters, a details view, "Check with Cray", for bank transfers "Confirm payment" with a Cray transaction ID and, for USDT, "Mark as received".
* CSV download of whatever the filters show.
* Logs: every webhook received (event, signature check, result, contents) and plugin activity, kept for up to 30 days.

"Received" means what arrived on the pay side: a USD price paid in USDT counts as USDT, cents included. Days follow the site's time zone. Test and Live data are kept apart.

The dashboard also has everything in wp-admin's Cray Payments screens, so it can be run without opening WordPress admin:

* Settings: Live mode, API keys (saved encrypted, never sent back to the browser), Test connection, loading and picking the card subaccount, the USDT address, payment methods, currencies, card currencies, fees, the success page, the dashboard address and debug logging.
* Payment form: amount mode and suggested amounts, design, colours, logo and panel images (uploaded or picked from the media library), and every text, with a live desktop and phone preview of each screen.
* Saving changes only what was edited; every other setting keeps its value. A bar shows unsaved changes, and leaving the screen asks first.
* Appearance: System, Light or Dark, and a colour scheme (the site's brand colour, a preset, or any colour). The choice is saved per administrator. Colours are darkened or lightened where needed so text stays readable.

== Updates ==

Sites get Cray Payments updates in Dashboard → Updates and on the Plugins screen, like any other plugin, from the GitHub releases of https://github.com/ogheneyoma-cray/cray-payments (through the Plugin Update Checker library, MIT).

To release a version:

1. Raise "Version:" in cray-payments.php (and CRAY_PAYMENTS_VERSION and "Stable tag").
2. Commit and push.
3. Publish a GitHub release whose tag is that version, e.g. v1.6.1. The release notes appear in the plugin's "View details".

A GitHub Action then builds cray-payments.zip and attaches it to the release; it stops if the tag and the version differ. Sites notice the release within 12 hours, or straight away with "Check for updates" under the plugin's name on the Plugins screen. To build the zip by hand: bin/build-zip.sh.

To turn updates off on a site: define( 'CRAY_PAYMENTS_DISABLE_UPDATES', true ); in wp-config.php.

== USDT amounts ==

Every USDT attempt asks for the converted amount plus a few extra cents (never zero), picked at random from the lowest 20 cent offsets still free. An amount stays reserved for two days, even after its attempt expires, so a late transfer is never credited to someone else. The exact amount is what ties a deposit to the payer.

== Developer hooks ==

do_action( 'cray_payments_transaction_paid', $txn );
do_action( 'cray_payments_transaction_failed', $txn, $reason );
do_action( 'cray_payments_transaction_review', $txn, $problem );  // money arrived but amount/currency did not match

== Not included ==

* Refunds from WordPress (use the Cray dashboard).
* USD virtual accounts (permanent and KYC-gated, so not per-payment).
* Direct card API (/initiate + /charge): it requires card numbers to pass through this site (PCI DSS SAQ D).
