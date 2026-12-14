=== c-novation pay for WooCommerce ===
Contributors: flendermedia
Tags: subscriptions, rental, recurring payments, stripe, mollie
Requires at least: 6.7
Tested up to: 7.1
Requires PHP: 8.0
WC requires at least: 10.0
WC tested up to: 11.3
Stable tag: 2.1.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell products as a subscription or for rent, with recurring payments through Stripe or Mollie, managed in the c-novation pay portal.

== Description ==

c-novation pay for WooCommerce lets your customers order a product as a subscription (for example coffee every month) or rent it (one delivery, then a monthly or quarterly payment). The plugin is the shop side of the c-novation pay service. Plans, payments and contracts live in the c-novation pay portal at app.c-novation-pay.de; the shop shows the offer, passes the order on and creates the follow-up orders.

**A c-novation pay account is required.** You create it at [app.c-novation-pay.de](https://app.c-novation-pay.de/registrieren) and connect your own Stripe or Mollie account there. The plugin itself is free. c-novation pay charges a transaction fee per successful payment and, depending on the package, a monthly fee; the current prices are on the [price list](https://c-novation-pay.de/#pricing).

What you get in the shop:

* A subscription or rental box on the product page, for simple and variable products, in the classic checkout and in the block checkout.
* Payment on the hosted payment page of Stripe or Mollie. Card details never touch your shop.
* Follow-up orders in WooCommerce for every paid period, so your stock, invoices and shipping keep working as usual.
* A page *Cancel contracts here* as required by § 312k BGB (German Civil Code), created on activation.
* A *Subscriptions and rentals* tab in the customer account: view, pause, resume, cancel, end a rental and see the return details.
* German translations (formal and informal) included.

The plugin works with euro only. It does not replace WooCommerce Subscriptions and does not use it.

WooCommerce and its associated designs are trademarks of Automattic Inc. This plugin is not affiliated with or endorsed by Automattic.

== Installation ==

1. Install and activate WooCommerce 10.0 or newer.
2. Install this plugin from the WordPress plugin directory and activate it.
3. Create an account at [app.c-novation-pay.de](https://app.c-novation-pay.de/registrieren), add your shop there and copy the shop token and the webhook secret.
4. Open WooCommerce > c-novation pay, enter the portal address https://app.c-novation-pay.de, the shop key and the webhook secret, save and click *Verify connection*.
5. Create a plan in the portal and assign it to a product in the shop.

== Frequently Asked Questions ==

= Does the plugin work without a c-novation pay account? =

No. Plans, payments and contracts are handled by the portal. Without a shop key the plugin stays inactive and sends nothing.

= Which payment providers are supported? =

Stripe and Mollie, each connected to your own account in the portal. The plugin adds one payment method, *c-novation pay*, which redirects to the payment page of the provider you chose.

= What happens when I delete the plugin? =

Its settings, tables and the cancellation page are removed, unless *Keep settings and data when the plugin is deleted* is ticked on the settings page. Orders belong to WooCommerce and stay. Cancellations that have not yet reached the portal are kept in both cases (see Privacy below).

= Can I use plain permalinks? =

Yes. The webhook address then uses `?rest_route=`, and the plugin reports the correct address to the portal.

== External services ==

This plugin connects to services outside your shop. Nothing is sent before a shop key is entered on the settings page.

**c-novation pay portal** (app.c-novation-pay.de, operated by flendermedia, Germany). It manages plans, payments and contracts for your shop. Using it requires a c-novation pay account; the service charges a transaction fee per successful payment and, depending on the package, a monthly fee ([price list](https://c-novation-pay.de/#pricing)).

* When you save the settings or click *Verify connection*, and after a plugin update: the shop key, the plugin version and the addresses of the webhook, the cancellation page and the customer account page.
* In the background, when a product page finds the stored list of plans older than one minute: the list of plans is fetched with the shop key. No customer data is sent.
* When a customer pays an order with a subscription or rental: order ID and order number, amounts, currency, line items, the customer's name, e-mail address, billing and shipping address (no phone number) and the WordPress user ID. This is needed to create the contract and the payment.
* When a customer uses the cancellation page: the type of cancellation, e-mail address, order number, reason and requested date, and the visitor's IP address, which the portal stores only as a hash to limit abuse, so the portal can assign and confirm the cancellation.
* When a customer returns from the payment page: the order ID and the payment session ID, to check the payment status. The return addresses sent with the payment request contain the WooCommerce order key.
* When a logged-in customer opens the account tab or pauses, resumes or cancels a contract there: the WordPress user ID and the contract ID.
* With every request to the portal: the WooCommerce version in the header `X-Platform-Version`.
* When a customer uses the cancellation page: the notification also contains the ID of the shop order that the entered order number points to (`initial_order_ids`), so the portal can find the contract.
* Cancellations that could not be delivered are sent again in the background every 5 minutes until the portal has accepted them.
* The portal sends signed webhooks to your shop (new follow-up order, payment received). On the webhook *payment received* the shop asks the portal for the payment status of that order (order ID only).
* The portal address can be changed on the settings page. It must start with `https://` (only a local development environment may use `http://`).

Terms of service: https://c-novation-pay.de/terms.html
Privacy policy: https://c-novation-pay.de/privacy.html

**Stripe and Mollie.** The plugin does not call them directly. The portal creates the payment with the provider you connected, and the customer is redirected to the provider's payment page, where the provider processes the payment data under its own terms.

* Stripe: terms https://stripe.com/legal, privacy policy https://stripe.com/privacy
* Mollie: terms https://www.mollie.com/legal, privacy policy https://www.mollie.com/privacy

== Privacy ==

The plugin adds a text to Settings > Privacy and connects the stored cancellations to the WordPress tools for exporting and erasing personal data.

A cancellation declaration made via the cancellation page is kept in the shop until it has reached c-novation pay, at most 30 days, as proof of the cancellation under § 312k BGB (Art. 17(3)(e) GDPR); a deletion request does not remove it before then. After delivery the shop no longer stores the e-mail address, order number or reason.

Logs written by the plugin contain IDs and status values only, never names, e-mail addresses or IP addresses.

== Changelog ==

= 2.1.4 =
* Escaping at the point of output: the cancellation form and the customer account tab are now passed through `wp_kses` with an explicit list of allowed tags and attributes when they are printed; the footer link is printed with `printf` and escaped functions. No more `phpcs:ignore` for output escaping.
* Checkout block: payment method title and description are escaped.
* Request values are read only when they are strings (add to cart, product form); Store API values are sanitized.
* Texts that come from the portal are escaped before they are shown as notices.
* Return from the payment page: the reason why no nonce is possible is documented in the code.
* External services: readme completed.

= 2.1.3 =
* Escaping: titles of other pages passed through the `the_title` filter are now filtered with `wp_kses_post`; the plugin's own titles, account menu label and cart item labels are escaped before they are returned.

= 2.1.2 =
* Customer account: pausing, resuming and cancelling a subscription or rental now checks a WordPress nonce and the user's capability before anything is sent to the portal, in addition to the signed form token.

= 2.1.1 =
* Cancellation page: all fields are sanitized with WordPress functions, a nonce is checked in addition to the signed form token, the page title is escaped.
* Admin notices appear only on the plugin's own settings page and on the plugins list; the notice about an outdated WooCommerce is shown to administrators only.
* Return from the payment page: query parameters are sanitized before the type check.

= 2.1.0 =
* Rental: rental box without one-time purchase, shipping interval from the plan, no discount.
* Customer account: rentals with paid-until date, return details and *End rental*.
* Settings: portal account, fees, terms and privacy links, option to keep data on deletion; notices can be dismissed.
* readme with external services.

= 2.0.0 =
* First version for WooCommerce: subscriptions, cancellation page, customer account, Stripe and Mollie.

== Upgrade Notice ==

= 2.1.4 =
Output escaping at the point of output. No settings change.

= 2.1.3 =
Output escaping in filter callbacks. No settings change.

= 2.1.2 =
Security hardening of the customer account actions. No settings change.

= 2.1.1 =
Security hardening of the cancellation page and quieter admin notices. No settings change.

= 2.1.0 =
Adds rentals. After the update the plugin reports its new version to the portal by itself.
