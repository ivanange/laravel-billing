# Spec Delta

## Purpose

Taking an in-person card payment through Stripe Terminal, in test mode only.

## ADDED Requirements

### Requirement: Test mode only
The system SHALL refuse to use the Stripe in-person provider with anything but a Stripe test key, and MUST NOT accept an answer or webhook about a live payment.

#### Scenario: Live key
- **WHEN** the gateway holds a live secret key
- **THEN** the operation is refused and no request is sent to Stripe

#### Scenario: Production environment
- **WHEN** the app runs in the `production` environment
- **THEN** every operation is refused and no request is sent to Stripe
- **AND** a webhook is rejected and the payment does not change

#### Scenario: Live event
- **WHEN** a correctly signed webhook says it is about a live payment
- **THEN** it is rejected and the payment does not change

### Requirement: Charging a card
The system SHALL create one Stripe charge per payment reference, for the stored amount and currency, and SHALL give the device only what it needs to collect the card.

#### Scenario: Charge is started
- **WHEN** an in-person payment starts on a Stripe gateway
- **THEN** Stripe receives the stored amount and currency with an idempotency key made from the reference
- **AND** the device data contains the client secret and never the secret key

#### Scenario: Currency Stripe counts differently
- **WHEN** the payment is in ISK or UGX
- **THEN** it is refused and no request is sent to Stripe

### Requirement: Reading the outcome
The system SHALL treat a charge as paid only when Stripe reports it as succeeded, using the amount actually received.

#### Scenario: Not tried yet
- **WHEN** Stripe is waiting for a card and no attempt has failed
- **THEN** the payment stays pending

#### Scenario: Declined
- **WHEN** Stripe is waiting for a card after a failed attempt
- **THEN** the payment is failed as declined

#### Scenario: Cancel arrives too late
- **WHEN** a cancel is refused because the card was already charged
- **THEN** the payment is confirmed

### Requirement: Stripe webhooks
The system SHALL accept a Stripe webhook only with a valid and recent signature made with the gateway's own secret.

#### Scenario: Valid signature
- **WHEN** a success event arrives with a valid, recent signature
- **THEN** the payment is confirmed

#### Scenario: Wrong or old signature
- **WHEN** the signature does not match, or its time is more than five minutes away
- **THEN** the webhook is rejected and the payment does not change

### Requirement: Stripe refunds
The system SHALL refund through Stripe and SHALL leave the refund in progress whenever Stripe's answer does not settle it.

#### Scenario: Unclear answer
- **WHEN** Stripe does not answer, or reports the refund as pending
- **THEN** the payment stays in "refund in progress" until a person settles it

#### Scenario: Refused
- **WHEN** Stripe refuses the refund
- **THEN** the payment is confirmed again
