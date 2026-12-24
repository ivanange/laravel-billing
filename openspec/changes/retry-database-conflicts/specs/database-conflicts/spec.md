# Spec Delta

## Purpose

Keeping payments correct when the database refuses a transaction because of another one at the same moment.

## ADDED Requirements

### Requirement: Start again after a conflict
The system SHALL run its own transaction again when the database refuses it because of another one, a limited number of times.

#### Scenario: Six confirmations at the same moment
- **WHEN** six payments are confirmed at the same moment
- **THEN** all six are confirmed, with receipt numbers 1 to 6 and no gap

#### Scenario: One result
- **WHEN** a confirmation succeeds on a later try
- **THEN** there is one receipt, one set of periods and one of each event

#### Scenario: Inside the app's transaction
- **WHEN** the app called the package inside its own transaction
- **THEN** the package does not start again and the error reaches the app

#### Scenario: Lock timeout
- **WHEN** the database gave up waiting for a lock
- **THEN** the package does not start again

### Requirement: The provider is never asked twice for one refund
The system SHALL repeat only the recording of a refund, never the call to the provider.

#### Scenario: Conflict while recording a refund
- **WHEN** the provider returned the money and recording it meets a conflict
- **THEN** the refund is recorded on a later try, and the provider was called once

### Requirement: No online payment is lost
The system SHALL leave an online payment pending when every try fails, so reconciliation can confirm it.

#### Scenario: The webhook never got through
- **WHEN** every try fails for a webhook and the provider sends no other
- **THEN** `billing:reconcile-payments` confirms the payment
