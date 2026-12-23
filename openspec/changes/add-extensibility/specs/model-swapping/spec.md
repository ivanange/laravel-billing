# Spec Delta

## Purpose

Replacing the package's models with an app's own.

## ADDED Requirements

### Requirement: Own models
The system SHALL use the model classes named in `billing.models` everywhere it creates, reads or relates records.

#### Scenario: Replaced model
- **WHEN** an app sets its own payment and subscription models and records a payment
- **THEN** services, relations, commands and admin screens all return the app's classes

#### Scenario: Different class name
- **WHEN** the app's subscription model is called `ClubSubscription`
- **THEN** its cover and payments are found as before

#### Scenario: Unsuitable model
- **WHEN** a configured class does not extend the package's model
- **THEN** using it stops with an error that names the config key
