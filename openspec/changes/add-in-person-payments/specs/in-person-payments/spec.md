# Spec Delta

## Purpose

Taking a card payment on a phone or card reader through a payment provider, and recording its result in the same payment records as every other payment.

## ADDED Requirements

### Requirement: Device preparation
The system SHALL let a host app obtain, from the provider of a chosen gateway, the data a device needs to take payments. The system MUST NOT store or log that data.

#### Scenario: Device asks for access
- **WHEN** the host app asks to prepare a device on an active in-person gateway
- **THEN** it receives the provider's device data unchanged
- **AND** nothing is stored

#### Scenario: Gateway cannot be used
- **WHEN** the gateway is inactive or deleted, or its provider does not take in-person payments
- **THEN** the request is refused with a clear reason

### Requirement: Starting an in-person charge
The system SHALL store a pending payment for the plan's price before asking the provider for a charge, and SHALL return the payment reference and the data the device needs. The amount MUST come from the stored price.

#### Scenario: Charge is started
- **WHEN** a valid in-person charge is requested
- **THEN** a pending payment exists with the price's amount and currency and no coverage
- **AND** the caller receives its reference and the device data

#### Scenario: Provider refuses to create the charge
- **WHEN** the provider returns an error while creating the charge
- **THEN** the payment is failed because it could not be started
- **AND** the caller gets an error

#### Scenario: Request is not allowed
- **WHEN** the plan, price, method, currency or gateway does not allow the purchase
- **THEN** the request is refused and no payment is stored

### Requirement: Only the provider decides the outcome
The system SHALL confirm an in-person payment only from the provider's own answer or an authenticated webhook, and only when amount and currency equal the stored payment.

#### Scenario: Approved
- **WHEN** the provider reports the charge as paid with the expected amount and currency
- **THEN** the payment is confirmed and coverage is created once

#### Scenario: Different amount
- **WHEN** the provider reports a different amount or currency
- **THEN** the payment is failed for a mismatch and no coverage is created

#### Scenario: Forged webhook
- **WHEN** a webhook arrives without a valid signature
- **THEN** it is rejected and the payment does not change

### Requirement: Declined cards
The system SHALL record a declined charge as failed, and SHALL still confirm it if the provider later reports that the same charge was paid.

#### Scenario: Card is declined
- **WHEN** the provider reports the charge as declined
- **THEN** the payment is failed as declined and no coverage is created

#### Scenario: Another card is accepted on the same charge
- **WHEN** a declined charge is retried and the provider reports it as paid
- **THEN** the payment is confirmed and coverage is created once

### Requirement: Cancelling
The system SHALL let a host app cancel an unpaid in-person charge when the provider supports it, and SHALL record what the provider answers.

#### Scenario: Cancelled in time
- **WHEN** the provider accepts the cancellation
- **THEN** the payment is failed as cancelled

#### Scenario: Already paid
- **WHEN** the provider answers that the charge was already paid
- **THEN** the payment is confirmed

#### Scenario: Payment given up on
- **WHEN** a payment that failed as declined, abandoned or unverifiable is cancelled and the provider accepts
- **THEN** the charge is closed at the provider and the payment keeps its reason

#### Scenario: Provider cannot cancel
- **WHEN** the provider does not support cancelling
- **THEN** the request is refused with a clear reason and the payment does not change

### Requirement: Unknown outcomes
The system MUST NOT mark a payment as failed because its outcome is unknown at that moment.

#### Scenario: Provider does not answer
- **WHEN** a status check or a cancellation times out or fails
- **THEN** the caller gets an error and the payment stays pending

#### Scenario: Scheduled check resolves it
- **WHEN** the scheduled reconciliation runs and the provider now reports the charge as paid
- **THEN** the payment is confirmed

#### Scenario: Never resolved
- **WHEN** the payment is still unknown after the configured abandon limit
- **THEN** the scheduled reconciliation marks it as abandoned

### Requirement: Late and repeated webhooks
The system SHALL give the same final result whether webhooks arrive late, more than once or out of order.

#### Scenario: Late webhook
- **WHEN** a valid paid webhook arrives after the payment was abandoned
- **THEN** the payment is confirmed

#### Scenario: Same webhook twice
- **WHEN** the same paid webhook arrives twice
- **THEN** the payment is confirmed once and coverage is created once

#### Scenario: Old decline after a payment
- **WHEN** a declined webhook arrives after the payment was confirmed
- **THEN** the payment stays confirmed

### Requirement: Refunds use the existing flow
The system SHALL refund in-person payments through the same refund action as other payments.

#### Scenario: Refund a confirmed payment
- **WHEN** a confirmed in-person payment is refunded and the provider accepts
- **THEN** the payment is refunded and its coverage is voided

### Requirement: Separate from online payment
The system SHALL keep in-person payments out of the hosted online payment pages.

#### Scenario: Pay link page
- **WHEN** a payer opens a pay link and a gateway only works in person
- **THEN** that gateway is not offered

### Requirement: Fake provider for tests
The system SHALL provide a fake in-person provider that needs no account or network and gives the outcome chosen by the test.

#### Scenario: Scripted outcome
- **WHEN** a test chooses approval, decline, cancellation, timeout or a late webhook
- **THEN** the payment goes through the same steps as with a real provider and ends the same way on every run

#### Scenario: Not available in production
- **WHEN** the fake is registered in any environment other than testing
- **THEN** registration fails with an error
- **AND** the fake is not selectable
