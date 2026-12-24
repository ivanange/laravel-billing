# ivanange/laravel-billing

Billing for Laravel apps that sell **time-based cover** (SMS subscriptions, school terms, memberships) and are often paid **offline**: cash to an agent, mobile money to a merchant number, bank transfer.

- **Any model can be billed**: implement `Billable` and use `HasBilling`.
- **Flexible periods**: a duration (day, week, month, quarter, year × n), a custom date range, or named calendar periods (school terms, seasons).
- **Gateway instances**: several configured accounts of one provider, one active per provider for new payments. Old payments always keep their own instance.
- **Offline payments**: record → (optional maker-checker) confirm → void with reason. Nothing is deleted.
- **Group payments**: one payment covering many billables.
- **Filament 5 plugin**: payments, subscriptions, plans with price presets, calendars, gateways, a *Record payment* action and a *Paid cover* relation manager.
- **Translations** in English, French and German (`billing::billing.*`).

- **Online payments** through [Omnipay](https://github.com/thephpleague/omnipay) drivers (Paystack: cards and Ghana mobile money), with signed webhooks, a self-service pay link and reconciliation. See `docs/DESIGN.md` §12.

## Install

```bash
composer require ivanange/laravel-billing
php artisan billing:install   # publishes config/billing.php and shows the next steps
php artisan migrate
```

Moving from an earlier version? See [UPGRADE.md](UPGRADE.md).

If your users or billables have UUID or ULID keys, set that before you migrate: see [UUID or ULID keys](#uuid-or-ulid-keys).

```php
use Ivanange\Billing\Concerns\HasBilling;
use Ivanange\Billing\Contracts\Billable;

class Farmer extends Model implements Billable
{
    use HasBilling;
}

Farmer::query()->covered()->get();          // paid up today (grace days included)
$farmer->isCovered(now()->addWeek());
$farmer->paidUntil();
```

Filament:

```php
$panel->plugin(BillingPlugin::make()->billables([Farmer::class => 'Farmers']));

// In your billable resource:
RecordPaymentAction::make();               // row or header action
RecordGroupPaymentBulkAction::make();      // bulk action
CoveragePeriodsRelationManager::class;     // in getRelations()
```

Each resource can be switched off: `->payments(false)`, `->subscriptions(false)`, `->plans(false)`, `->calendars(false)`, `->gatewayInstances(false)`.

**Paid by.** The record form can name a payer among the `billables()` types (a parent paying for a child, a co-operative for its members); left empty, each billable pays for itself. The picker searches a `name` column, or the columns you set with `->billableSearchColumns([Farmer::class => ['name', 'phone']])`, and the key. Which records it may offer:

- `->payerQueryUsing(fn (Builder $query, string $class) => $query->where('team_id', auth()->user()->team_id))` limits search and submit alike. Use it in any multi-tenant app that does not use Filament tenancy.
- In a Filament tenant panel, a payer model with a resource on the panel gets that resource's query and tenant scope (`scopeToTenant(false)` opts out). A model without a resource is scoped through the panel's ownership relationship (e.g. `team()`); if it has none, the picker offers nobody of that type until `payerQueryUsing()` says who.
- Each record must also pass `billing.record`, which receives it as its argument.

The package knows only Filament's tenancy, your model's global scopes, `payerQueryUsing()` and `billing.record`. A tenant rule your app enforces anywhere else (its own controllers, a resource on another panel) does not reach the picker until you add it to one of these.

Proofs of payment must be JPEG, PNG, WebP or PDF up to 5 MB. The type is read from the file's content, not its name or the browser's word, and the file is stored server-side as `<ULID>.<ext>`.

Schedule the daily check, which fires `CoverageExpiring` and `CoverageLapsed` once per cover end:

```php
Schedule::command('billing:check-coverage')->dailyAt('08:00');
```

## Recording a payment in code

```php
app(PaymentRecorder::class)->record(new PaymentDraft(
    billables: [$farmer],
    plan: $plan,
    term: new DurationTerm(DurationUnit::Month, 3),
    gateway: $cashOffice,
    method: OfflineProvider::CASH,
    amountPerBillable: 1500,            // minor units (pesewas)
    reference: 'RCPT-0042',
), auth()->user());
```

Rules enforced by the service: an active gateway that offers the method and currency, the plan accepts the billable, no overlapping cover (unless `allowOverlap`), no duplicate reference per gateway, required reference or proof when the gateway asks for it, and amount 0 only for `complimentary`.

## Online payments (Paystack)

```bash
composer require omnipay/common paystackhq/omnipay-paystack
```

```php
// config/billing.php
'providers' => [OfflineProvider::class, PaystackProvider::class],
```

1. **Create the gateway.** In Filament, add a gateway with the *Paystack* provider. Paste the secret key (stored encrypted) and tick the methods (card, mobile money, bank transfer).
2. **Point Paystack's webhook at that gateway.** Under Paystack → Settings → API Keys & Webhooks, set the URL to `https://your-app/billing/webhooks/{gateway id}`. Each gateway has its own URL, and its signature is checked with that gateway's own key.
3. **Send pay links.** Use `PayLinkAction::make()` on your billable resource, or `app(PayLinks::class)->make($billable, $plan, $price)`. The payer gets a signed, expiring page: they pick a method, pay on Paystack and come back. The return page asks Paystack for the result; the page's query string is never trusted.
4. **Schedule the reconciliation.** It catches payments whose callback and webhook never arrived:

   ```php
   Schedule::command('billing:reconcile-payments')->everyFifteenMinutes();
   ```

**How an online payment progresses.** It starts as `pending`, with no cover yet. It becomes `confirmed` only once the provider confirms the same reference, amount and currency; that is when the cover is created. If the provider says it was paid but with another amount or currency, or an amount that cannot be read, it becomes `amount_to_check` (see below). Otherwise it ends `failed` (declined or abandoned). When the abandon window ends and the last check with the provider errored (outage, IP not whitelisted) or its answer did not name the payment, it ends `failed` with the reason `unverifiable`: it may really have been paid, so check those with the provider (the payments list filters by failure reason); a later success still confirms it. A confirmed payment can then be `refunded`. If the provider does not answer a refund clearly (timeout, server error, an accepted-but-unconfirmed answer), the payment stays `refunding` until someone checks with the provider and settles it with the **Settle stuck refund** action in Filament (needs `billing.refund`) or `PaymentRefunder::resolveStuck()`; this is refused until the refund call can no longer be running (`billing.online.http_timeout` plus a minute). Call `PaymentRefunder::refund()` outside any database transaction: inside one it refuses before contacting the provider, because a rollback would make a refunded payment look paid again. Refunds in progress count in the payments navigation badge. Duplicate webhooks and callback/webhook races confirm a payment only once.

**Paid, amount to check.** The customer has paid, but not the amount asked for, so the payment gives no cover until staff decide. It counts in the navigation badge, and the customer reads "We received your payment. We are checking the amount." No new online payment for the same plan can start meanwhile.

- **Accept amount** (needs `billing.confirm`) records the amount received as `amount`, keeps the one asked for in `expected_amount`, and gives the full period that was chosen. When the provider's amount could not be read, staff type what its dashboard shows. With `confirmation.second_person` on, someone else must then accept the typed amount.
- **Close without cover** (needs `billing.void`) voids the payment with a note. It sends no money back: refund it at the provider first if you need to. A payment in another currency can only be closed.
- In code: `AmountChecker::accept()` and `PaymentVoider::void()`. Listen for `PaymentAmountToCheck` to alert your staff.

Only the provider's signed webhook, or its own answer when the package asks it, can open this check. An unsigned webhook call only makes the package ask.

**HTTP calls.** Calls to providers go through Laravel's `Http` client, so `Http::fake()` works in your tests.

### NotchPay (Cameroon) and Hubtel (Ghana)

These drivers are built in; only `omnipay/common` is needed. Register `NotchPayProvider::class` and/or `HubtelProvider::class` in `billing.providers`.

- **NotchPay.** Enter the public key, the private key (needed only for refunds) and the webhook *hash key*. Point NotchPay's webhook at `/billing/webhooks/{gateway id}`. Payers enter their phone number and pay with MTN MoMo or Orange Money, in XAF.
- **Hubtel.** Enter the API ID and API key, and set the merchant (collection) account number. **Ask Hubtel to whitelist your server IPs**: the status API that confirms payments rejects other IPs. Hubtel callbacks are unsigned, so the package only treats them as a cue to re-check the status with Hubtel.

**Your own transactions.** When the database refuses a transaction because of another one at the same moment, the package starts its own again. Inside a transaction of yours it cannot, because your work was undone too. Let Laravel start yours again:

```php
DB::transaction(fn () => app(PaymentRecorder::class)->record($draft, $user), attempts: 10);
```

This matters most on MariaDB 11.6.2 or later, which refuses more often by default. Your closure may run several times, so do not send anything or call a provider in it.

**Rate limits** for webhooks and pay pages are keyed by client IP. Behind a load balancer, configure Laravel's trusted proxies so `$request->ip()` is the real client.

**Refund events.** Refunds started from the provider's dashboard are not synced yet; refund from Filament instead.

**Live sandbox tests** (each is skipped unless its keys are set):
- Paystack: `PAYSTACK_TEST_SECRET=sk_test_…`
- NotchPay: `NOTCHPAY_TEST_PUBLIC_KEY=pk_test_…`
- Stripe Terminal: `STRIPE_TEST_SECRET=sk_test_…`, and `STRIPE_TEST_CURRENCY` (default `usd`; use your account's own, `cad` in Canada)
- Hubtel: `HUBTEL_TEST_API_ID`, `HUBTEL_TEST_API_KEY`, `HUBTEL_TEST_ACCOUNT`. Hubtel has no public sandbox, so this creates a real, unpaid checkout.

Run them with `vendor/bin/phpunit tests/Live`.

## In-person payments

For a card tapped or inserted at a desk. The package has the contract, the service and a fake terminal for tests; **the only real provider is a Stripe Terminal proof of concept, in test mode**. Your own provider implements `PaymentProvider` and `ChargesInPerson`, plus `CancelsInPerson`, `Refunds` and `ReceivesWebhooks` if the provider supports them.

```php
$checkout = app(InPersonCheckout::class);

$session = $checkout->openDevice($gateway, new DeviceRequest(location: 'loc_1')); // what the device needs to connect
$started = $checkout->start($checkoutRequest, deviceId: 'reader_1');              // creates the pending payment
// Hand $started->clientData to the device. $started->reference finds the payment.

$checkout->refresh($payment); // ask the provider for the outcome
$checkout->cancel($payment);  // stop waiting; if the card was charged first, the payment is confirmed instead
```

The device never decides the outcome: a payment is confirmed only when the provider reports the same reference, amount and currency. The webhook and `billing:reconcile-payments` work as they do online. A declined card can be tried again on the same payment. After a timeout the outcome is unknown and the payment stays `pending`: call `refresh()` before trying the card again.

**Stripe Terminal (test mode only).** Add `StripeTerminalProvider::class` to `billing.providers` and create a gateway with a test key and the webhook's signing secret. Send these events to its webhook URL: `payment_intent.succeeded`, `payment_intent.payment_failed`, `payment_intent.canceled`.

- `openDevice()` returns `connection_token` and `location`; `start()` returns `payment_intent` and `client_secret`. Your mobile app passes them to Stripe's SDK.
- Live keys are refused, and so is everything when the app's environment is `production`. An environment with another name is not recognised as production: do not register the provider there.
- Not supported: Interac (Canadian debit cards), ISK and UGX.
- It has only been tested with faked HTTP, not against Stripe.

**Testing your app.** `FakeTerminal` needs no network and is refused outside the `testing` environment:

```php
$terminal = FakeTerminal::install();
// Create a gateway with the provider FakeInPersonProvider::key(), a `webhook_secret`
// credential and the method FakeInPersonProvider::CARD_PRESENT, then start a payment.

$terminal->approve($payment);      // or decline(), timeOut(), failToAnswer(); failToStart() before starting
$webhook = $terminal->webhook($gateway, $payment);
$terminal->send($webhook);         // send it late, twice or out of order
```

## Cancelling, resuming and changing plan

Four actions on the subscriptions list, also available in code:

```php
$subscriptions = app(SubscriptionManager::class);

$subscriptions->cancel($subscription, 'Moved away', $user);    // paid cover runs to its end, reminders stop
$subscriptions->cancelNow($subscription, 'Fraud', $user);      // cover ends today, grace included
$subscriptions->resume($subscription);
$new = $subscriptions->changePlan($subscription, $pro);        // continues where the current cover ends
$new = $subscriptions->changePlan($subscription, $pro, now: true); // the current cover ends today
```

- None of them sends money back. Refund the payment separately.
- A cancelled subscription resumes by itself when a payment made after the cancellation is confirmed.
- After a plan change the customer has no cover on the new plan until they pay for it. The plan they left is closed: no payment can be recorded or started on it, and old pay links say that the plan has changed.
- "Now" ends the cover that is running, even when it was paid on a former plan and the current one is not paid yet. Cover already paid on the plan the customer goes back to is kept.
- With `now: true`, `SubscriptionSwitched::$unusedAmount` gives what was paid for the days cut, in minor units. The package credits nothing itself.
- In your own reminders use `$subscription->coverEndsOn()`. Just after a plan change `paid_until` is still empty, and `coverEndsOn()` gives the end of the cover being continued.

Each question below is a method and a query scope, with the same answer: `active`, `cancelled`, `covered($on)`, `onGracePeriod($on)`, `lapsed($on)`, `ended($on)`, `neverPaid` and `expiringWithin($days)`.

```php
$farmer->subscriptionTo($plan)?->onGracePeriod();
Subscription::query()->expiringWithin(7)->get();
```

## Receipts

Every confirmed payment above zero gets a receipt, with a number such as `RCT-2026-000001`. Numbers follow each other without a gap, and a payment that is later voided or refunded keeps its number; the receipt then says so.

**Before the first real receipt, ask your accountant** which number format and seller details you need, and set them in `billing.receipts`:

```php
'receipts' => [
    'number_format' => 'RCT-{year}-{seq:6}', // {seq} is required; with {year}, numbers restart each year
    'seller' => ['name' => 'Weather Ltd', 'address' => "1 Main St\nAccra", 'tax_number' => 'GH-1', 'logo' => public_path('logo.png')],
    'link_days' => 30,
    'notify_payer' => false,
    // ...
],
```

What a receipt says is stored when it is issued. Renaming a plan or changing the seller later does not change it. The names of the payer and the people covered are stored too: to erase a person, also clear the `receipt` column of their payments.

A receipt opens only through a signed link that expires:

```php
app(ReceiptLinks::class)->make($payment); // the payer's link, or null
```

This link ends 30 days after the receipt was issued, however often you make it. The page shown after an online payment has it too. In the admin, **Receipt** on a payment opens the receipt, or copies a new 30-day link for the payer. Staff need `billing.view` on that payment.

- **PDF:** run `composer require dompdf/dompdf`, or name your own `ReceiptRenderer` in `billing.receipts.renderer`. Without either, receipts are web pages only.
- **Email:** set `notify_payer` to `true` to send the payer a link. The payer model must use Laravel's `Notifiable` and have an email address. The email is queued, so run a queue worker.
- **Earlier payments:** `php artisan billing:issue-receipts` numbers payments confirmed before you had receipts, oldest first. It sends no email and can be run again.

If your code confirms many payments, use one database transaction per payment. The series of numbers stays locked until the transaction ends, so other confirmations wait for it.

## Events

`PaymentRecorded`, `PaymentConfirmed`, `PaymentFailed`, `PaymentAmountToCheck`, `PaymentRefunded`, `PaymentVoided`, `CoverageExtended`, `CoverageExpiring`, `CoverageLapsed`, `GatewayActivated`, `StuckRefundResolved`, `SubscriptionCancelled`, `SubscriptionResumed`, `SubscriptionSwitched`.

Two more follow each provider webhook, once any payment it concerns is settled:

- `WebhookReceived($instance, $payload, $signed)`: a webhook was accepted, including the ones the package ignores. It never fires for a bad signature.
- `WebhookHandled($instance, $payment, $result)`: a webhook was applied to a payment. Providers repeat webhooks, so this can fire more than once for one payment; use `PaymentConfirmed` to act once.

The payload comes from the provider and can hold phone numbers and emails. A queued listener stores it in your jobs table. When `$signed` is `false` (Hubtel), anyone may have sent it: do not act on it. If your listener throws, the provider gets an error and sends the webhook again; the payment is not settled twice. A custom driver that checks a signature implements `SignsWebhooks` instead of `ReceivesWebhooks`.

## Errors

Every rule the package enforces throws a `BillingException`, with a translated message that is safe to show to staff. Five kinds have their own class: `OverlappingCoverage`, `InvalidPaymentTransition`, `RefundNotSupported`, `GatewayNotOffered` and `SubscriptionNotResumable`.

## Amounts

Amounts are stored in minor units and never rounded. `Money::toMinor('12.50', 'GHS')` gives `1250`, or throws when the amount cannot be stored exactly. People may type a point or a comma for decimals. A comma followed by three digits (`1,250`) is refused, because it could mean a thousand; so is `1.250`, unless the currency has three decimals.

To change how amounts are displayed, on admin screens and pay pages alike:

```php
// AppServiceProvider::boot()
Money::formatUsing(fn (int $minor, string $currency, ?string $locale): string => Money::toDecimal($minor, $currency).' '.$currency);
```

## Authorization

Gate abilities `billing.view`, `billing.record`, `billing.confirm`, `billing.void` and `billing.manage` allow any signed-in user unless your app defines them, or you set `billing.authorize_by_default` to `false`.

`billing.manage-subscriptions` covers cancelling, resuming and changing plan. Unless your app defines it, it gives the same answer as `billing.manage`.

`billing.refund` sends money back, so it is **denied** unless your app defines it. `billing.record` receives the billable as its argument (for the record action, each billable recorded for and the payer named; for pay links, the billable), so you can scope per record or tenant. The group bulk action's visibility is checked without one.

## Configuration

Publish with `php artisan vendor:publish --tag=billing-config`:

- `gateways.one_active_per_provider` (default `true`)
- `confirmation.second_person`, for maker-checker (default `false`)
- `reminders.days_before` (default `3`)
- `proofs.disk`, which must be a private disk (default `local`)
- `routes.register`, which turns off a group of routes: `admin` (proof downloads), `pay` (pay links and the return page) or `webhooks`. To replace one, turn it off and register your own route under the same name. A checkout that needs a missing route (`billing.pay.return`, and `billing.webhooks` for Hubtel) is refused before any payment is created, and the admin screens hide links whose route is missing.

### Your own models

```php
// config/billing.php
'models' => [
    'payment' => App\Models\Payment::class, // extends Ivanange\Billing\Models\Payment
],
```

The keys are `subscription`, `payment`, `plan`, `plan_price`, `coverage_period`, `payment_allocation`, `gateway_instance`, `calendar` and `calendar_period`. Services, relations, commands, events and admin screens then return your class. A class that does not extend the package's model stops with an error naming the key.

- Register policies and observers on your own class: Laravel looks them up by class name.
- The package fills only its own columns. Give any column you add a default, or set it in a `creating` hook.
- In your code, `Billing::query('payment')` and `Billing::model('payment')` give the class in use.

### UUID or ULID keys

If your users or billables do not have integer ids, publish the config and set their key types **before the first migration**. The setting is only read when the tables are created; changing it later changes no table.

```php
// config/billing.php
'keys' => [
    'user' => 'uuid',     // who recorded, confirmed, voided or refunded: int, uuid or ulid
    'billable' => 'uuid', // everyone who is billed or pays; null follows Laravel's own default
],
```

All billables and payers share one key type. The package's own tables keep integer ids.

## Testing your app

`Billing::fake()` gives your tests an online gateway that makes no network call. It works only in the `testing` environment.

```php
$billing = Billing::fake();
$price = PlanPrice::factory()->create(); // 15.00 GHS for a month

$link = app(PayLinks::class)->make($farmer, $price->plan, $price);
$this->followingRedirects()->post($link, ['choice' => $billing->choice()])->assertOk();

$billing->assertCharged(1500, 'GHS');
$this->assertTrue($farmer->isCovered());
```

Payments succeed unless you say otherwise: `declines()`, `staysPending()`, `reports(900)` (the provider names another amount) or `failsRefund()`. The choice applies to every charge that is not paid yet, when the customer returns or a webhook arrives:

```php
$billing->staysPending();
// ... the customer pays ...
$billing->succeeds();
$billing->send($billing->webhook($payment)); // signed, through the real route
```

Also `assertNothingCharged()` and `assertRefunded($payment)`. For card readers, use `FakeTerminal::install()`.

Every model has a factory. This one also creates the payment, its receipt and the period:

```php
Subscription::factory()->for($farmer, 'billable')->paidUntil('2026-04-30')->create();
```

Name the relation in `for()`, as in `->for($plan, 'plan')`: Laravel's guess is wrong when your app replaces a model.

Factories write rows directly. To test what happens when someone pays or cancels, use the real services with `Billing::fake()`.

## Tests

```bash
composer install
vendor/bin/phpunit      # unit, feature, Filament panel; live sandbox tests skip without keys
vendor/bin/pint --test
composer analyse        # Larastan level 6
```

The tests need PHP's GD extension. They run on SQLite in memory; to use another database, set Laravel's
`DB_*` variables (the database must exist and be disposable, the tests drop its tables):

```bash
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=billing_test \
DB_USERNAME=billing DB_PASSWORD=secret vendor/bin/phpunit
```

## Roadmap

Released, in progress and planned work: [ROADMAP.md](ROADMAP.md).
