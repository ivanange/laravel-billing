# Proposal

## Why

The package can run an in-person card payment, but only against its fake terminal. The contract was checked against provider documentation, never against a provider. A small Stripe Terminal driver is the cheapest way to find out whether the contract holds before anyone depends on it.

The project owner chose Stripe for this proof of concept, in person only and in test mode only. Online payment through Stripe stays ruled out (`docs/DESIGN.md` §12.6).

## What Changes

- Add `StripeTerminalProvider`, which takes a card through a device running the Stripe Terminal SDK, Tap to Pay included.
- It accepts test keys only. A live key is refused before any request is sent, and an answer or webhook about a live payment is refused too.
- It refuses to work in an app's `production` environment.
- It is not registered by default. An app adds it to `billing.providers`.
- No Stripe SDK and no `omnipay/stripe`: the driver makes five kinds of HTTP call.

## Capabilities

### New Capabilities
- `stripe-in-person`: taking an in-person card payment through Stripe Terminal, in test mode.

### Modified Capabilities
None.

## Impact

- **Public API, additive**: one provider class.
- **Database, routes, dependencies**: none added.
- **Host apps**: write the mobile app and the authenticated endpoints it calls. This change contains neither.
- **Going live is a separate decision.** It needs its own change, which removes the test-key restriction.
