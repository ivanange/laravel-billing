# Roadmap

What is released, what is being worked on and what comes next. The order is firm; dates are not promised.

## Released

| Release | Contents |
|---|---|
| v0.1.0 (2026-11-10) | Offline payments: billable models, plans with price presets, coverage periods (durations, date ranges, named calendars), gateway instances, record → confirm → void, group payments, the daily coverage check, the Filament plugin, English, French and German. |
| v0.2.0 (2026-11-13) | Online payments through Omnipay: Paystack, NotchPay and Hubtel, signed webhooks, pay links, reconciliation, refunds from Filament. |

## Merged, not released yet

On `main` since 2026-12-23. Releasing a version is a separate decision.

- **Audit fixes for v0.1.0 and v0.2.0.** An audit of the released code against `docs/DESIGN.md` found defects in proof upload, pay-page rate limiting, refunds that time out, NotchPay and Hubtel verification, and reconciliation. `CHANGELOG.md` lists the changes, including breaking ones.
- **CI on MySQL 8.4 and PostgreSQL 17.**
- **In-person payments:** the contracts, the service and a fake terminal for tests.
- **Stripe Terminal,** as a proof of concept in test mode only. It has not run against Stripe yet: that needs a test key.

## Next

### v0.3.0: extensibility, lifecycle, receipts

- [x] **Table prefix.** Rename the tables from `billing_` to `tally_`, so they cannot clash with an app's own billing tables.
- [ ] **Extensibility.** Swappable models, route toggles, webhook events, UUID/ULID keys, named exceptions, a money formatting hook.
- [ ] **Subscription lifecycle.** Cancel, cancel now, resume and change plan, with predicates and query scopes.
- [x] **Receipts.** Numbering, HTML and PDF, a link for the payer, a receipt notification.
- [x] **Testing kit and release hygiene.** A public fake and model factories for host apps, an install command, upgrade notes, CI on PHP 8.5 and on the lowest supported dependencies. The security file waits for private reporting.

### v0.4.0: refunds, trials, admin

- [ ] **Refunds.** Partial refunds, a local refund record, refunds started from the provider's dashboard, chargebacks. This also closes a known gap: a refund the provider accepts and later fails is still recorded as refunded today.
- [ ] **Trials.** A free first period per billable and plan.
- [ ] **Admin.** Dashboard widgets (cover expiring this week, payments awaiting confirmation, collected this month), a payment method picker for host apps, translatable plan names.

### v0.5.0: quotas, invoices, renewal

- [ ] **Features and quotas.** Per-plan features, usage limits that reset on a schedule, top-ups.
- [ ] **Invoices and automatic renewal.** An invoice before payment, an `overdue` status, renewal invoices, stored payment methods (Paystack), retries after a failed charge.

### v0.6.0: tax, coupons, credit

- [ ] Flat-rate tax per plan, coupons, a credit balance per payer, proration on plan change.

## Not planned

- **Gateway availability rules, and payment methods filtered by billable type.** Dropped on 2026-12-23 until an app needs them. Gateways can already be limited by currency and by enabled methods.
- **A `waived` period status.** Free cover is recorded as a complimentary payment.
- **Arabic and Spanish translations.** Waiting for an app that needs one.
- **Stripe and PayPal drivers.** Left out on purpose (`docs/DESIGN.md` §12.6). If an app needs Stripe, the plan is a small in-package Stripe Checkout driver, built the same way as NotchPay and Hubtel. This is about online payments. One exception: Stripe is the first provider for **in-person** payments, as a proof of concept in test mode only; going live is a separate decision (`docs/DESIGN.md` §12.6).
