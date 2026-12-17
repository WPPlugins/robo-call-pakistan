=== Robo Call Pakistan for WooCommerce ===
Contributors: punjaniinc
Tags: woocommerce, order confirmation, cod, sms, otp
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
WC requires at least: 7.0
WC tested up to: 11.3
Stable tag: 1.5.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

COD order confirmation calls, order SMS and checkout OTP for Pakistani WooCommerce stores. Customers press 1 or 2 and the order updates itself.

== Description ==

Robo Call Pakistan connects your WooCommerce store to your [Robo Call Pakistan](https://robocall.pk) account so you can confirm cash-on-delivery orders by automated phone call, keep customers updated by SMS and verify mobile numbers at checkout, all without leaving WordPress.

Built for stores in Pakistan that ship cash-on-delivery orders, where an unconfirmed order costs a courier fee and a return.

= Order confirmation calls =

* Call the customer automatically when an order is placed, or when it reaches any status (including custom statuses).
* Play your own approved voice message, filled with the order's details (order number, amount, store name, customer name, city).
* The customer presses a key, for example 1 to confirm or 2 to cancel, and the order moves to the status you chose. You decide what each key, "answered with no key" and "not reached" should do.
* Unanswered calls are retried automatically.
* Cash-on-delivery orders, prepaid orders or both, with an optional delay.
* The order only moves if nobody changed it since the call, so a status your team set by hand is never overwritten.

= Order SMS =

* Send an SMS on any order status: confirmed, shipped, delivered, cancelled and so on.
* Use your own approved brand sender ID and templates, or the shared pre-approved sender for simple order alerts.

= Checkout phone verification (OTP) =

* Ask cash-on-delivery customers (or everyone) to confirm their mobile number with a one-time SMS code before the order is placed.
* Works on the classic checkout and the block checkout.
* Codes are created, sent and checked by Robo Call Pakistan from your own OTP short code, with limits that stop abuse. If the service is unreachable, orders are not blocked: they go through with a "not verified" note.

= Bulk calls and SMS from a sheet =

* Upload a CSV or Excel file, map the columns and call or text the whole list.
* A free check before sending shows valid numbers, duplicates and what it will use from your balance.

= Order checks =

* Every order gets a risk score from simple checks: incomplete address, duplicate orders from the same number, past cancellations and high-value cash-on-delivery.
* Optional AI address check (see "External services" below).

= Incomplete checkouts (optional, off by default) =

* Remind shoppers who entered their number but left at checkout, by SMS or call.

= Dashboard and logs =

* Calls placed, answer rate, confirmation rate and confirmed order value, with charts for 7, 30 or 90 days and the best time to call.
* Every call and SMS in a searchable log, with refresh and resend.

= What you need =

* A Robo Call Pakistan account. [Create one here](https://platform.robocall.pk/register). Calls and SMS use the balance of your account (paid packages; calls are charged only when answered).
* For calls: a voice message approved on your account.
* For your own SMS sender: an approved sender ID and SMS templates. For checkout OTP: an approved OTP short code and OTP message.
* WooCommerce 7.0 or later. Compatible with High-Performance Order Storage (HPOS) and the block checkout.

Setup guides: [platform.robocall.pk/docs/integrations](https://platform.robocall.pk/docs/integrations). Support: reply on the [support forum](https://wordpress.org/support/plugin/robo-call-pakistan/) or contact us through [robocall.pk](https://robocall.pk).

== External services ==

This plugin is a connector for the Robo Call Pakistan service (platform.robocall.pk), operated by Robo Call Pakistan. It does nothing until you connect your store, and it only contacts the service for the features you switch on.

**Connecting your store.** When you click "Connect with Robo Call Pakistan" you are sent to platform.robocall.pk to sign in and approve the connection. The plugin then exchanges a one-time code for a key that belongs to this store only. Sent: your site address and site name. The key is stored encrypted with your site's WordPress salts and can be revoked at any time from your Robo Call Pakistan account (Integrations).

**Account setup and health.** While connected, the plugin reads your approved voices, sender IDs, templates and balances from the service (cached for 5 minutes, when you use its pages or it sends), and twice a day reports the plugin, WordPress and WooCommerce versions, your site name and 30-day totals of calls, SMS and confirmed/cancelled orders, so your account shows the store's health.

**Calls and SMS.** When an automation, a bulk send or a test sends a call or SMS, the plugin sends the recipient's phone number, the voice or SMS template chosen and the values used to fill it (for example order number, amount, first name, store name), plus the order number as a reference. Call and SMS results come back to your site through a signed webhook (rest route `robocall/v1/webhook`), and are also checked every few minutes.

**Checkout OTP (off by default).** When switched on, the customer's mobile number, the shopper's IP address (used only for rate limits against abuse) and your chosen OTP message are sent to create and send a code, and the code the customer types is sent to be checked.

**AI address check (optional).** When used, only the order's address, city, province, postcode and order total are sent; never the name, phone number or email. Robo Call Pakistan processes the check with an AI model provider (OpenAI, Anthropic or Google) on its servers.

**Incomplete checkouts (off by default).** When switched on, the plugin stores the phone number and cart of shoppers who leave the checkout on your own site, and sends a reminder through the service as described under "Calls and SMS". If you use it, mention it in your site's privacy policy.

All requests go over HTTPS to https://platform.robocall.pk/api/v1 and only from your server, never from the visitor's browser.

* Robo Call Pakistan terms and conditions: https://robocall.pk/terms-and-conditions/
* Robo Call Pakistan privacy policy: https://robocall.pk/privacy-policy/

== Installation ==

1. Install the plugin from Plugins → Add New (search "Robo Call Pakistan"), or upload the zip, and activate it. WooCommerce must be active.
2. The setup screen opens. Click "Connect with Robo Call Pakistan" (or "New? Create a free account"), sign in or sign up, and approve the connection. You come straight back to WordPress.
3. Pick your first automation, for example the cash-on-delivery confirmation call, and send a test call to your own phone.
4. Switch the automation on. New orders are called automatically from then on.

== Frequently Asked Questions ==

= Do I need a Robo Call Pakistan account? =

Yes. The calls and SMS are placed by the Robo Call Pakistan service, so you need an account with balance. Click "New? Create a free account" on the plugin's setup screen: you sign up, confirm your email and come straight back to connect the store.

= How do I get a voice message approved? =

Upload your recording or create one with AI voice in your Robo Call Pakistan account (Voice templates). Approval usually takes 24 to 48 hours. Once approved it appears in the plugin automatically.

= Will it overwrite an order status my team changed? =

No. A call result only moves the order if its status is unchanged since the call. Otherwise the plugin adds an order note and leaves the status as it is.

= My site is on staging or localhost and can't be reached from the internet. =

It still works. Results are fetched from the service every few minutes instead of arriving instantly.

= Does it work with the block checkout and HPOS? =

Yes, both are supported, including checkout OTP on the block checkout.

= What is removed when I delete the plugin? =

Its settings, its call/SMS log table and its incomplete-checkout table. Your orders, order notes and order statuses stay. To revoke the store's key on the service too, remove the store under Integrations in your Robo Call Pakistan account.

== Screenshots ==

1. Dashboard: calls placed, answer rate, confirmation rate and confirmed order value, with charts for 7, 30 or 90 days.
2. Automations: calls and SMS on any order status.
3. Automation editor: voice, message values and what each keypress does to the order.
4. Setup wizard: connect your store, pick your first automation and hear a test call on your own phone before going live.
5. Bulk calls and SMS from a CSV or Excel sheet, with a free check before sending.
6. Order checks with a risk score on every order.
7. Call and SMS logs with filters, refresh and resend.
8. Checkout phone verification (OTP) for cash-on-delivery orders.

== Changelog ==

= 1.5.2 =
* Plugins screen: the "Check for updates" link is shown only where it works. WordPress.org copies are updated by WordPress itself.

= 1.5.1 =
* Bulk sends: every setting posted from the bulk screen is whitelisted and sanitized on the server, and the SMS sender must be one approved on your account.
* Admin notices are limited to the Plugins screen, WooCommerce order screens and the plugin's own pages; the connect reminder can be dismissed for good.
* Custom order status counts no longer pass the status name through translation functions.

= 1.5.0 =
* Guided setup checklist on the dashboard.
* Courier tracking placeholders ({{tracking}}, {{tracking_url}}, {{courier}}, {{shipment_status}}) and a "Courier tracking number added" trigger.

= 1.4.1 =
* New to Robo Call Pakistan? "Create a free account" on the setup screen opens sign-up with your store's name and address filled in, and brings you straight back to approve the connection, so you never leave WordPress unconnected.

= 1.4.0 =
* First release on WordPress.org.
* Order confirmation calls with keypress outcomes, order SMS, checkout OTP, bulk sends from a sheet, order checks, incomplete checkout reminders, dashboard charts and call/SMS logs.

== Upgrade Notice ==

= 1.5.2 =
Small fix on the Plugins screen.

= 1.5.1 =
Security hardening for bulk sends and quieter admin notices.

= 1.4.1 =
First WordPress.org release. Moving from the copy downloaded from platform.robocall.pk: update that copy to 1.4.1 first, deactivate it, activate this one, then delete the old copy. Your connection and settings are kept.
