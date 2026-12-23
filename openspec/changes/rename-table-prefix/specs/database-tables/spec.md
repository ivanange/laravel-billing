# Spec Delta

## Purpose

What the package's database tables are called, and how an existing install moves to those names.

## ADDED Requirements

### Requirement: Table names
Every table of the package SHALL start with `tally_`. A new install MUST NOT create, change or remove a table that starts with `billing_`.

#### Scenario: App with its own billing tables
- **WHEN** the package is installed in an app that has its own `billing_payments` table
- **THEN** the install succeeds and the app's table and rows are unchanged

### Requirement: Upgrading keeps the data
The system SHALL rename the tables of an existing install without losing or changing a row or a link between rows.

#### Scenario: Upgrade from v0.2.0
- **WHEN** an install of v0.2.0 with rows in every table is migrated
- **THEN** the same rows are in the `tally_*` tables and no `billing_*` table is left
- **AND** its columns, index names and foreign key names are those of a new install

#### Scenario: Published migrations
- **WHEN** an app that published the v0.2.0 migrations sets up a new database
- **THEN** its own copies create the `billing_*` tables and the new migration renames them

#### Scenario: Name already taken
- **WHEN** the app already has a table with one of the new names
- **THEN** the migration stops with an error and nothing has been renamed

#### Scenario: Interrupted
- **WHEN** the migration stopped halfway and is run again
- **THEN** it finishes and no row is lost

### Requirement: Going back
The system SHALL restore the previous table names, with every row, when the migration is rolled back.

#### Scenario: Rollback
- **WHEN** the rename is rolled back
- **THEN** the same rows are in the `billing_*` tables
