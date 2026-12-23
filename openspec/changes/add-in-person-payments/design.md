# Design

## Context

A provider is a stateless class implementing `PaymentProvider` plus the capabilities it supports: `ChargesOnce`, `ReceivesWebhooks`, `Refunds`, `ManualConfirmation`. An online payment is stored as `pending` with a snapshot of what it buys, and `OnlinePaymentSettler` applies the provider's answer once, under a row lock, after comparing amount and currency. Refunds go through `PaymentRefunder`.

`ChargesOnce` cannot serve in-person payment: `StartedCharge` requires a redirect URL, `PaymentIntent` requires a return URL, and there is no step to prepare a device.

The contract below was checked against Stripe Terminal (Tap to Pay) and Adyen (Tap to Pay with its Mobile SDK), using their public documentation as read in December 2026. No account was used, so nothing here was tried against a live or test API.

## Goals / Non-Goals

**Goals:**
- One small contract that fits both providers.
- Reuse the payment records, settling, webhooks, refunds and reconciliation.
- Never mark a payment paid or failed on the word of a device.
- Let host apps test the whole flow without an account.

**Non-Goals:**
- A Stripe or Adyen driver. Stripe online stays excluded (see the proposal).
- HTTP routes, mobile code or a screen for the cashier.
- Readers driven from the server (Stripe's server-driven integration, Adyen's cloud Terminal API). Devices here run the provider's SDK.
- Managing locations or readers, manual capture, tips, partial approvals, offline collection.

## Decisions

### 1. The contract

```php
interface ChargesInPerson
{
    public function openDevice(GatewayInstance $instance, DeviceRequest $request): DeviceSession;

    public function startInPerson(GatewayInstance $instance, InPersonIntent $intent): StartedInPersonCharge;

    public function checkInPerson(GatewayInstance $instance, Payment $payment): ChargeResult;
}

interface CancelsInPerson
{
    public function cancelInPerson(GatewayInstance $instance, Payment $payment): ChargeResult;
}
```

| Step | Stripe Terminal | Adyen Tap to Pay |
|---|---|---|
| `openDevice` | Create a connection token and return its secret [S1] | Exchange the SDK's setup token for `sdkData` [A1] |
| `startInPerson` | Create a `card_present` PaymentIntent and return its client secret [S3] | Build the payment request the app hands to the SDK [A1] |
| Collection | On the device, by the SDK [S3] | On the device, by the SDK [A1] |
| `checkInPerson` | Retrieve the PaymentIntent | Pending: status requests must come from the app, not the backend [A2] |
| `cancelInPerson` | Cancel the PaymentIntent [S6] | Not implemented: no server-side cancel is documented for this product |
| `ReceivesWebhooks` | Payment events, `Stripe-Signature` | Standard webhooks, required [A1] |
| `Refunds` | Refund by PaymentIntent [S4] | Refund by `pspReference`, result by webhook [A6] |

The method names differ from `start` and `verify` so one class can support both online and in-person payment. `checkInPerson` and `cancelInPerson` take the `Payment`, as `Refunds` does, because Stripe looks charges up by its own id, kept in `external_id`.

*Rejected:* making `StartedCharge::$redirectUrl` nullable (every online caller would need to handle a missing URL); a separate terminal subsystem with its own tables (duplicates settling and refunds); one interface including cancel (Adyen would have to implement a method that can only throw).

### 2. Preparing a device

`DeviceRequest` carries `location` and `deviceToken`, both optional. `DeviceSession` carries `clientData`, an array the host passes unchanged to its app.

- Stripe: the token is short-lived and must not be cached or hard-coded, and the endpoint that serves it must be authenticated [S1]. Its exact lifetime is **not stated** in the pages read. Location scoping of the token applies only to internet-connected readers [S2]. For Tap to Pay the location id is given on the device when it connects [S5], so a driver would return it in `clientData`.
- Adyen: needs `deviceToken` (the SDK's setup token) and a store, which is `location` [A1].

The session is a credential. The package neither stores nor logs it, and ships no route for it: the host decides who may take payments, and must authenticate that endpoint.

Locations and readers are not modelled. A location is the provider's own id, as text. A default can be a gateway setting of the future driver.

### 3. Creating the charge

`InPersonCheckout::start()` takes the existing `CheckoutRequest` plus an optional device id. It applies the same checks as online checkout, stores the same pending payment and snapshot, adds `meta.channel = in_person`, and asks the provider. `InPersonIntent` is the online intent without payer contact or return URL, plus `deviceId` (Adyen addresses the request to the device's installation id [A1]; Stripe does not need it).

The caller gets `reference` and `clientData`. The amount always comes from the stored price, never from the device.

### 4. Capture

There is no capture method. Both providers capture automatically by default [S3][A4], and a subscription is sold at a known price, so there is nothing to adjust between authorisation and capture. Drivers must request or rely on automatic capture, and report success only once the money is captured or captured automatically.

*Rejected:* a `capture()` method. It would add an "authorised" payment status that no current flow uses.

### 5. Outcomes

The device tells the cashier what happened, but the package records only what the provider says, through `checkInPerson` or a signed webhook.

| Situation | Recorded |
|---|---|
| Approved | `confirmed`, with coverage, after amount and currency match |
| Declined | `failed`, reason `declined` |
| Cancelled, provider agrees | `failed`, reason `cancelled` |
| Cancelled too late, provider says it was paid | `confirmed` |
| Timeout, lost connection, provider unreachable | stays `pending` |
| Provider refused to create the charge | `failed`, reason `start_failed` |
| No answer by the abandon limit (24 hours by default) | `failed`, reason `abandoned`; a later verified success still confirms it |

An unknown outcome is never recorded as a failure on the spot: both providers tell integrators to look the payment up rather than assume [S3][A3].

After a decline, Stripe wants the same PaymentIntent used again [S3]. This already works: a failed payment is confirmed by a later verified success. With Adyen another try is a new payment.

Cancelling is allowed while a payment is pending, or failed for a reason that `FailureReason::mayStillSucceed()` lists (declined, abandoned, unverifiable): the provider could still charge it, so staff must be able to close it. Such a payment keeps its reason. A provider error leaves the payment as it was.

### 6. Idempotency, duplicates and late webhooks

- **Same charge sent twice to the provider.** Drivers must use the payment reference as the idempotency key. Stripe keeps keys for at least 24 hours [S7].
- **The app asks for a charge twice** (it lost our answer). Two pending payments exist, but the app only ever received one, so only one can be collected. The other is abandoned later. A client-supplied key was considered and left out: it needs a unique column, hence a migration, for a harmless case.
- **Cashier starts again after an unknown outcome.** This one can charge twice. The host must call `refresh()` first and offer a new charge only when the payment is failed. With Adyen Tap to Pay the server cannot look the payment up, so the app must run the SDK's status check and wait for the webhook. The package cannot enforce this and says so in the README.
- **Duplicate, late or out-of-order webhooks** are handled by the existing settler: final states do not change, and a success after a failure confirms once.

### 7. Refunds

Drivers implement the existing `Refunds`. Two limits to know before building them:

- Interac cards (Canada) can only be refunded with the card present [S4]. Such a refund cannot go through this contract; the driver must refuse it clearly.
- Adyen accepts a refund first and reports the result by webhook [A6]. Today's refunder treats anything but an immediate success as "not refunded" and returns the payment to `confirmed`. The Adyen work has to settle this first. It is not solved here.

### 8. Where the result ends up

In the same `billing_payments` row and coverage as any other payment. `meta.checkout` holds the purchase snapshot and `meta.channel` the channel. `Payment::isInPerson()` reads it, and `isOnline()` is false for these payments, so the browser return page ignores them. The scheduled reconcile command checks them like online ones.

*Rejected:* a `channel` column. Nothing filters on it in SQL, and it would need a migration.

### 9. The fake

`FakeTerminal::install()` registers `FakeInPersonProvider` and returns a terminal a test can script: approve, decline, time out, fail to start, and send signed webhooks whenever the test wants, including twice or out of order. Cancelling goes through the real service. State lives in memory; there is no randomness, clock or network.

Safety: the provider carries a `TestOnly` marker, and the registry throws when such a provider is registered outside the `testing` environment. It is not in the default configuration, so it never appears in a gateway list. Throwing was preferred to skipping quietly, because a silent skip hides a bad deployment.

*Rejected:* allowing it in `local`. Its state does not survive between requests, so a local demo would not work anyway.

## Risks / Trade-offs

- **The contract was checked on paper only.** → The Stripe proof of concept is the real test. The package is before 1.0, so the contract can still change.
- **With Adyen Tap to Pay, a payment depends on the webhook.** → The pending state is visible, and the abandon limit still allows a late confirmation.
- **A provider that is both online and in-person** would show its in-person methods on the pay link page. → No such provider is planned. Solve it when one is.
- **A cancellation webhook that arrives before our own cancel call returns** is recorded as `declined` instead of `cancelled`. → The payment is failed either way; only the label differs.
- **Tap to Pay availability** depends on country and device, and Stripe's needs a physical phone [S8]. → Check the target countries before the proof of concept.

## Not confirmed

- The lifetime of a Stripe connection token.
- That Adyen's `SaleTransactionID.TransactionID` arrives as `merchantReference` in the payment webhook. The documentation calls it the reference shown in reports [A5] but does not name the webhook field. If it does not, the driver needs another way to match webhooks to payments.
- That Adyen offers no server-side cancel for Tap to Pay. None was found; that is not proof.
- Stripe's advice that a customer may still finish paying after a reader action is cancelled was seen in search results only [S9]. The flow is built for that case regardless.
- The Adyen refund page was seen in search results only [A6].
- Stripe requires `interac_present` as well as `card_present` in Canada [S3]. How that affects a multi-country driver was not studied.

## Sources

Read in December 2026.

- [S1] https://docs.stripe.com/terminal/payments/setup-integration?terminal-sdk-platform=android
- [S2] https://docs.stripe.com/api/terminal/connection_tokens/create
- [S3] https://docs.stripe.com/terminal/payments/collect-card-payment?terminal-sdk-platform=android
- [S4] https://docs.stripe.com/terminal/features/refunds?terminal-sdk-platform=android
- [S5] https://docs.stripe.com/terminal/payments/connect-reader?terminal-sdk-platform=android&reader-type=tap-to-pay
- [S6] https://docs.stripe.com/api/payment_intents/cancel
- [S7] https://docs.stripe.com/api/idempotent_requests
- [S8] https://docs.stripe.com/terminal/payments/setup-reader/tap-to-pay?platform=android
- [S9] https://docs.stripe.com/terminal/references/checklist (search result only)
- [A1] https://docs.adyen.com/point-of-sale/mobile-android/build/tap-to-pay
- [A2] https://docs.adyen.com/point-of-sale/basic-tapi-integration/verify-transaction-status
- [A3] https://docs.adyen.com/point-of-sale/error-scenarios/pos-timeouts
- [A4] https://docs.adyen.com/point-of-sale/capturing-payments
- [A5] https://docs.adyen.com/point-of-sale/basic-tapi-integration/make-a-payment
- [A6] https://docs.adyen.com/unified-commerce/referenced-refunds (search result only)
