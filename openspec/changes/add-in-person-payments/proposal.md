# Proposal

## Why

The package can take money online (a redirect to a hosted page) and record money taken by hand, but it cannot take a card held to a phone or a reader at a front desk. Apps that need this would have to build a second payment path beside the package, with its own statuses, webhooks and refunds.

## What Changes

- Add an optional provider capability for in-person card payments: prepare a device, start a charge for a device to collect, and look up its outcome. Cancelling is a second, separate capability, because one of the two providers studied documents no way to do it from a server.
- Add a service that runs this flow on the existing payment records. Webhooks, refunds, coverage and reconciliation are reused, not duplicated.
- Add a fake provider and a scriptable fake terminal that host apps can use in their own tests. They are refused outside the `testing` environment.
- No real provider, no provider SDK, no HTTP route and no migration in this change.

### This changes an earlier decision, for in-person payments only

The project owner has decided to use **Stripe for an in-person proof of concept only, in test mode, with Adyen later**. Paying online through Stripe stays ruled out. Neither driver is part of this change.

The project had left Stripe out on purpose. `ROADMAP.md`, "Not planned", says:

> - **Stripe and PayPal drivers.** Left out on purpose (`docs/DESIGN.md` §12.6). If an app needs Stripe, the plan is a small in-package Stripe Checkout driver, built the same way as NotchPay and Hubtel.

`docs/DESIGN.md` section 12.6 gives the reasons:

> **Stripe: skipped for now.**
> - **Installation is fine.** `omnipay/stripe` 3.2.0 (2022) installs cleanly with omnipay/common 3.5 on PHP 8.3/8.4 and Laravel 13 (checked with `composer require --dry-run`).
> - **PaymentIntents doesn't fit our redirect flow.** The `Stripe\PaymentIntents` gateway requires a payment method collected client-side (Stripe.js/Elements). It hard-codes `confirmation_method=manual` and only redirects for 3-D Secure, so it cannot serve the pay link's "redirect to a hosted page" flow.
> - **Its `Stripe\Checkout` gateway is incomplete.** It never sends `client_reference_id` or metadata, `isRedirect()` is false, and it has no `completePurchase()` (upstream issues #216, #238).
> - **The repository is unmaintained.** Last push 2024-06, 86 open issues.
> - **Recommendation:** when Stripe is needed, write a thin in-package `Omnipay\StripeCheckout` driver, the same way as NotchPay and Hubtel: `POST /v1/checkout/sessions` with `client_reference_id`, `GET` the session to verify, and verify webhooks with the `Stripe-Signature` header (`t=…,v1=` HMAC-SHA256).

How each point bears on in-person payment:

| Point in section 12.6 | Online redirect flow | In-person payment |
|---|---|---|
| Installation is fine | Applies | Says only that the library installs. Not a reason for or against. |
| PaymentIntents doesn't fit our redirect flow | Applies | Does not apply. There is no redirect: the card is collected on a device by the provider's SDK. The point is about the `omnipay/stripe` gateway and hosted pages. |
| Its `Stripe\Checkout` gateway is incomplete | Applies | Does not apply. Stripe Checkout is not used in person. |
| The repository is unmaintained | Applies | **Still applies** to that library. An in-person driver must not be built on `omnipay/stripe`. |
| Recommendation: a thin in-package Checkout driver | Applies | The Checkout endpoints do not apply. The approach (a small in-package driver, checking the `Stripe-Signature` header) does carry over. |

So section 12.6 does not argue against in-person payment through Stripe, but it does not argue for it either: it never considered it. What we accept with this exception:

- a second Stripe-shaped path to maintain if the proof of concept is kept;
- the unmaintained library stays unusable, so the driver has to be written here;
- the word "Stripe" in the package may lead people to expect online Stripe payments, which remain excluded.

`ROADMAP.md` and `docs/DESIGN.md` keep the online exclusion word for word. Each gets one added note naming the in-person exception and pointing here.

## Capabilities

### New Capabilities
- `in-person-payments`: taking a card payment on a phone or reader, from preparing the device to the recorded result, plus the fake provider used to test it.

### Modified Capabilities
None. The repository had no specs before this change.

## Impact

- **Public API, additive**: two contracts, four data objects, one service, and a `Testing` namespace.
- **Existing behaviour**: `Payment::isOnline()` stays true only for hosted checkouts. The reconcile command also checks in-person payments. The pay link page hides gateways that only work in person. The payment screen shows the provider id for in-person payments.
- **Database**: no migration.
- **Host apps**: must write their own authenticated endpoints for the device, because only they know who may take a payment.
- **Dependencies**: none added.
