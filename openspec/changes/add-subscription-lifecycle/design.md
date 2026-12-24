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

After a plan change that is not paid yet, the cover still running belongs to the former plan. "Now" ends that cover too, and its unused part is counted. Two covers are never ended this way: the one paid on the plan the customer goes back to, and the one of a former plan that is active again.

### 3. Resuming

`resume` works only on a cancelled subscription, otherwise it throws `SubscriptionNotResumable`. Cover that was cut is not restored.

A payment resumes the subscription when it is **confirmed**, and only if it was created after the cancellation. A recorded payment that is later refused therefore resumes nothing. A payment created before the cancellation still gives its cover, since the money was received, but the subscription stays cancelled.

### 4. The former plan stays closed

A customer has moved away from a plan when its subscription is cancelled and the chain of changes from it leads to an active one. While that is so, these are refused:

- **Resume**, and **recording a payment** on the former plan, with a message that tells staff to use Change plan;
- **starting a checkout**, online or in person. The check is in the services, so an app's own pay page and a form opened before the change are covered, and it runs before a payment is created or the provider is called. The pay link shows the message instead of the form.

Each check reads the subscription under the same lock as `changePlan`, so a payment recorded at the moment of a change cannot slip through. A payment created before the change still gives its cover when it is confirmed, and does not resume the plan.

Once the newer subscription is cancelled too, the former plan can be paid or resumed again.

### 5. Changing plan

The new subscription is active and stores `switched_from_id`. If the customer had that plan before, the cancelled row is reused and keeps its history. The old subscription is cancelled, or ended today if the change is immediate.

By default the first period starts the day after the last reserved day, on the new subscription or any of the ones it came from, whichever is later. After A → B → A the later cover may be on B, so stopping at the first one with cover would give a double day. Each subscription is visited once, so this cannot loop. The usual rule after a lapse still applies: a gap is not back-paid. A start date chosen by staff still wins.

Refused:

- a plan that does not accept this customer, or in another currency;
- the same plan;
- a plan on which the customer is already active;
- a cancelled subscription, which must be resumed first.

The unused amount counts whole future periods in full and the current one by days, today counting as used, rounded down. Periods not yet confirmed are left out.

### 6. Reminders after a change

Until the new subscription has cover of its own, `billing:check-coverage` uses the end of the cover it continues. `CoverageExpiring` and `CoverageLapsed` then carry the **new** subscription, so a pay link built from it is for the right plan. Its `paid_until` is still empty at that point, so `coverEndsOn()` gives the date. The changelog tells apps to use it in their reminders.

### 7. The right

`billing.manage-subscriptions` is defined by the package only when the app does not define it. It then asks the gate for `billing.manage` on the same user, so an app that restricts its staff keeps that restriction after the update.

### 8. Questions and scopes

They read the stored end of grace on the periods. No date is computed in SQL, so the three databases answer alike. A test runs each method and its scope on the same rows and compares them.

## Risks

- **A payment started on the old plan and confirmed after the change** gives cover on both plans. The money was received, so the package does not drop it. Staff see it on the payment and can refund it.
- **An app that sends its own reminders from `paid_until`** misses customers who have just changed plan. → `coverEndsOn()`, and a note in the changelog.
