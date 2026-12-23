# Spec Delta

## Purpose

What the app is told about incoming webhooks.

## ADDED Requirements

### Requirement: Webhook events
The system SHALL fire `WebhookReceived` for every webhook its driver accepts and `WebhookHandled` for every one that was applied to a payment, after the payment is settled.

#### Scenario: Ignored event
- **WHEN** a correctly signed webhook is about something the package ignores
- **THEN** only `WebhookReceived` fires

#### Scenario: Bad signature
- **WHEN** a webhook's signature is wrong
- **THEN** neither event fires

#### Scenario: Failing listener
- **WHEN** an app's listener throws an error
- **THEN** the payment is already settled, and the repeated webhook does not settle it twice

### Requirement: Signed or not
`WebhookReceived` SHALL say whether the driver checked a signature. A driver that does not declare it MUST count as unsigned.

#### Scenario: Hubtel
- **WHEN** a Hubtel webhook arrives
- **THEN** the event says it is not signed
