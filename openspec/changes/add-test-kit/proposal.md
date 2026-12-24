# Proposal

## Why

An app that uses the package cannot test its own payment screens without faking each provider's HTTP calls, and must build every record by hand. This is step 4d of `docs/DESIGN.md` §13.5.

## What Changes

1. **`Billing::fake()`**: an online gateway for tests, with no network. The test says what happens (paid, declined, still pending, refund refused) and checks what was charged or refunded.
2. **Factories** for the package's nine models.
3. **`billing:install`**: publishes the configuration, offers to publish the migrations, and prints the lines to add to the scheduler.
4. **`UPGRADE.md`.**
5. **More CI**: PHP 8.5, the lowest supported versions of the dependencies, and a nightly run.

## Changes from DESIGN.md §13.5

- **Already done:** the changelog, and the MySQL and PostgreSQL jobs.
- **The fake works only in the `testing` environment.** The plan refuses it only in production. A staging site with real customers could then mark payments as paid without any money. `FakeTerminal`, the in-person fake, already follows the stricter rule.
- **Upgrade steps move to `UPGRADE.md`**, and the changelog links to it, so they are written once.
- **`SECURITY.md` is left out for now.** It should point to GitHub's private reporting, which is off in this repository.

## Decided in review

- **MariaDB in CI** only if an app runs on it in production.

## Capabilities

### New Capabilities
- `test-kit`: testing an app's billing without a provider.

### Modified Capabilities
None.

## Impact

- **Database**: none.
- **Code**: new classes, one command, and `newFactory()` on the models. No payment code changes.
- **Host apps**: nothing changes until they use it.
