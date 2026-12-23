# Design

## Decisions

### 1. One service

`SubscriptionManager` has `cancel`, `cancelNow`, `resume` and `changePlan`. Each runs in one transaction with the subscription locked, and fires its event after commit. `changePlan` locks both subscriptions, lowest id first, so two changes cannot block each other.

New columns:

- on subscriptions: `cancelled_at`, `cancelled_by`, `cancel_reason`, `switched_from_id`;
- on coverage periods: `original_ends_on`.

### 2. Cancel now

Today is the last covered day.

- Paid periods that start after today become `void`.
- The period containing today ends today, grace included. `original_ends_on` keeps its old end.
- A period that already ended but is still in grace keeps its end date; its grace ends today. `original_ends_on` is filled there too, because it marks a period as cut.
- Periods waiting for a payment to be confirmed do not change. Their payment decides.

Payments and allocations do not change, because the money was received. A cut period is skipped when a plan's grace days are recalculated, and the grace end is read from the period instead of being computed from the plan.

### 3. Resuming

`resume` works only on a cancelled subscription, otherwise it throws `SubscriptionNotResumable`. Cover that was cut is not restored.

A payment resumes the subscription when it is **confirmed**, and only if it was created after the cancellation. A recorded payment that is later refused therefore resumes nothing. A payment created before the cancellation still gives its cover, since the money was received, but the subscription stays cancelled.

### 4. Changing plan

The new subscription is active and stores `switched_from_id`. If the customer had that plan before, the cancelled row is reused and keeps its history. The old subscription is cancelled, or ended today if the change is immediate.

By default the first period starts the day after the last reserved day, looking first at the new subscription, then back through the ones it came from until one has cover. Each subscription is visited once, so A → B → A cannot loop. The usual rule after a lapse still applies: a gap is not back-paid. A start date chosen by staff still wins.

Refused:

- a plan that does not accept this customer, or in another currency;
- the same plan;
- a plan on which the customer is already active;
- a cancelled subscription, which must be resumed first.

The unused amount counts whole future periods in full and the current one by days, today counting as used, rounded down. Periods not yet confirmed are left out.

### 5. Reminders after a change

Until the new subscription has cover of its own, `billing:check-coverage` uses the end of the cover it continues. `CoverageExpiring` and `CoverageLapsed` then carry the **new** subscription, so a pay link built from it is for the right plan. Its `paid_until` is still empty at that point, so `coverEndsOn()` gives the date. The changelog tells apps to use it in their reminders.

### 6. Questions and scopes

They read the stored end of grace on the periods. No date is computed in SQL, so the three databases answer alike. A test runs each method and its scope on the same rows and compares them.

## Risks

- **A payment started on the old plan and confirmed after the change** gives cover on both plans. The money was received, so the package does not drop it. Staff see it on the payment and can refund it.
- **An app that sends its own reminders from `paid_until`** misses customers who have just changed plan. → `coverEndsOn()`, and a note in the changelog.
