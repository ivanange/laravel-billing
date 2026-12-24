# Upgrading

## From 0.2 to 0.3

The rest of what changed is in the [changelog](CHANGELOG.md).

### Before you deploy

On Laravel 12, update to 12.29 or later first.

1. **Receipts.** Every confirmed payment above zero now gets a receipt number. Ask your accountant which format and seller details you need, then set `billing.receipts`. If you published the config file, add this section to it. For PDF files, run `composer require dompdf/dompdf`.
2. **Table names.** The tables are renamed from `billing_*` to `tally_*`. Update any code, test, report or raw query of yours that names one of these tables: `billing_gateway_instances`, `billing_calendars`, `billing_calendar_periods`, `billing_plans`, `billing_plan_prices`, `billing_subscriptions`, `billing_coverage_periods`, `billing_payments`, `billing_payment_allocations`. Code that uses the package's models needs no change. The config file, routes, abilities and commands keep their names.
3. **Payment statuses.** Add `PaymentStatus::AmountToCheck` to any `match` on `PaymentStatus`. A payment with a wrong amount no longer fires `PaymentFailed` or gets the reason `amount_mismatch`: listen for `PaymentAmountToCheck`. The old reason stays for payments that already have it.
4. **Reminders.** If you send your own from `paid_until`, use `$subscription->coverEndsOn()`: just after a plan change, `paid_until` is empty on the new subscription.
5. **Cancelling.** If your code sets a subscription's status to `cancelled` itself, use `SubscriptionManager::cancel()`.
6. **Abilities.** `billing.manage-subscriptions` is new. It gives the same answer as `billing.manage` until you define it.
7. **Published files.** Anything you published stays as it was, so bring it up to date:
   - Migrations: `php artisan vendor:publish --tag=billing-migrations --force`.
   - Pay views: publish them again with `--tag=billing-views --force`. `pay/show` now receives `notice` instead of `checking`, `pay/result` receives `receiptUrl` and has a message for an amount to check.
   - Language files: add the new keys and move the renamed ones (`failure.*` to `enums.failure_reason.*`, `ui.payment.awaiting_badge` to `ui.payment.attention_badge`), or publish them again with `--tag=billing-lang --force`.

   `--force` overwrites your copies, so carry over your own changes.
8. **Constructors.** If you build or extend `PaymentConfirmer`, `PaymentRefunder` or `OnlineCheckout`, check their parameters. Code that gets them from the container needs no change.
9. **Refunds.** Call `PaymentRefunder::refund()` outside your own database transactions; inside one it is refused.

### Deploying

1. Back up the database.
2. Turn on maintenance mode: the new code does not work with the old table names, nor the old code with the new ones.
3. Deploy the code and run `php artisan migrate`. It renames the tables and adds empty columns; no row is lost. On MySQL each foreign key is rebuilt, which takes longer on large tables.
4. To give a receipt to the payments you already have, run `php artisan billing:issue-receipts` before you turn maintenance mode off. A payment confirmed before this command runs takes the next free number, ahead of older payments.
5. Turn off maintenance mode.

### Afterwards

Payments that failed earlier because of a wrong amount stay failed. Filter the payments list by the reason "The provider reported a different amount or currency", then use **Ask the provider again** on each one.

### Going back

Roll back this release's migrations, then deploy the previous version. Rolling back deletes what the new columns hold, receipt numbers included.
