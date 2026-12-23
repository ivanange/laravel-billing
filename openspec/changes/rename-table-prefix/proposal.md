# Proposal

## Why

The package's tables start with `billing_`, and the prefix cannot be configured. An app that already has its own `billing_payments` or `billing_plans` cannot install the package. The prefix becomes `tally_` (decided 2026-12-23), before v0.3.0, because the change costs more with every app that installs the package.

## What Changes

- **BREAKING**: the nine tables are renamed from `billing_*` to `tally_*`. Rows, ids and foreign keys are kept.
- A new install creates the `tally_*` tables directly.
- Only table names change. The config file, routes, abilities, translations, commands and class names keep the word "billing".

## Capabilities

### New Capabilities
- `database-tables`: what the package's tables are called, and how an existing install moves to the new names.

### Modified Capabilities
None.

## Impact

- **Host apps**: any code, test, report or query that names a `billing_*` table must be updated. Code that uses the package's models needs no change.
- **Deployment**: the code and the migration belong together. Between the two, the package looks for tables that do not exist yet, so run the migration in maintenance mode.
