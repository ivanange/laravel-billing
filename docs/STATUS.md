# Project status

Last updated: 2026-12-23. `main` holds v0.2.0, phase 3, the audit fixes and in-person payments. The last released version is v0.2.0.

## Where things stand

| Phase | State |
|---|---|
| 1 Offline payments | Shipped (v0.1.0). Audited 2026-11-16; defects fixed on `main`. |
| 2 Online: Paystack, webhooks, pay links | Shipped (v0.2.0). Audited; defects fixed on `main`. |
| 3 NotchPay, Hubtel | On `main`, untagged. Audited; defects fixed on `main`. Stripe and PayPal were not built (see below). |
| 4 Gap closure (`DESIGN.md` §13) | Planned and approved in outline. The table prefix is done; next is step 4a. |
| In-person payments (outside the phases) | On `main`, untagged: contracts, service, fake terminal, and a Stripe Terminal proof of concept in test mode only. |

## The audit

An audit of phases 1–3 against `DESIGN.md` found real defects. They were fixed and merged on 2026-12-23, followed by one round of independent security and correctness review, whose findings are fixed too. `CHANGELOG.md` (Unreleased) lists every change, including the ones that can break existing apps.

Main fixes:

- Proof upload from Filament always failed; proofs are now stored server-side under a generated name, with the type checked from the file's content.
- Pay pages shared one site-wide rate limit of 10 requests a minute.
- Refunds: a timeout or unclear provider answer no longer allows a second refund. The payment stays "refund in progress" and staff settle it with the *Settle stuck refund* action. New migration `2026_11_16_000001` adds four nullable tracking columns.
- NotchPay and Hubtel verification must name the payment asked about; a response body can no longer override the HTTP status; fractional amounts are a mismatch.
- A payment the provider reports as paid with another amount is now "Paid, amount to check" instead of failed: staff accept or close it, and the customer is not told it failed.
- Reconcile logs every verify error and fails uncheckable stale payments as `unverifiable`, not `abandoned`.
- All services fire events after the outermost commit.
- Record-payment form: payer field (scoped by tenant, a plugin hook and `billing.record`), overlap override limited to `billing.manage`, overlap check between spans of one payment.
- Every Filament resource can be switched off.
- CI: MySQL 8.4 and PostgreSQL 17 jobs; the test bootstrap reads `DB_CONNECTION`.

### Verification

Checked on 2026-12-23, with "Paid, amount to check".

| Check | Result |
|---|---|
| PHPUnit on SQLite, MySQL 8.4 and PostgreSQL 17 | 421 tests: 416 pass, 5 skipped (live sandbox tests, no keys). SQLite also skips the two-process race test. Integer, UUID and ULID keys on SQLite and PostgreSQL, integer keys on MySQL |
| Pint, Larastan level 6 | Clean |
| CI on GitHub | All jobs pass on `main` |
| Live sandbox tests | Not run (no keys) |
| Second review of the refund path | Done: the code was read in full |
| Second review of the record-payment form | Partly done: the code was read, but only the names of its tests |

### Known open items

1. Composer ignores one advisory, `PKSA-fzw3-cjhk-3239` (openspout, development only). Remove the exemption in `composer.json` once Filament allows a fixed version.
2. The tests of the record-payment form have not had a second review (see above).
3. A refund the provider accepts and later fails is still recorded as refunded (planned with refund records, step 4e).
4. `refund_resolved_*` columns keep only the latest decision on a stuck refund.
5. The payer picker only offers model types registered as billables (no parent `User` paying for a student yet).

## Designed in phases 1–3 but never built

| Item | Status |
|---|---|
| Import from an app's legacy billing tables | Removed from the package: the plan and the dry-run command were specific to one app and moved there. |
| Stripe, PayPal | Skipped on purpose (`DESIGN.md` §12.6). |
| Gateway availability rules; methods filtered by billable type | Dropped until an app needs them (2026-12-23). |
| `waived` period status | Dropped: free cover is a complimentary payment (2026-12-23). |
| `overdue` period status and marking | Comes back with invoices, step 4i (v0.5.0). |
| Plan translations, widgets, method picker, `auto_renew` | Scheduled in phase 4 (steps 4g, 4i). |
| `ar` / `es` locales | Waiting for an app that needs one (2026-12-23). |

## Phase 4

- Plan: `DESIGN.md` §13. Steps 4a–4d (v0.3.0) are detailed; 4e–4j are outlines, to be planned when their turn comes.
- Step 4a: webhook events, route switches, named exceptions, exact amounts, replaceable models and key types (UUID, ULID) are done. An earlier partial attempt sits in a git stash on the author's machine; it was not used.
- Step 4b: cancelling, resuming and changing plan are done (2026-12-23).
- The table prefix is now `tally_` (decided 2026-12-23). Table names stay fixed, not configurable.

## Next steps, in order

1. Run the Stripe sandbox test once a test key is available. In the same session, type `12,50` in both amount fields in a real browser, once set to French and once to German: both must store 12.50.
