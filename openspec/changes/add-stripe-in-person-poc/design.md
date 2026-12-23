# Design

Based on Stripe's public documentation as read on 2026-12-23. No Stripe account was used, so nothing here has run against Stripe yet.

## Goals

- Prove that `ChargesInPerson` and `CancelsInPerson` fit a real provider.
- Make it impossible to charge a real card with this driver.

## Non-goals

- Live payments, online payments, saved cards, tips, surcharges, partial refunds.
- Interac (Canadian debit). Its refunds need the card present again [S2], which the package's refund flow cannot do. Only `card_present` is requested, so Interac debit cards are not accepted.
- Readers driven from the server.

## Decisions

### 1. Test mode is enforced four times

- In an app whose environment is `production`, every operation is refused, webhooks included. A test payment confirmed there would give cover for no money. The driver refuses, not the registry: a registry that throws would stop every other gateway of an app that shares one config between environments. This relies on Laravel's own check, so an app that calls its production environment something else is not protected.
- The secret key must start with `sk_test_` or `rk_test_`. Anything else is refused before a request is sent.
- Every PaymentIntent Stripe returns must say `livemode: false`.
- A webhook event that does not say `livemode: false` is refused.

### 2. Plain HTTP, pinned version

The driver uses Laravel's `Http` client, so `Http::fake()` works in tests, and sends `Stripe-Version: 2026-12-16.endive`. Without a pinned version, Stripe would use the account's default and answers could change shape.

### 3. Capture is automatic

`capture_method=automatic` charges the card in one step [S1]. With manual capture, a payment nobody captures leaves a hold on the customer's card.

### 4. How a PaymentIntent maps to a result

| PaymentIntent | Result |
|---|---|
| `succeeded` | succeeded, with `amount_received` |
| `canceled` | failed |
| `requires_payment_method` with a `last_payment_error` | failed (declined) |
| anything else | pending |

`requires_payment_method` is also the state of a charge nobody has tried yet, so only the error tells a decline apart. After a decline, Stripe wants the same PaymentIntent used again [S1]; the package already confirms a failed payment on a later success.

Our payment reference travels in `metadata.payment_reference`. The PaymentIntent id is kept in `external_id` and used for lookups.

### 5. Idempotency

- **Charge:** the key is built from the payment reference, so a repeated start returns the same PaymentIntent.
- **Refund:** the key also contains the time the refund started. Stripe saves the first answer for a key, errors included, for at least 24 hours [S3]. With the reference alone, a refund that staff settled as "did not go through" would keep getting the old error. A double refund is still impossible: the package allows one refund at a time, and refunds the full amount, which Stripe accepts only once.

### 6. Unclear refund answers

A dropped connection, a 5xx, a 408, a 409, a 429 or an unreadable answer means the outcome is unknown, and the payment stays `refunding`. So does a refund Stripe reports as `pending` or `requires_action`. Only another 4xx, or a refund reported as `failed` or `canceled`, is a refusal.

One 4xx is an exception: `charge_already_refunded`. The money has already gone back, for example from Stripe's dashboard, so the payment also stays `refunding` for a person to settle, instead of returning to `confirmed`.

### 7. Cancelling can lose the race

Stripe refuses to cancel a PaymentIntent that already succeeded [S4]. When a cancel is refused, the driver reads the PaymentIntent and returns its real state, so a charged card ends as a confirmed payment. If the PaymentIntent is neither paid nor cancelled, the driver reports an error and the payment does not change.

### 8. ISK and UGX are refused

Stripe expects these two with two decimals: 5 UGX is sent as `500` [S5]. The package stores them with none, so sending its amount unchanged would charge a hundredth of the price. The driver refuses both currencies instead of converting; a proof of concept does not need them.

### 9. Webhooks

The `Stripe-Signature` header is checked against the raw body with the endpoint's secret, comparing in constant time with every `v1` entry (there can be several while a secret is being rolled) and ignoring `v0`. Events older or newer than five minutes are refused [S6]. Three events are read: `payment_intent.succeeded`, `payment_intent.payment_failed` and `payment_intent.canceled`. Others are answered with 200 and ignored.

### 10. Canadian accounts

What Stripe's pages say [S1] [S7]:

- `interac_present` must be added to accept Interac cards. `card_present` covers Visa, Mastercard and American Express.
- Every Canadian debit card goes through Interac, even one that also carries another network's logo.
- Terminal payments in Canada must be in CAD.
- An Interac payment cannot be refunded through the API or the Dashboard, only with the card present.

So on a Canadian account this driver is expected to take credit cards and **not** debit cards. The pages do not say that a charge with `card_present` alone is refused at the start, and do not say it is accepted either. If Stripe does refuse it, the payment fails as "could not be started", the caller gets an error and no card is charged. The sandbox test creates exactly this charge, so it answers the question as soon as it runs with a Canadian test key and `STRIPE_TEST_CURRENCY=cad`.

Real use in Canada would need Interac, and so an in-person refund step in the package. That is outside this proof of concept.

## Risks

- **Checked on paper only.** → The first run with test keys decides. `tests/Live/StripeTerminalSandboxTest.php` runs as soon as a key is set.
- **An app whose production environment is not named `production`** could confirm test payments. → The README says so, the gateway's label says "test mode", and the provider has to be registered on purpose.

## Sources

- [S1] https://docs.stripe.com/terminal/payments/collect-card-payment?terminal-sdk-platform=android
- [S2] https://docs.stripe.com/terminal/features/refunds?terminal-sdk-platform=android
- [S3] https://docs.stripe.com/api/idempotent_requests
- [S4] https://docs.stripe.com/api/payment_intents/cancel
- [S5] https://docs.stripe.com/currencies#special-cases
- [S6] https://docs.stripe.com/webhooks
- [S7] https://docs.stripe.com/terminal/payments/regional?integration-country=CA
