# Cray Payments for WordPress

Accept payments on a WordPress site through [Cray Finance](https://docs.crayfi.com): cards, bank transfer, mobile money, Instant EFT and USDT, in every currency Cray supports.

| Method | Currencies | How the payer pays |
|---|---|---|
| Card | NGN, USD, GBP, EUR, CAD, GHS, KES, ZAR, ZMW, XOF, XAF, MZN (the ones your Cray account allows) | On Cray's secure checkout page. Card numbers never touch your site. |
| Bank transfer | NGN | Into a one-time account number made for that payment, with a countdown. |
| Mobile money | NGN, GHS, KES, ZMW, XOF, XAF, MZN | Approves the payment on their phone. |
| Instant EFT | ZAR | Approves the payment in their own South African bank, on a secure bank page, then comes back to your site. Cray must turn EFT on for your account first. |
| USDT | USDT, and any currency you give a USDT rate | Sends USDT to your wallet address, shown with a QR code. |

You can use it on its own, with a payment form on any page (donations, invoices, tickets, fees), or as a payment method in WooCommerce. WooCommerce is optional.

---

## Contents

1. [Before you start](#1-before-you-start)
2. [Install the plugin](#2-install-the-plugin)
3. [Protect your keys (recommended)](#3-protect-your-keys-recommended)
4. [Connect your Cray Test account](#4-connect-your-cray-test-account)
5. [Choose payment methods and currencies](#5-choose-payment-methods-and-currencies)
6. [Set up the webhook](#6-set-up-the-webhook)
7. [Design the payment form](#7-design-the-payment-form)
8. [Put the form on a page](#8-put-the-form-on-a-page)
9. [Make a test payment](#9-make-a-test-payment)
10. [Go live](#10-go-live)
11. [Use it with WooCommerce (optional)](#11-use-it-with-woocommerce-optional)
12. [Follow your payments on the dashboard](#12-follow-your-payments-on-the-dashboard)
13. [How payments are confirmed](#13-how-payments-are-confirmed)
14. [Updates](#14-updates)
15. [Troubleshooting](#15-troubleshooting)
16. [Advanced: settings in wp-config.php](#16-advanced-settings-in-wp-configphp)
17. [For maintainers: releasing a version](#17-for-maintainers-releasing-a-version)

---

## 1. Before you start

You need:

- **WordPress 6.2 or newer** and **PHP 7.4 or newer**. Your host's control panel shows both, as does WordPress under **Tools → Site Health → Info**.
- **HTTPS on your site** (the address starts with `https://`). Cray only sends payment notifications (webhooks) to HTTPS addresses. Without HTTPS, card and mobile money payments are still confirmed, more slowly, but bank transfers and USDT payments have to be confirmed by hand. See [step 6](#6-set-up-the-webhook).
- **A Cray Finance business account** with access to the Cray dashboard. Cray gives you two environments:
  - **Staging (Test):** practice payments. No real money moves. Use this first.
  - **Production (Live):** real payments.
- **Permission to install plugins** on the site (an Administrator account).

---

## 2. Install the plugin

1. Open the [latest release](https://github.com/ogheneyoma-cray/cray-payments/releases/latest) on GitHub.
2. Under **Assets**, download **`cray-payments.zip`**. Use this file, not "Source code (zip)": the source zip has a different folder name, so WordPress would not recognise it as the same plugin when it updates.
3. In WordPress, go to **Plugins → Add New Plugin → Upload Plugin**.
4. Click **Choose File**, select `cray-payments.zip`, then click **Install Now**.
5. Click **Activate Plugin**.

A new **Cray Payments** menu appears in the WordPress admin sidebar, with these pages:

- **Settings:** your Cray connection, payment methods and currencies.
- **Payment form:** what the form asks for and how it looks.
- **Transactions:** every payment attempt.
- **Dashboard ↗:** opens the payments dashboard on the front of your site.

From now on, new versions appear in **Dashboard → Updates** like any other plugin. See [Updates](#14-updates).

---

## 3. Protect your keys (recommended)

The plugin stores your Cray keys **encrypted** in the database. By default the encryption key comes from WordPress's own security keys in `wp-config.php`. If those keys are ever changed (some security plugins and hosts do this), the plugin can no longer read your Cray keys. Payments switch off until you enter the keys again.

To avoid that, give the plugin its own encryption key **before** you enter any Cray keys:

1. Open `wp-config.php` in the root folder of your WordPress site. Use your host's file manager or SFTP. If you're not sure how, ask your host.
2. Find the line `/* That's all, stop editing! Happy publishing. */`.
3. Just **above** that line, add:
   ```php
   define( 'CRAY_PAYMENTS_ENCRYPTION_KEY', 'paste-a-long-random-string-here' );
   ```
   Use a long random string of at least 40 characters, such as one line from https://api.wordpress.org/secret-key/1.1/salt/ (copy only the part between the quotes).
4. Save the file.
5. Keep a copy of this string somewhere safe. If you move the site to a new server, copy the same line into the new `wp-config.php`.

If you add the line *after* entering keys, enter the keys once more so they are saved with the new encryption key.

The **General** tab of the settings shows which encryption key is in use.

---

## 4. Connect your Cray Test account

Start with Test so you can try everything without real money.

### 4.1 Get your API key from Cray

1. Sign in to the **Cray staging dashboard**.
2. Go to **Settings → Developer**.
3. Create an API key with the **`collection`** scope. Collection is the permission to receive payments.
4. Copy the **Secret Key**. Treat it like a password: anyone who has it can act for your business on Cray.

You don't need a separate webhook secret. Cray signs its notifications with this same Secret Key, and the plugin uses it to check them.

### 4.2 Enter the key in WordPress

1. Go to **Cray Payments → Settings**.
2. At the top, make sure **Live mode** is **off**. Off means payments use the Test settings and no real money moves.
3. Open the **Test settings** tab.
4. **API base URL** is already filled in with Cray's staging address. Leave it as it is.
5. Paste the Secret Key into **API key**.
6. Click **Save changes**. The field now shows **"Saved, encrypted"**. The key is never shown again, even to administrators. To replace it, paste a new one. To delete it, tick **Remove saved value** and save.

### 4.3 Check the connection

1. Click **Test connection**.
2. A green message such as *"Test connected … Wallets: NGN …"* means the key works.
3. If you see an error, check that you copied the whole key from the **staging** dashboard and that it has the `collection` scope.
4. If the error mentions **SIGNATURE_REQUIRED**, your Cray account requires signed requests. See [Request signing](#request-signing) under step 16.

### 4.4 Choose the card subaccount (for card payments)

Cray's card checkout pays into a **subaccount** of your business.

1. If you don't have one yet, create a subaccount in the Cray dashboard.
2. Back in WordPress, click **Load subaccounts**. The plugin fetches your subaccounts from Cray.
3. Pick one in **Card subaccount** and click **Save changes**. If you only have one, it's picked for you.

Without a subaccount, the **Card** option is hidden from payers. The other methods still work.

### 4.5 Get a USDT address (for USDT payments)

USDT payments go to **one permanent wallet address**. Every payer sees the same address, and the plugin tells each payment apart by its exact amount (see [How payments are confirmed](#13-how-payments-are-confirmed)).

1. In **USDT address**, choose the network your payers will use:
   - **TRON (TRC-20)**
   - **BNB Smart Chain (BEP-20)**
   - **Ethereum (ERC-20)**
2. Click **Request permanent USDT address** and confirm.
3. The address appears with a **Copy** button.

Choose carefully: the network can't be changed afterwards. **Remove address** only stops the plugin from showing it. The address still exists in your Cray account.

---

## 5. Choose payment methods and currencies

Go to **Cray Payments → Settings → Payment methods**.

1. **Enabled methods:** tick the methods you want to offer (Card, Bank transfer, Mobile money, Instant EFT, USDT). Payers only ever see the methods that work for the currency they're paying in.
2. **Currencies offered:** tick the currencies payers can pay in. For each currency the table shows:
   - **Ways to pay now:** what a payer would see today.
   - **Not available:** why a method is missing, such as *"No card subaccount selected"* or *"No USDT rate for this currency"*.

   A currency with no way to pay is hidden from payers.
3. **Card currencies:** the currencies your Cray account accepts on cards. Untick any your account isn't enabled for.
4. **Card fees paid by:** **Merchant (you)** or **Customer**.
5. **Instant EFT (ZAR):** this is off until you tick it. Before you do, ask Cray to turn on **EFT Collections** for your account. Without that, payers who choose it are told the method isn't available. Cray's staging (Test) environment doesn't offer EFT yet, so it can only be tried with Live keys.
6. **Bank transfer:** the bank provider for the one-time account (Bloc or PalmPay) and, for PalmPay, how long the account stays open.
7. **USDT rates:** to accept USDT for a price in another currency (for example a USD price paid in USDT), enter how much USDT one unit of that currency is worth. Without a rate, USDT is offered only when the price is in USDT.
8. Click **Save changes**.

Then go to the **General** tab:

1. **Business name:** shown on bank transfer details and on Cray's payment pages.
2. **After payment, go to:** the page payers see after paying. Leave it on **Back to the payment page** to show a "Payment received" message on the form itself.
3. Click **Save changes**.

---

## 6. Set up the webhook

A webhook is a message Cray sends to your site the moment money arrives. It makes confirmations instant, and bank transfers and USDT payments **need** it.

1. In **Cray Payments → Settings → Connection**, find **Webhook** and click **Copy**. The address looks like `https://your-site.com/wp-json/cray-payments/v1/webhook`.
2. In the Cray dashboard, go to **Your Business → Webhook**.
3. Paste the address and save. Do this in **both** the staging and the production dashboard. It's the same address for both.

If your site isn't on HTTPS, the settings page warns you. Cray won't deliver webhooks there, so:

- Card and mobile money are still confirmed by the plugin checking with Cray (every few seconds while the payer waits, and every 5 minutes in the background).
- Bank transfers wait until you enter their Cray transaction ID ([step 15](#15-troubleshooting)).
- USDT payments wait until you confirm them by hand with **Mark as received** (see [step 12](#12-follow-your-payments-on-the-dashboard)).

---

## 7. Design the payment form

Go to **Cray Payments → Payment form**. The preview on the right shows your changes before you save them. Switch it between **Desktop** and **Phone**, and between the form and each screen that follows (bank details, "check your phone", USDT, paid, failed).

### Amount and currency

1. **Amount:** choose one:
   - **Payers enter their own amount:** for donations, tips and top-ups. You can add up to 4 **suggested amounts** per currency (shown as buttons) and a **minimum**.
   - **Everyone pays the same fixed amount:** for tickets, fees and dues. Enter the **fixed amount**.
2. **Currency:** the currency the form opens in.
3. **Other currencies:** let payers switch to any other currency you offer.

### Design

Pick one of three layouts:

- **Classic:** the form on its own card.
- **Split screen:** a brand panel (logo, headline, tagline) beside the form. On phones the two halves stack.
- **Spotlight:** a brand band across the top with your logo, then the form.

### Brand

- **Brand colour:** buttons, selected options and links. Button text switches between dark and white to stay readable.
- **Panel colour** and **panel image:** the brand panel or band (Split screen and Spotlight only).
- **Logo:** upload one or pick from the Media Library. You can show it on a white plate.
- **Headline** and **tagline:** shown in the brand panel.
- **Corners:** Square, Soft (the default) or Round.

### Wording

Every word the payer sees can be changed, grouped by screen. Leave a box empty to use the default wording. Some texts contain `%s`. Keep it exactly once, because the plugin replaces it with an amount, phone number or network.

Click **Save changes** when you're done.

---

## 8. Put the form on a page

1. Go to **Pages → Add New Page** (or edit an existing page).
2. Add a **Shortcode** block. Click **+**, search for "Shortcode" and select it.
3. Type:
   ```
   [cray_payment_form]
   ```
4. Click **Publish** (or **Update**), then **View Page**.

The shortcode takes no options. Every page that shows it gets the same form, set up in steps 5 and 7. To change the form, change the settings, not the shortcode.

With the Classic editor, paste `[cray_payment_form]` straight into the page text.

---

## 9. Make a test payment

With **Live mode off**, open the page with the form and try each method you enabled. Test payments use Cray staging, so no real money moves.

1. Enter an amount, your name and an email address.
2. Pick a method and continue:
   - **Card:** you're taken to Cray's checkout page. Pay with a test card from Cray's documentation, then you're brought back to your site.
   - **Bank transfer:** you see an account number, the bank and a countdown. On staging, use Cray's test tools to simulate the transfer.
   - **Mobile money:** choose the network and enter a phone number. On staging the request is simulated.
   - **Instant EFT:** not available on staging yet. Try it with one small real payment after going live: you're taken to a bank page, you approve the payment in your bank, and you're brought back to your site.
   - **USDT:** you see the address, a QR code and the **exact** amount to send, including a few extra cents.
3. Watch the status screen change to **Payment received**, or to failed or expired.
4. Check the payment on the dashboard (see [step 12](#12-follow-your-payments-on-the-dashboard)). It's listed under **Test**.

---

## 10. Go live

Switch over only after your test payments work.

1. Get your **production** Secret Key from the **Cray production dashboard** (Settings → Developer, `collection` scope).
2. Go to **Cray Payments → Settings → Live settings**.
3. **API base URL** is already set to Cray's production address. Leave it.
4. Paste the production key into **API key** and **Save changes**.
5. Click **Test connection**, then **Load subaccounts**, and pick the **Card subaccount** (as in [step 4](#4-connect-your-cray-test-account)).
6. Request a **USDT address** for Live if you accept USDT. Test and Live have separate addresses.
7. Make sure the **webhook** is also set in the production Cray dashboard ([step 6](#6-set-up-the-webhook)).
8. At the top of Settings, turn **Live mode on** and confirm. The message changes to *"On: payments use the Live settings and real money moves."*
9. Save, then make one small real payment to check that everything works.

Every payment records whether it was Test or Live and is always checked against that environment. Switching Live mode never mixes the two.

---

## 11. Use it with WooCommerce (optional)

You only need this to take payments for WooCommerce orders. The standalone form works without WooCommerce.

1. Complete steps 4 to 6 and 10 (connection, methods, webhook, Live).
2. Go to **WooCommerce → Settings → Payments**.
3. Turn on **Cray** and click **Manage** to set the title and description customers see at checkout.
4. Save.

It works with both the classic checkout and the Checkout block. The order is marked paid when Cray confirms the payment. Customers return to WooCommerce's order-received page, and the checkout uses your brand colours.

---

## 12. Follow your payments on the dashboard

Open **Cray Payments → Dashboard ↗**, or go straight to `https://your-site.com/payments-dashboard/`. Only administrators can open it. Anyone else is asked to sign in or is refused.

### Overview

- **Date range:** Today, 7 days, 30 days, 90 days, This month or Custom.
- **Test / Live:** which payments you're looking at.
- **Money received:** a total per currency. Currencies are never converted or added together. Click a currency to chart it.
- **Received per day:** a chart with a table view, plus a breakdown by payment method.
- **Statuses:** how many payments are paid, waiting, need attention, failed or expired.
- **Payments:** every payment, with search (name, email, phone or reference) and filters. Click a row for details:
  - **Check with Cray:** asks Cray for the payment's status right away.
  - **Mark as received** (USDT only): use it after you've confirmed in your Cray dashboard that the exact amount arrived.
- **Download CSV:** everything the current filters show, ready for Excel or Google Sheets.

### Settings and Payment form

The **Settings** and **Payment form** tabs on the dashboard contain everything from the WordPress admin pages in steps 4 to 7, so you can manage the plugin without opening WordPress admin. A bar at the bottom shows unsaved changes. **Save changes** saves only what you edited, and **Discard** undoes it.

### Appearance

Click **Appearance** (top right) to choose **System**, **Light** or **Dark** mode and a colour scheme: your brand colour, a preset or any colour. Each administrator gets their own choice.

### Logs

The **Logs** tab shows every webhook the site receives, and what the plugin did.

- **Webhooks** lists only what arrived from Cray: the event, whether its signature was valid, and the result. Click a row to see the full contents, including the transaction IDs and account number.
- **Problems** lists warnings and errors.
- Search by payment reference, transaction ID or account number.

If a payer has paid and nothing is listed under **Webhooks**, Cray's webhook isn't reaching the site ([step 6](#6-set-up-the-webhook)).

Entries are kept for up to 30 days and only administrators can see them. Keys are hidden, but webhooks can include the sender's name and account number.

Choose what is kept under **Settings → General → Logging**:

- **Everything** (default).
- **Without personal details** hides who paid, but keeps amounts, statuses, transaction IDs and the account number that was paid.
- **Off** records nothing new in Logs. If a payment isn't confirmed, you won't be able to see what Cray sent.

A change applies to new entries only. It doesn't affect how payments are confirmed.

### Changing the dashboard address

Go to **Settings → General → This dashboard** (or the same field in WordPress admin), change the address and save.

---

## 13. How payments are confirmed

A payment is marked **paid** only after the plugin asks Cray directly and the **amount and currency match**. Webhooks, the payer returning from Cray and the status screen only *trigger* that check. A fake notification can't mark anything as paid.

The check runs:

- every few seconds while the payer is on the status screen,
- every 5 minutes in the background, for payments from the last 3 days,
- when Cray's webhook arrives,
- when you click **Check with Cray** on the dashboard.

**Bank transfers (NGN)** need the webhook. Cray can't look up a deposit by the plugin's own reference, only by the deposit's own ID. Cray's signed webhook says which account was paid and gives that ID. The plugin then checks the deposit with Cray before marking the payment paid. Without the webhook, a paid transfer stays **Waiting** and then **Expired** until you confirm it by hand ([step 15](#15-troubleshooting)).

If money arrives but the amount or currency is wrong, the payment is set to **Needs attention**, so you can decide what to do in the Cray dashboard.

**USDT:** each USDT payment asks for the converted amount plus a few cents (for example 25.37 instead of 25.00). That exact amount tells the plugin which payer sent the money, so payers must send it exactly. An amount stays reserved for two days so a late transfer is never credited to someone else. Deposits that can't be matched exactly are held for review.

**Background checks and WP-Cron:** WordPress runs background jobs only when someone visits the site. On a quiet site, ask your host to set up a real cron job that calls `https://your-site.com/wp-cron.php` every 5 minutes.

---

## 14. Updates

New versions are published as [GitHub releases](https://github.com/ogheneyoma-cray/cray-payments/releases). Your site checks for them about twice a day.

- When one is available, it appears in **Dashboard → Updates** and on the **Plugins** screen. Click **Update now**.
- To check straight away, click **Check for updates** under **Cray Payments** on the **Plugins** screen.
- **View details** shows what changed.

Your settings, keys and payment history are kept when you update.

To turn updates off on a site, add this to `wp-config.php`:
```php
define( 'CRAY_PAYMENTS_DISABLE_UPDATES', true );
```

---

## 15. Troubleshooting

**"Test connection" fails**
- Check that you copied the whole Secret Key from the right Cray dashboard (staging for Test, production for Live) and that it has the `collection` scope.
- **SIGNATURE_REQUIRED:** turn on request signing ([step 16](#request-signing)).

**Instant EFT isn't offered, or payers are told it isn't available**
- It's only offered for ZAR, and only when ticked under **Enabled methods**.
- "Not available right now" means Cray hasn't turned on EFT Collections for your account, or you're in Test mode (staging has no EFT). Ask Cray to enable it, and use Live keys.

**Card isn't offered to payers**
- No card subaccount is selected: click **Load subaccounts** and pick one ([step 4.4](#44-choose-the-card-subaccount-for-card-payments)).
- The currency isn't in **Card currencies**.

**A currency doesn't appear on the form**
- It isn't ticked under **Currencies offered**, or no method works for it. The **Not available** column says why.

**Bank transfers stay "Waiting" or become "Expired" although the payer paid**
- The webhook isn't reaching your site: check that it's on HTTPS and that the address is set in the Cray dashboard you're using (staging or production).
- To confirm one by hand, find the deposit in your Cray dashboard and check that the amount and account number match the payment. Then open the payment on the dashboard, enter the deposit's **transaction ID** and click **Confirm payment**. The plugin checks it with Cray, and each transaction can only be used once.

**USDT payments stay "Waiting"**
- The webhook isn't reaching your site (no HTTPS, or the address isn't set in Cray). Check in your Cray dashboard that the exact amount arrived, then use **Mark as received**.
- The payer sent a different amount. The payment shows **Needs attention**. Check in Cray and decide.

**"Saved, but cannot be decrypted"**
- The encryption key changed (new WordPress security keys, or a copied database). Enter your Cray keys again. Add `CRAY_PAYMENTS_ENCRYPTION_KEY` ([step 3](#3-protect-your-keys-recommended)) to stop this from happening again.

**The dashboard address shows "Page not found"**
- Go to **Settings → Permalinks** in WordPress and click **Save Changes** without changing anything. This refreshes WordPress's addresses.

**Something else**
- Turn on **Debug log** under **Settings → General** and try again. Every request and response then appears in **Logs** on the payments dashboard, unless **Logging** is off. Keys are hidden. Turn it off when you're done.

---

## 16. Advanced: settings in wp-config.php

Instead of saving keys in the database, you can put them in `wp-config.php`. A key set there replaces the one on the settings page, and the page shows *"… is set in wp-config.php"* instead of a field. Replace `LIVE` with `SANDBOX` for the Test environment.

```php
define( 'CRAY_PAYMENTS_LIVE_API_KEY', '...' );            // Secret Key
define( 'CRAY_PAYMENTS_LIVE_SUBACCOUNT_TOKEN', '...' );   // card subaccount
define( 'CRAY_PAYMENTS_LIVE_WEBHOOK_KEY', '...' );        // previous Secret Key, only while rotating keys
define( 'CRAY_PAYMENTS_LIVE_SIGNING_KEY', "-----BEGIN EC PRIVATE KEY-----\n...\n-----END EC PRIVATE KEY-----" );
define( 'CRAY_PAYMENTS_LIVE_SIGNING_KEY_ID', '...' );

define( 'CRAY_PAYMENTS_ENCRYPTION_KEY', '...' );          // see step 3
define( 'CRAY_PAYMENTS_DISABLE_UPDATES', true );          // see step 14
```

### Request signing

Some Cray accounts require every request to be signed. You'll know because **Test connection** reports `SIGNATURE_REQUIRED`.

1. On your computer, create a key pair:
   ```sh
   openssl ecparam -name prime256v1 -genkey -noout -out cray-signing-key.pem
   openssl ec -in cray-signing-key.pem -pubout -out cray-signing-key.pub.pem
   ```
2. In the Cray dashboard (**Settings → Developer**), upload `cray-signing-key.pub.pem`. If Cray shows a challenge, sign it and paste the result:
   ```sh
   printf '%s' "CHALLENGE" | openssl dgst -sha256 -sign cray-signing-key.pem | base64 | tr -d '\n'
   ```
   Note the **key ID** Cray gives you.
3. In WordPress, open **Settings → Test settings** (or **Live settings**). On the dashboard, expand **Request signing and key rotation**.
4. Turn on **Sign every request**, paste the contents of `cray-signing-key.pem` into **Signing private key (PEM)** and enter the key ID in **Signing key ID (kid)**.
5. Save and click **Test connection** again.

Keep `cray-signing-key.pem` private and don't upload it anywhere else.

### Rotating your Secret Key

1. Create the new key in Cray.
2. Paste the **old** key into **Previous API key**, and the **new** key into **API key**. Save.
3. Notifications signed with either key are accepted while Cray switches over.
4. Once the rotation is done, tick **Remove saved value** under **Previous API key** and save.

### Developer hooks

```php
add_action( 'cray_payments_transaction_paid', function ( $txn ) { /* ... */ } );
add_action( 'cray_payments_transaction_failed', function ( $txn, $reason ) { /* ... */ }, 10, 2 );
add_action( 'cray_payments_transaction_review', function ( $txn, $problem ) { /* ... */ }, 10, 2 );
```

### Not included

- **Refunds:** make them in the Cray dashboard.
- **Entering card numbers on your own site:** cards always go through Cray's hosted checkout, so card data never touches your server.

---

## 17. For maintainers: releasing a version

1. Raise the version in three places: `Version:` and `CRAY_PAYMENTS_VERSION` in `cray-payments.php`, and `Stable tag:` in `readme.txt`.
2. Commit and push to `main`.
3. Build the zip:
   ```sh
   bin/build-zip.sh
   ```
   This creates `dist/cray-payments.zip`, containing the plugin folder without repository-only files.
4. Publish a GitHub release whose tag is the version with a `v` in front (for example `v1.6.1`) and attach `dist/cray-payments.zip`:
   ```sh
   gh release create v1.6.1 dist/cray-payments.zip --title "1.6.1" --notes "What changed"
   ```
   The release notes appear under **View details** on sites.

Sites see the update within about 12 hours, or straight away with **Check for updates**.

---

Licensed under GPL-2.0-or-later. Includes [Plugin Update Checker](https://github.com/YahnisElsts/plugin-update-checker) (MIT).
