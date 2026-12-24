# Spec Delta

## Purpose

Stopping, resuming and changing a subscription without losing or doubling the cover that was paid for.

## ADDED Requirements

### Requirement: Cancelling
The system SHALL let staff cancel a subscription, with an optional reason, without touching the cover already paid for.

#### Scenario: Cover stays
- **WHEN** a subscription paid until 31 March is cancelled on 10 March
- **THEN** the customer is covered until 31 March and gets no reminder

### Requirement: Cancelling now
The system SHALL let staff end cover today, grace days included, without sending money back.

#### Scenario: Current and future periods
- **WHEN** cover is ended today
- **THEN** the current period ends today and keeps its old end on record, later paid periods are void, and the payments do not change

#### Scenario: In grace
- **WHEN** the paid cover ended last week and the customer is in grace
- **THEN** the grace ends today

#### Scenario: Cover continued from a former plan
- **WHEN** a customer moved from A to B, has not paid B, and cover on B is ended today
- **THEN** the cover paid on A ends today

#### Scenario: Grace days changed later
- **WHEN** staff change the plan's grace days afterwards
- **THEN** the cover that was cut stays cut

### Requirement: Resuming
The system SHALL resume a cancelled subscription when staff ask, or when a payment created after the cancellation is confirmed.

#### Scenario: Paid after cancelling
- **WHEN** a payment made after the cancellation is confirmed
- **THEN** the subscription is active and `SubscriptionResumed` fires once

#### Scenario: Paid before cancelling
- **WHEN** a payment created before the cancellation is confirmed after it
- **THEN** its cover is given and the subscription stays cancelled

#### Scenario: Not cancelled
- **WHEN** staff resume an active subscription
- **THEN** it is refused with `SubscriptionNotResumable`

### Requirement: Changing plan
The system SHALL move a customer to another plan so that cover continues without a gap or a double day.

#### Scenario: When the cover ends
- **WHEN** a customer paid until 31 March changes plan and then pays
- **THEN** cover on the new plan starts on 1 April

#### Scenario: At once
- **WHEN** the plan changes at once
- **THEN** the old cover ends today, and `SubscriptionSwitched` gives both subscriptions and the unused amount

#### Scenario: At once, from a plan not paid yet
- **WHEN** a customer moved from A to B, has not paid B, and moves to C at once
- **THEN** the cover paid on A ends today and its unused part is counted

#### Scenario: Back at once
- **WHEN** that customer goes back to A at once instead
- **THEN** the cover paid on A is kept and not counted as unused

#### Scenario: Back to a former plan
- **WHEN** a customer goes from plan A to B and back to A
- **THEN** the first subscription is used again and keeps its history

#### Scenario: Two changes before paying
- **WHEN** a customer goes from A to B to C without paying for B
- **THEN** cover on C starts after the cover paid on A

#### Scenario: Refused changes
- **WHEN** the new plan has another currency, does not accept this customer, or is already active for them
- **THEN** the change is refused and nothing is modified

#### Scenario: Old pay link
- **WHEN** a customer opens a pay link for the plan they left
- **THEN** no payment can be started, and the page says that the plan has changed

#### Scenario: Form opened before the change
- **WHEN** a customer opens the pay form, staff change the plan, and the customer then sends the form
- **THEN** it is refused with the same message, no payment is created and the provider is not called

### Requirement: The former plan stays closed
The system SHALL refuse to reactivate a plan the customer left while the plan they moved to is active.

#### Scenario: Recording a payment on it
- **WHEN** a customer moved from plan A to plan B and staff record a payment on A
- **THEN** it is refused, nothing is stored, and the message says to use Change plan

#### Scenario: Resuming it
- **WHEN** staff press Resume on A while B is active
- **THEN** it is refused, A stays cancelled, and the message says to use Change plan

#### Scenario: Payment started before the change
- **WHEN** a payment on A was created before the change and is confirmed after it
- **THEN** its cover is given and A stays cancelled

### Requirement: Reminders after a change
The system SHALL remind a customer who changed plan and has not paid for the new one before the old cover ends.

#### Scenario: Cover about to end
- **WHEN** the old cover ends within the reminder days
- **THEN** `CoverageExpiring` fires once, with the new subscription

### Requirement: Asking about a subscription
The system SHALL offer each question about a subscription both as a method and as a query scope, with the same answer.

#### Scenario: Same answer
- **WHEN** a method and its scope are used on the same subscriptions
- **THEN** they select the same ones on SQLite, MySQL and PostgreSQL

### Requirement: Rights
The system SHALL show and run these actions only for users with `billing.manage-subscriptions`.

#### Scenario: Not defined by the app
- **WHEN** the app defines `billing.manage` but not `billing.manage-subscriptions`
- **THEN** a user gets the same answer for both

#### Scenario: Without the right
- **WHEN** a user without it opens a subscription
- **THEN** none of the four actions is available
