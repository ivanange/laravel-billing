# Spec Delta

## Purpose

UUID and ULID keys on a new install.

## ADDED Requirements

### Requirement: Key types
On a new install, the system SHALL create its user, billable and payer columns with the configured key type.

#### Scenario: UUID keys
- **WHEN** users and billables have UUIDs and the package is installed with that setting
- **THEN** recording, confirming, a pay link, a webhook and a refund all work, on SQLite, MySQL and PostgreSQL

#### Scenario: Tampered or foreign id
- **WHEN** a pay link names an id that cannot be a key of that billable
- **THEN** the page answers 404

#### Scenario: Default
- **WHEN** nothing is configured
- **THEN** the tables are the same as today
