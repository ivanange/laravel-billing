# Design

## Decisions

### 1. The fake gateway

`Billing::fake()` registers a `fake` provider, creates an active gateway and returns an object to steer it:

```php
$billing = Billing::fake();
$billing->declines();
// … the customer pays through the app's own screen …
$billing->assertCharged(1500, 'GHS');
```

- **Outcomes**: `succeeds()` (the default), `declines()`, `staysPending()`, `failsRefund()`. `reports($amount, $currency)` makes the provider report another amount, to test "Paid, amount to check".
- **Checks**: `assertCharged`, `assertNothingCharged`, `assertRefunded`.
- **`webhook($payment)`** gives a signed request, sent through the real webhook route.

It implements the same contracts as a real provider (`ChargesOnce`, `SignsWebhooks`, `Refunds`), so the package's own code runs unchanged. It throws outside the `testing` environment, when it is created and again when it is used, so a gateway row left in a database cannot take payments.

### 2. Factories

In `database/factories`, for the nine models. They use fixed values and do not need Faker, which an app may not have. They build the app's own class when a model is replaced through `billing.models`.

A factory writes rows without going through the services, so a state must leave consistent rows. `Subscription::factory()->paidUntil($date)` therefore also creates the confirmed payment, its allocation and its period. For anything else the README recommends the real services with `Billing::fake()`.

### 3. The install command

It never overwrites a published file unless `--force` is given. Without a terminal it publishes only the configuration and asks nothing. It does not run migrations.

### 4. CI

- PHP 8.5 with Laravel 13.
- One job with `--prefer-lowest --prefer-stable` on PHP 8.3 and Laravel 12, to show that the minimum versions in `composer.json` are true. If they are not, they are raised, and the changelog says so.
- A nightly run on `main`. It catches a dependency's new release breaking the package.

## Risks

- **A fake can drift from real providers.** It is run through the same tests as the existing online drivers where they apply. It does not replace the sandbox tests in `tests/Live`.
- **Factories become public API.** Their names and states are kept stable from this release on.
