# Proposal

## Why

A customer who pays has nothing to show for it, and staff write receipts by hand. This is step 4c of `docs/DESIGN.md` §13.4.

## What Changes

1. **A receipt for every confirmed payment**, with a number that has no gap and is never used twice.
2. **A page and a PDF**, translated, with the seller's name, address, tax number and logo from the configuration. The PDF needs `dompdf/dompdf`, which stays optional.
3. **A link for the payer**, signed and with an end date, also shown on the page after an online payment.
4. **A Receipt action in Filament**: open, download, copy the payer's link.
5. **An email to the payer**, off by default.
6. **`billing:issue-receipts`** for payments confirmed before the update.

A receipt is proof of payment, not a tax invoice: no tax is calculated. Invoices are step 4i.

## Changes from DESIGN.md §13.4

- **The receipt is stored when it is issued.** The plan builds it from the live records. It would then change after the fact: renaming a plan or a customer, or ending cover early (step 4b), would rewrite a receipt the customer already has.
- **Numbers are given in one place.** The plan names two, but every confirmation already goes through `PaymentConfirmer::apply()`: recorded, confirmed by a second person, paid online, or accepted after an amount check.
- **Free cover gets no receipt.** No money was received, and it would use up a number.
- **Old payments may be numbered out of order.** If new payments are confirmed before `billing:issue-receipts` runs, the older ones get later numbers for that year. The upgrade notes say to run it in the same maintenance window.

## To decide in review

1. **How long the payer's link works.** Proposed: 30 days, configurable. It shows a name and an amount to whoever holds it.
2. **Whether numbers restart each year.** Proposed: yes, `RCT-2026-000001`, configurable. An accountant may prefer one series that never restarts.

## Capabilities

### New Capabilities
- `receipts`: numbering, showing and sending proof of payment.

### Modified Capabilities
None.

## Impact

- **Database**: one migration with three nullable columns on payments and one small new table. No existing row changes.
- **Code**: payment confirmation, the pay result page and the payment screen change. The rest is new.
- **Host apps**: receipts are issued from the first payment confirmed after the update. Nothing is sent unless the email is turned on.
