# Design

## Decisions

### 1. What is stored

`amount` is always the money that counts. While a payment is to be checked it holds the expected amount, and the status keeps it out of any total of confirmed payments. On acceptance, `amount` becomes the amount received and `expected_amount` keeps the original. Refunds read `amount`, so they can never send back more than was received.

What the provider reported is kept in `meta`. If it is readable, staff cannot change it. If not, they type the amount they see at the provider and confirm its currency.

The customer gets the whole period they chose, whatever amount is accepted. Staff who do not want that close the payment instead.

### 2. Another currency cannot be accepted

This holds whether the provider reported it or staff saw it there. Cover and payment share the plan's currency, and there is no honest way to convert. Such a payment can only be closed: staff refund it at the provider, or record what they agreed with the customer as a separate payment.

### 3. Only a trusted answer opens the status

Trusted means a webhook whose signature was checked, or an answer to our own question to the provider.

If an unsigned call says "paid" with a wrong amount, the webhook controller asks the provider itself and uses only that answer. If it cannot ask, nothing changes, and reconciliation asks later. Hubtel's driver already asks the provider on each callback, so this costs it one more request, only in this rare case.

The existing webhook limit per address applies (120 a minute for each gateway by default). An unsigned call about a payment that is already to be checked, or settled, does not make us ask again.

### 4. Accepting is confirming

It needs `billing.confirm`. With `confirmation.second_person` on:

- **Amount reported by the provider:** one person accepts. Nobody on staff entered it, so there is no first person, as for any payment without a recorder.
- **Amount typed by staff:** one person types it and another accepts. The first is stored in `recorded_by`, the second in `confirmed_by`. Whoever corrects the amount becomes the first person.

With the setting off, one person types and accepts in one step.

### 5. Closing is voiding

It needs `billing.void` and a note, and fills the existing `voided_*` columns. The screen says that closing sends no money back.

### 6. Later answers from the provider

- The expected amount, clearly: the payment is confirmed, as today.
- Another wrong amount: the stored report is updated. The event does not fire again.
- "Failed": ignored. The provider has already said it was paid.
- After staff have accepted or closed: nothing changes.

A payment that failed for another reason (declined, abandoned, unverifiable) also moves to the new status when a trusted answer says it was paid with a wrong amount. Today that answer is ignored.

### 7. No second payment

Starting an online checkout is refused while the same billable has a payment to check for the same plan. The check is in the checkout service, so an app's own pay page is covered too. The pay link shows the message instead of the form. Staff can still record a payment or use a card reader.

### 8. Payments already marked Failed

The payments list can already be filtered by reason; the upgrade notes give the steps. These payments get one action, "Ask the provider again". A trusted answer then confirms the payment or moves it to the new status. Without one it stays Failed. Nothing moves on its own: a repeated webhook with a wrong amount leaves them alone.

## Risks

- **An old payment the provider no longer knows** cannot be moved. Staff record what was received as a separate payment.
- **An app with its own list of statuses** may not show the new one. → Breaking change in the changelog.
