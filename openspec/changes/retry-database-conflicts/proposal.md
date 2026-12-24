# Proposal

## Why

MariaDB has a rule, `innodb_snapshot_isolation`, that is on by default since 11.6.2. When two transactions change the same row, the second one is refused ("Record has changed since last read") instead of waiting. Every confirmation moves the same receipt counter, so two payments confirmed at the same moment meet there, and one of them failed.

## What Changes

1. **Every transaction of the package starts again after such a refusal**, or after a deadlock, up to 10 times.
2. **Work that may run twice is safe to run twice.** Activating a gateway saved nothing on a second run; voiding changed the caller's object before the commit; two log lines could be written several times.
3. **Laravel 12.29 or later is required on 12.x.** Earlier versions do not recognise this error.
4. **CI runs the full suite on MariaDB** 10.11, 11.8 and 12.3.

## Out of scope

- Turning the rule off on a server.
- An app that calls the package inside its own transaction: only the app can start that again. The README says how.

## Capabilities

### New Capabilities
- `database-conflicts`: what happens when the database refuses a transaction because of another one.

### Modified Capabilities
None.

## Impact

- **Database**: none.
- **Code**: a small helper, `Support\Transaction`, used by every service that opens a transaction.
- **Host apps**: Laravel 12 apps need 12.29 or later.
