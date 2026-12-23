# Proposal

## Why

When a provider says "paid" but reports another amount or currency, or an amount we cannot read, the payment is marked Failed. Refusing the cover is right, but the customer has paid:

- they read "The payment did not go through" and may pay twice;
- staff are not alerted;
- staff cannot settle it: confirm, void and refund all refuse a failed payment.

## What Changes

1. **A new payment status, "Paid, amount to check"** (`amount_to_check`). It gives no cover and counts in the menu badge.
2. **Staff accept or close it.** Accepting stores the amount really received and gives the cover. Closing voids the payment, with a note.
3. **The customer reads** "We received your payment. We are checking the amount." No new online payment for the same plan is offered meanwhile.
4. **A new event**, `PaymentAmountToCheck`.
5. **Payments that already failed for this reason** stay as they are. Staff can find them and ask the provider again, one at a time.

**Breaking:** these payments no longer fire `PaymentFailed` and no longer get the reason `amount_mismatch`. An app that listens for either must listen for `PaymentAmountToCheck`. A `match` on `PaymentStatus` needs the new case. The changelog lists all three under breaking changes.

## Capabilities

### New Capabilities
- `amount-to-check`: payments the provider reports as paid with an amount we cannot accept by ourselves.

### Modified Capabilities
None.

## Impact

- **Database**: one nullable column, `tally_payments.expected_amount`. No existing row changes.
- **Code**: the settler, the webhook controller, confirming and voiding, online checkout, the pay pages, reconciliation, Hubtel's callback check, the payments screen, and three languages.
- **Host apps**: the breaking change above. Published pay views need the new message.
