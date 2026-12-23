# Spec Delta

## Purpose

Payments the provider reports as paid, with an amount or currency that differs or cannot be read.

## ADDED Requirements

### Requirement: Opening the check
The system SHALL give a payment the status "Paid, amount to check", and no cover, when a trusted answer says it was paid with another amount or currency, or an amount that cannot be read.

#### Scenario: Unreadable amount
- **WHEN** our status check answers "paid" with an amount we cannot read
- **THEN** the payment is to be checked, `PaymentAmountToCheck` fires once, and `PaymentFailed` does not fire

#### Scenario: Unsigned call
- **WHEN** an unsigned call says "paid" with a wrong amount
- **THEN** only the provider's answer to our own question decides, and without one the payment does not change

#### Scenario: Unsigned call about a known case
- **WHEN** an unsigned call names a payment that is already to be checked, or settled
- **THEN** the provider is not asked again

#### Scenario: Repeated answer
- **WHEN** the provider sends the same wrong amount again
- **THEN** the event does not fire again

#### Scenario: Later clear answer
- **WHEN** a trusted answer then gives the expected amount and currency
- **THEN** the payment is confirmed

### Requirement: Accepting
The system SHALL let staff who may confirm payments accept the amount received, under the same second-person rule.

#### Scenario: Known amount
- **WHEN** 100.00 was expected, 95.00 was reported and staff accept
- **THEN** the payment counts as 95.00, shows 100.00 as expected, and gives the cover

#### Scenario: Unknown amount, second person on
- **WHEN** one person types the amount seen at the provider
- **THEN** that person cannot accept it, and another person with the right can

#### Scenario: Another currency
- **WHEN** the provider reported another currency, or staff say they see another one there
- **THEN** the payment can be closed but not accepted

#### Scenario: Refund after accepting
- **WHEN** a payment accepted at 95.00 is refunded
- **THEN** 95.00 is sent back

### Requirement: Closing
The system SHALL let staff who may void payments close the check with a note, without cover and without sending money.

#### Scenario: Closed
- **WHEN** staff close it with a note
- **THEN** the payment is void, with who, when and the note, and is in no total

### Requirement: What people see
The system SHALL alert staff, and SHALL NOT tell the customer that the payment failed.

#### Scenario: Staff
- **WHEN** a payment is to be checked
- **THEN** the menu badge counts it, and its page shows the expected and the reported amount

#### Scenario: Customer
- **WHEN** the customer opens the return page, or a pay link for the same plan
- **THEN** they read that the payment was received and the amount is being checked, and no new payment is offered

#### Scenario: Form already open
- **WHEN** they submit a payment form opened earlier
- **THEN** it is refused before anything is sent to the provider

### Requirement: Payments already failed
The system SHALL leave payments that failed for this reason before the update unchanged until staff act.

#### Scenario: Update
- **WHEN** the app is updated, or a webhook repeats the wrong amount
- **THEN** those payments stay Failed

#### Scenario: Asked again
- **WHEN** staff ask the provider again about one of them and it answers "paid" with a wrong amount
- **THEN** that payment is to be checked
