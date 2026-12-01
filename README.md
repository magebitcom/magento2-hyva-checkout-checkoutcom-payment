# CheckoutCom_Magento2 Payment Compatability with Hyvä Checkout

## Requirements

- Magento 2.4 with Hyvä Checkout. The module is developed and tested with Hyvä Checkout 3 and Magewire 3; its Magewire
  components only use APIs that Magewire 1 also provides.
- [CheckoutCom_Magento2](https://github.com/checkout/checkout-magento2-plugin) (`checkoutcom/magento2`) 7.6.0 or newer.
  7.6.0 is the first release whose Apple Pay merchant validation (`checkout_com/applepay/validation`) only calls
  Apple's Apple Pay gateway hosts; earlier releases post the merchant certificate to any URL given in the request.

## Installation

1. Install [CheckoutCom_Magento2](https://www.checkout.com/docs/payments/accept-payments/connect-to-an-ecommerce-platform/magento-2)
2. Install Compatability Module by running
```bash
composer require magebitcom/magento2-hyva-checkout-checkoutcom-payment
```
3. Enable Module
```bash
bin/magento module:enable Magebit_CheckoutComPayment && bin/magento setup:upgrade
```

`setup:upgrade` is also needed after updating the module: it creates the `magebit_checkoutcom_payment_attempt` table
(see "Payment attempts and retry holds").

## Payment attempts and retry holds

Every payment request is recorded in `magebit_checkoutcom_payment_attempt` (quote, reference, gateway payment id,
order, state). While the outcome of an attempt is not settled, its quote is on hold: it cannot be paid again, from any
session, until the attempt is released. This covers:

- a payment request whose response was lost (timeout, no answer, HTTP 5xx): the payments sent with the attempt's
  reference are looked up before another payment is allowed; a payment found taken is voided/refunded, and if none is
  found within 5 minutes the hold is released;
- a pending payment (MB WAY, 3-D Secure) until Checkout.com reports it paid or not;
- a payment accepted for an order that then failed: a void (or refund) is requested; Checkout.com acknowledges it with
  HTTP 202, so the order is kept and the cart stays on hold until the void/refund is confirmed through the payment's
  actions (`payment_voided`, `payment_refunded`, `payment_void_declined`, `payment_refund_declined` webhooks or a
  lookup). Then the order is cancelled/deleted first and only then is the cart given back. A declined or impossible
  reversal, or an order that cannot be cancelled, stays on hold and is logged as critical for a manual reconciliation.

Webhooks reach the module through the gateway's endpoint; the module only uses them as a trigger and moves an attempt
on from an authenticated Checkout.com API lookup. A cart is never given back while the shopper has started another
cart with items. Rows in states `unreconciled`, `cleanup_failed` or `cleaning` need a manual review in the
Checkout.com dashboard; set their `active_quote_id` to NULL once reconciled to release the cart.

The MB WAY request carries an idempotency key derived from the attempt, and so do voids and refunds. Card, vault,
Apple Pay and Google Pay requests are sent by checkoutcom/magento2's own method classes, which take no idempotency key;
for them a lost response is handled by the lookup by reference described above.

## Feature Coverage

- [x] Card Payments (Multiple iframes)
    - [X] Vault
- [x] Google Pay
    - [x] Checkout Page
    - [ ] Cart
    - [ ] Minicart
- [x] Apple Pay
    - [x] Checkout Page
    - [X] Cart
    - [X] Minicart
- [x] Alternative payment methods
    - [X] MB WAY

### Functionality that is currently not supported:
* Adding a new Stored Card from My Account -> Stored Payment Methods

### Configurations that currently are not supported:
* Configuration -> Global Settings -> Default Active Method
* Card Payments -> Display Card Icons

### Payment methods the currently are not supported:
* Klarna (NAS)
* Paypal Payments (NAS)
* MOTO Payments

### Google Pay Payments: New Configuration Options

* Button corner radius

This option sets the `border-radius` property of the button and is measured in pixels. There is no need to specify the
CSS `px` unit in this option input field.

* Acquirer country

The country of your acquiring bank (your Checkout.com entity), sent to Google Pay as `transactionInfo.countryCode`.
Google Pay requires it in the EEA and other countries with Strong Customer Authentication. checkoutcom/magento2 has no
such setting; when this option is empty the store's default country (General > Country Options) is used.

The Google Pay request uses Google's "Authorize Payments" flow: the order is placed in `onPaymentAuthorized`, before
the sheet closes, with a `FINAL` total, `COMPLETE_IMMEDIATE_PURCHASE`, and display items built from the quote's totals
on the server. Google allows 30 seconds for the answer: after 25 seconds the sheet shows "still being processed"; the
order is never placed twice, and a placement that finishes later still takes the shopper to its result.

### Apple Pay Payments: New Configuration Options

* Button corner radius

This option sets the `border-radius` property of the button and is measured in pixels. There is no need to specify the
CSS `px` unit in this option input field.

* Button height

This option sets the `height` property of the button and is measured in pixels. There is no need to specify the
CSS `px` unit in this option input field.


### Alternative payments: New Configuration Options

* Enable MB WAY Phone Validation

This option sets strict phone validation for MB WAY phone numbers (must be 9 digits and start with 9).

### MB WAY

checkoutcom/magento2 (7.6.0 to 7.6.3) offers MB WAY only through Flow; its legacy APM handler has no MB WAY source.
This module builds the MB WAY payment request itself with the Checkout.com SDK (source `mbway`, the shopper's phone
number under `customer.phone`, EUR only, reference = order number, the gateway's usual metadata and success/failure
URLs) and sends it with the gateway's API client. MB WAY must be enabled on the Checkout.com account.

### Webhook Configuration for MB WAY Payments

MB WAY payments require webhook configuration to properly handle payment status updates.

The extension use default endpoint URL: https://your-domain.com/checkout_com/webhook/callback which is the same for 
CheckoutCom_Magento2 module.

* MB WAY Status Page Text

Text on waiting page while waiting on webhook events is customizable.

* MB WAY Status Polling Interval

Option to adjust interval at which customer waiting page will look for webhook updates. Recommended value is 3-5 seconds.

* Waiting page outcome

The waiting page reads the webhooks of the attempt's payment id in event time order. It sends the customer to the
success page on an approval (response code 10000), and back to checkout with the cart restored when Checkout.com
reports a decline (a response code of 20000 or more) or a terminal event (`payment_declined`, `payment_expired`,
`payment_canceled`, `payment_voided`, `payment_capture_declined`, `payment_authentication_failed`). Conflicting events
(e.g. an approval and a later void), an order that is gone without a decisive event, and the end of the wait are
resolved by looking the payment up at Checkout.com. After 10 minutes without an outcome the page stops polling and
tells the customer the confirmation will come by email; the cart is not restored and stays on hold until Checkout.com
reports the outcome. The cart is not restored over another cart with items the customer started meanwhile.

* Additional success states

By default, the waiting page will result in success page only if webhook with response code '10000' is received. This
config makes it possible to also select "Payment Pending" and "Payment Capture Pending" as a signal to redirect customer to success page
although after this redirect the order still might get automatically cancelled for example because of "Transaction has expired" error.

---
![magebit (1)](https://github.com/user-attachments/assets/cdc904ce-e839-40a0-a86f-792f7ab7961f)

*Developed by Magebit. Have questions or need help? Contact us at info@magebit.com or on our [website](https://magebit.com/contact).*
