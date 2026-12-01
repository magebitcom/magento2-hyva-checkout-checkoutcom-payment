# CheckoutCom_Magento2 Payment Compatability with Hyvä Checkout

## Requirements

- Magento 2.4 with Hyvä Checkout and Magento's cart mutex (`Magento\Quote\Model\CartMutexInterface`, Magento 2.4.7 and
  later). The module is developed and tested with Hyvä Checkout 3 and Magewire 3; its Magewire components only use APIs
  that Magewire 1 also provides.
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

`setup:upgrade` is also needed after updating the module: it creates or extends the
`magebit_checkoutcom_payment_attempt` table (see "Payment attempts and retry holds"). Magento's cron must run: the
`magebit_checkoutcom_reconcile_payment_attempts` job (every 5 minutes, group `default`) re-checks payments that still
hold a cart.

## Payment attempts and retry holds

Every Checkout.com placement of this module (Hyvä's place-order call, the Apple Pay and Google Pay components, the
Apple Pay express endpoint) runs under Magento's cart lock for the quote (`CartMutexInterface`, the lock
`QuoteManagement::placeOrder()` takes; the gateway creates orders with `submit()`, which takes none). Inside the lock
the quote is read again from the database: it must still be active, with the same grand total, currency and reserved
order number, and no live order may have been placed from it. A second request for the same cart gets "Your order is
already being placed"; a stale one gets "Your cart was updated" or "This cart has already been ordered".

The quote is then claimed with a row in `magebit_checkoutcom_payment_attempt` before an order number is reserved or an
order is created. The quote id is stored in the unique `active_quote_id` column while the attempt holds the cart, and
for good once the attempt produced the quote's paid order (`completed`): a second attempt for that quote fails at insert,
from any session. The placing request owns its attempt (`owner_token`, `lease_expires_at`, 5 minutes, renewed before
the order is created and saved): until the request ends or the lease expires, webhooks, the MB WAY status page and the
cron leave the attempt alone, and every state change is a compare-and-set that is refused while another request holds
the lease.

Every payment request carries the attempt key in its metadata (`magebit_attempt`): MB WAY requests are built by this
module; for card, vault, Apple Pay and Google Pay the key is added through the gateway's
`ApiHandlerService::getBaseMetadata()`, which its method classes merge into the request. The MB WAY request, voids and
refunds also use it as their idempotency key; the gateway's method classes take no idempotency key (see Limitations).

While the outcome of an attempt is not settled, its cart cannot be paid again. This covers:

- a payment request whose response was lost (timeout, no answer, HTTP 5xx, 408, 409): the attempt's payments are looked
  up (by its payment id, the payments sent with its reference, and a webhook's payment id). A payment only counts as the
  attempt's when its authenticated details carry the attempt key, or (without a key) its reference, amount and
  currency are the attempt's and it was requested after the attempt started. A taken payment is reversed (below), a
  pending one keeps the hold, refused ones release it. If nothing of the attempt is found, the hold is never released
  automatically: after 5 minutes the attempt becomes `needs_reconciliation`, a critical entry is logged, and it keeps
  being re-checked;
- a pending payment (MB WAY, 3-D Secure) until Checkout.com reports it paid or terminally unpaid;
- a payment accepted for an order that then failed: the reversal is claimed (`reversing`) before anything is sent.
  Before a void or refund the order tables are checked: an order that carries the payment completes the attempt; any
  other live order of the cart or reference (except the failed order of the placing request itself) stops the reversal
  for a manual reconciliation (`needs_reconciliation`). Checkout.com acknowledges a void or refund with HTTP 202, so the
  order is kept and the cart stays on hold until it is confirmed through the payment's actions or status. Then the
  order is cancelled or deleted and verified first, and only then is the cart given back.

Failure handling always goes through one cleanup that claims the attempt, cancels or deletes its order (the gateway's
failed-payment action; an order the gateway leaves open is cancelled) and verifies it, and only then gives the cart back
and releases the hold. A cart is never given back while the shopper has started another cart with items.

### Re-checks and operators

The cron job re-runs the reconciliation for holding attempts that no request owns and that have not changed for 10
minutes, 50 per run, with a growing delay per attempt (10 minutes doubled per check, at most 6 hours). It picks up lost
webhooks, a void whose response was lost (`unreconciled` attempts are released once Checkout.com shows the payment
voided or refunded in full), a cleanup or reversal that stopped half-way (`cleaning` / `reversing` older than 5 minutes
are run again, reversals with the same idempotency keys) and `cleanup_failed` attempts.

```bash
# Run one batch now (what the cron runs)
bin/magento checkoutcom:attempt:reconcile
# Reconcile one attempt with Checkout.com
bin/magento checkoutcom:attempt:reconcile --attempt-id=123
# Release an attempt that stays on hold, after reconciling it in the Checkout.com dashboard
bin/magento checkoutcom:attempt:reconcile --attempt-id=123 --release
```

`--release` only releases attempts in `requested`, `needs_reconciliation`, `unreconciled` or `cleanup_failed`, and only
when Checkout.com shows none of the attempt's payments (its payment id and the payments with its reference) taken or
pending (void or refund them in the dashboard first) and no order carries one. Its order is then cancelled or deleted
and verified, and its cart reactivated. Do not edit `active_quote_id` by hand.

### Limitations

- Card, vault, Apple Pay and Google Pay requests are sent by checkoutcom/magento2's method classes, which take no
  idempotency key, so a request is never resent for them; a lost response is matched by the attempt key in the metadata.
- Holds are per quote. A guest whose cart is given back by a webhook or the cron gets it reactivated, but not attached
  to their browser session.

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
on the server. The transaction info is prepared by the server at the end of every request of the Google Pay component
(on load, and when it refreshes after a shipping method or coupon change), so the button opens the sheet in the click
itself: browsers only show the sheet while the click's user activation lasts. The checkout validation runs in the same
click and is awaited before the order is placed. The sheet's totals are bound to the quote (signed quote, currency,
total) and sent back with the authorization: if the cart's total changed meanwhile (e.g. in another tab), nothing is
charged and the sheet asks the shopper to close it and try again with the new total. Google allows 30 seconds for the
answer: after 25 seconds the sheet shows "still being processed"; the order is never placed twice, and a placement that
finishes later takes the shopper to its result once the sheet is closed.

### Apple Pay Payments: New Configuration Options

* Button corner radius

This option sets the `border-radius` property of the button and is measured in pixels. There is no need to specify the
CSS `px` unit in this option input field.

* Button height

This option sets the `height` property of the button and is measured in pixels. There is no need to specify the
CSS `px` unit in this option input field.


### Alternative payments: New Configuration Options

* Enable MB WAY

Offers MB WAY (EUR, billing country Portugal, as in checkoutcom/magento2's `etc/apm_flow.xml`) in the alternative
payments method. Default: Yes. The gateway's legacy APM availability only counts the APMs of its `etc/apm.xml`, which has
no MB WAY; this module makes the method available when MB WAY is eligible, also when it is the only alternative payment.
The method itself (Alternative Payments > Enabled) must be on.

* Enable MB WAY Phone Validation

This option sets strict phone validation for MB WAY phone numbers (must be 9 digits and start with 9).

### MB WAY

checkoutcom/magento2 (7.6.0 to 7.6.3) offers MB WAY only through Flow; its legacy APM handler has no MB WAY source.
This module builds the MB WAY payment request itself with the Checkout.com SDK (source `mbway`, the shopper's phone
number under `customer.phone`, EUR only, reference = order number, the gateway's usual metadata and success/failure
URLs) and sends it with the gateway's API client. The amount is sent in integer minor units (the gateway's conversion,
rounded: 10.03 EUR is 1003). The attempt key is the idempotency key: when the outcome of the request is unknown (no
answer, timeout, HTTP 5xx, 408 or 409), the same charge is sent once more with the same key, so Checkout.com answers
with the original payment. MB WAY must be enabled on the Checkout.com account.

### Webhook Configuration for MB WAY Payments

MB WAY payments require webhook configuration to properly handle payment status updates.

The extension use default endpoint URL: https://your-domain.com/checkout_com/webhook/callback which is the same for 
CheckoutCom_Magento2 module.

* MB WAY Status Page Text

Text on waiting page while waiting on webhook events is customizable.

* MB WAY Status Polling Interval

Option to adjust interval at which customer waiting page will look for webhook updates. Recommended value is 3-5 seconds.

* Waiting page outcome

The waiting page reads the webhooks of the attempt's payment id, but only as a trigger: a webhook row can be stored
before the gateway processed it, and e.g. `payment_capture_declined` leaves the authorization in place. When an event of
the payment reports a success or a failure, when the order is gone, or when the wait is over, the payment is looked up
at Checkout.com. The customer goes to the success page when it is paid. Only a terminal unpaid outcome (Declined,
Expired, Canceled or Voided, with nothing captured) ends in a failure: the order is cancelled or deleted and verified,
then the cart is given back and the hold released; the page sends the customer back to checkout only when its own
request did that cleanup (otherwise to the cart). After 10 minutes without an outcome the page stops polling and tells
the customer the confirmation will come by email; the cart stays on hold until Checkout.com reports the outcome. An
attempt held for a manual reconciliation stops polling with a "contact us" message. The cart is not restored over
another cart with items the customer started meanwhile.

* Additional success states

By default, the waiting page will result in success page only if webhook with response code '10000' is received. This
config makes it possible to also select "Payment Pending" and "Payment Capture Pending" as a signal to redirect customer to success page
although after this redirect the order still might get automatically cancelled for example because of "Transaction has expired" error.

---
![magebit (1)](https://github.com/user-attachments/assets/cdc904ce-e839-40a0-a86f-792f7ab7961f)

*Developed by Magebit. Have questions or need help? Contact us at info@magebit.com or on our [website](https://magebit.com/contact).*
