# Spec Delta

## Purpose

Letting an app test its billing without a provider or the network.

## ADDED Requirements

### Requirement: A gateway for tests
The system SHALL offer a fake online gateway whose outcome the test chooses.

#### Scenario: Paid
- **WHEN** a test pays through the fake with its default outcome
- **THEN** the payment is confirmed, cover is given, and no network call is made

#### Scenario: Another amount
- **WHEN** the fake is told to report a different amount
- **THEN** the payment becomes "Paid, amount to check"

### Requirement: Never outside tests
The system SHALL refuse the fake gateway in any environment other than `testing`.

#### Scenario: Staging
- **WHEN** the fake is created or used in staging or production
- **THEN** it throws and no payment is confirmed

### Requirement: Factories
The system SHALL offer a factory for each model, and its states SHALL leave consistent rows.

#### Scenario: Paid subscription
- **WHEN** a test creates a subscription paid until a date
- **THEN** the customer is covered until that date, and the payment, allocation and period exist

#### Scenario: Replaced model
- **WHEN** the app replaced a model with its own class
- **THEN** the factory builds the app's class

### Requirement: Installing
The system SHALL offer a command that publishes what an app needs without overwriting its files.

#### Scenario: Run twice
- **WHEN** the command runs again without `--force`
- **THEN** no published file changes
