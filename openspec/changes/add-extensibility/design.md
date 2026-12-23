# Design

## Decisions

### 1. Three pull requests

One pull request touching about 35 files is hard to review. They are independent except where noted:

1. Webhook events, route switches, exceptions and money.
2. Own models.
3. Key types (after 2, since both change the models).

### 2. Models come from config

`Billing::model('payment')` returns the class and `Billing::query('payment')` a query. The class is checked when it is used: one that does not extend the package's model stops with an error naming the config key. A test fails if code outside `Models/` queries a package model directly, so later steps cannot forget.

Type hints keep naming the package's models. Policies and observers must be registered on the app's own class, because Laravel looks them up by class; the README says so.

### 3. Webhook events never delay a payment

The payment is settled first, then the events fire. If a listener fails, the provider gets an error and sends the webhook again; settling twice is already harmless.

- `WebhookReceived` fires for every webhook the driver accepts, including events we ignore and unknown references. It never fires for a bad signature.
- `WebhookHandled` fires when a payment was found and the settler ran.

`WebhookReceived` carries the provider's payload, which can hold phone numbers and emails. A queued listener stores it in the jobs table. The README warns about both, and says not to trust the payload when `signed` is false (Hubtel).

### 4. Key types

- `billing.keys.user`: `int` (default), `uuid` or `ulid`. It applies to all five "who did it" columns.
- `billing.keys.billable`: the same values. The default, `null`, follows Laravel's own setting (`Schema::morphUsingUuids()`), which the migrations already obey today.

Billables and payers share one type. An app whose students have UUIDs and whose parents have integer ids is not supported.

The setting must not change after installation. Later migrations that add such columns read it too.

### 5. Amounts

A typed amount is read as text: digits, with an optional decimal point or a single comma. Three digits after a comma are refused, since `1,250` may mean a thousand; so are three after a point unless the currency has three decimals. More decimals than the currency allows, a negative amount, exponent form, or an amount too large for the database is refused with an error. It is never rounded.

## Risks

- **A missed model reference** would mix the app's class with ours. → The test in decision 2, and the whole suite run once with all nine models replaced.
- **Models and keys touch the same lines as paused work** on another machine. → This starts from `main`; the paused work is not used.
