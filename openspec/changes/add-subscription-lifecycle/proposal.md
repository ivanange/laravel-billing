# Proposal

## Why

`Subscription` has a `cancelled` status, but nothing sets it. Staff cannot stop reminders for someone who left, end cover early, or move someone to another plan without losing track of what they already paid. This is step 4b of `docs/DESIGN.md` §13.3.

## What Changes

1. **Cancel.** Reminders stop and the cover already paid for stays.
2. **Cancel now.** Cover ends today. No money is sent back; refunding stays a separate action.
3. **Resume** a cancelled subscription. A payment made after the cancellation also resumes it.
4. **Change plan**, when the paid cover ends or at once. Cover on the new plan starts where the old one stops.
5. **Questions an app can ask** of a subscription, each with a matching query scope: active, cancelled, covered, in grace, lapsed, ended, never paid, expiring soon.
6. **Four actions in Filament**, behind a new ability, `billing.manage-subscriptions`.

The package does not prorate. When a plan changes at once, the event gives the unused amount so the app can credit it.

## Changes from DESIGN.md §13.3

Reading the code showed six places where the written plan would break something:

- **Going back to a former plan.** The plan says a change is always a new row, but plan and customer are unique together, so A → B → A would fail. The old row is reused.
- **Changing plan twice before paying.** With A → B → C and B never paid, looking one step back finds no cover, so C would start today, on top of A. The search goes back until it finds cover.
- **Reminders after a plan change.** The old subscription is cancelled and the new one has no paid date yet, so nobody would be told that the cover is ending.
- **Late confirmations.** Resuming when cover is created would let a payment made *before* the cancellation undo it. Only a payment made after it resumes.
- **Grace days.** Ending cover today must also end the grace days. Today, saving a plan's grace days recalculates every period, which would reopen cover that was cut.
- **Old pay links.** After a plan change, a link for the old plan stays valid for up to 7 days by default. Paying it would put the customer back on the old plan while the new one is active.

`docs/DESIGN.md` is updated with the code, once this is approved.

## Decided in review

- **Old pay link after a plan change:** refused with "Your plan has changed. Ask for a new link." So is a form opened before the change and sent after it, before anything reaches the provider.
- **`billing.manage-subscriptions` is not open by default**, because it can end cover a customer paid for. An app that does not define it gets the same answer as `billing.manage`.
- **The former plan cannot come back beside the new one.** While the plan a customer moved to is active, resuming the former one or recording a payment on it is refused, and staff are told to use Change plan.

## Capabilities

### New Capabilities
- `subscription-lifecycle`: cancelling, resuming and changing plan, and asking what state a subscription is in.

### Modified Capabilities
None.

## Impact

- **Database**: one migration with nullable columns only. No existing row changes.
- **Code**: one new service; cover allocation, payment confirmation, the coverage check, grace days, online checkout and the subscriptions screen change.
- **Host apps**: nothing changes until a subscription is cancelled. The new ability follows `billing.manage` until the app defines it.
