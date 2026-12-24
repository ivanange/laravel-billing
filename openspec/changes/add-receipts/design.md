# Design

## Decisions

### 1. What is stored

New columns on payments: `receipt_number` (unique), `receipt_issued_at`, and `receipt` (JSON), which holds what the receipt says:

- the seller, as configured that day;
- the payer's name, and for each person covered: name, plan, price label, first and last day, and amount;
- the total, currency, method, reference and payment date.

If the customer or the plan was deleted, the receipt is issued with what is known: names that cannot be found are left out. A missing record never makes a confirmation fail.

Labels such as "Total" are not stored, so the receipt can be shown in another language. The **status is read live**: a refunded or voided payment keeps its number and its receipt says "Refunded on …" or "Void".

### 2. Numbering

A new table `tally_sequences` has a unique `key` and the `next` number. `ReceiptNumberer` creates the row if needed, locks it, and takes the number inside the transaction that confirms the payment. If that transaction fails, the number is given back, so there is no gap.

- The format is `billing.receipts.number_format`, by default `RCT-{year}-{seq:6}`. A format without `{seq}` is refused.
- When the format has `{year}`, each year has its own sequence. The year is that of the confirmation, in the app's timezone.
- There is one series per installation.

The sequence is locked last, after the payment and the subscriptions, so confirmations wait for each other only for that last moment. An app that confirms many payments inside one transaction of its own holds the lock until it commits, and could meet a deadlock, which the database ends by refusing one side. The README advises one transaction per payment.

### 3. Payments confirmed earlier

`billing:issue-receipts` goes through confirmed and refunded payments without a number, in order of confirmation, one transaction each. It can be stopped and run again. For these payments the receipt is built from today's records, since nothing older was kept; a period that was cut shows its original end. Voided payments are skipped.

### 4. Showing it

- There is one address, `GET billing/receipts/{payment}`, and its PDF. Both need a valid signature that has not expired. These pages are not cached and ask search engines not to index them.
- **Staff**: the Filament action checks `billing.view` on that payment, then opens a link that lasts five minutes.
- **Payer**: `ReceiptLinks::make($payment)` gives a link that ends 30 days after `receipt_issued_at` (`billing.receipts.link_days`), and nothing once that day has passed. The pay result page and the email use it, so opening the page again does not extend it. When a payer asks again later, staff can make a new link on purpose, with "Copy the payer's link".
- A payment without a receipt gives a 404. So does the PDF when no renderer is installed, and the button is then hidden.

`ReceiptRenderer` turns a receipt into a PDF. The default uses dompdf with remote files off and file access limited to the package's views. The logo is a local file, checked to be an image and embedded. An app can supply its own renderer or publish the view.

### 5. The email

With `billing.receipts.notify_payer` on, a queued notification with the payer's link is sent after `PaymentConfirmed`, in the payer's preferred language. It is sent only if the payer can be notified and has an email address. A mail failure cannot undo or block the payment. `billing:issue-receipts` sends nothing.

SMS stays with the app, which can listen for `PaymentConfirmed` and use `ReceiptLinks`.

## Risks

- **A receipt keeps a person's name** after they are renamed or deleted. An app that must erase someone also has to clear the `receipt` column; the README says so.
- **A busy installation confirms payments one after the other** at the numbering step. That is the price of having no gap.
- **Rules on receipts differ by country.** The package gives a clean series and the seller's details. Whether that is enough is for the seller to check.
