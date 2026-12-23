# Proposal

## Why

An app cannot adapt the package today without copying its code: the models are fixed, the routes are always on, webhooks are invisible to the app, and user ids must be integers. This is step 4a of `docs/DESIGN.md` §13.2. It comes first because every later step touches the same models.

## What Changes

1. **Own models.** An app can replace any of the nine models through `billing.models`. The replacement must extend the package's model.
2. **Route switches.** `billing.routes.register` turns the admin, pay and webhook routes on or off separately.
3. **Webhook events.** `WebhookReceived` and `WebhookHandled`, so an app can log webhooks or react to them.
4. **UUID and ULID keys** for users, billables and payers, on new installs only.
5. **Named exceptions**, so an app can catch one kind of error. All still extend `BillingException`.
6. **Money.** An app can set its own display format. Typed amounts are read digit by digit. Today a very large one can be stored one unit off (`90071992547409.93` becomes `…994`).

With the default config nothing changes, except that amounts typed in exponent form (`1e3`) are refused.

## Changes from DESIGN.md §13.2

Reading the code showed four places where the written plan would break something:

- **`signsWebhooks()` is not added to `ReceivesWebhooks`.** It would break every driver an app wrote itself. A separate interface, `SignsWebhooks`, marks the drivers that check a signature; any other driver counts as unsigned.
- **Relations must name their keys.** Laravel derives some keys from the class name, so an app's `ClubSubscription` would look for a `club_subscription_id` column.
- **Turning routes off can break checkouts.** Online checkout needs the return page and Hubtel needs the webhook URL. If the app does not provide them, the checkout stops with a clear error before any payment is created.
- **`SubscriptionNotResumable` moves to step 4b**, where resuming is built.

`docs/DESIGN.md` is updated with the code, once this is approved.

## Capabilities

### New Capabilities
- `model-swapping`: replacing the package's models with an app's own.
- `route-switches`: turning groups of routes off.
- `webhook-events`: what the app is told about incoming webhooks.
- `key-types`: UUID and ULID keys on a new install.
- `errors-and-money`: named exceptions, amount parsing and display.

### Modified Capabilities
None.

## Impact

- **Code**: about 35 files name a model directly and change, mostly by one line. Little new logic.
- **Database**: no new migration. The existing ones read the key type; existing installs are unaffected.
- **Host apps**: nothing to do.
