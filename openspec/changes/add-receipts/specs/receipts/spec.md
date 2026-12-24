# Spec Delta

## Purpose

Giving a customer lasting proof of what they paid.

## ADDED Requirements

### Requirement: One number per confirmed payment
The system SHALL give each confirmed payment above zero one receipt number, unique and without a gap in its series.

#### Scenario: Same moment
- **WHEN** two payments are confirmed at the same moment
- **THEN** they get two consecutive numbers

#### Scenario: Confirmation fails
- **WHEN** a confirmation is rolled back
- **THEN** its number goes to the next payment confirmed

#### Scenario: New year
- **WHEN** the format contains the year and the first payment of a new year is confirmed
- **THEN** its number starts again at 1

#### Scenario: Customer or plan deleted
- **WHEN** a payment is confirmed after its customer or plan was deleted
- **THEN** it is confirmed, and its receipt is issued with what is known

#### Scenario: Free cover
- **WHEN** a payment of zero is confirmed
- **THEN** it gets no receipt and uses no number

### Requirement: A receipt does not change
The system SHALL keep what a receipt says as it was when issued, except for the payment's status.

#### Scenario: Renamed plan or cover ended early
- **WHEN** the plan is renamed or the cover is ended early after the receipt was issued
- **THEN** the receipt still shows the old name and the dates that were paid for

#### Scenario: Refunded
- **WHEN** the payment is refunded or voided
- **THEN** the receipt keeps its number and says so

### Requirement: Who can see it
The system SHALL show a receipt only through a signed link that has not expired.

#### Scenario: Another payment's number
- **WHEN** a signed-in customer changes the payment number in the address
- **THEN** access is refused

#### Scenario: Staff
- **WHEN** a user allowed to view the payment opens its receipt in Filament
- **THEN** a link that lasts five minutes is opened, and a user without that right gets none

#### Scenario: Opening the pay result page again
- **WHEN** the payer opens the page after payment again, 20 days after the receipt was issued
- **THEN** its link still ends 30 days after the issue date, and after that day the page shows no link

#### Scenario: Link changed or expired
- **WHEN** the link was altered or its end date has passed
- **THEN** access is refused

### Requirement: PDF is optional
The system SHALL work without a PDF library.

#### Scenario: Not installed
- **WHEN** no renderer is available
- **THEN** the page works, the PDF address gives a 404, and no PDF button is shown

### Requirement: Email
The system SHALL email the payer only when the app has turned it on.

#### Scenario: Mail server down
- **WHEN** the email cannot be sent
- **THEN** the payment stays confirmed

### Requirement: Earlier payments
The system SHALL offer a command that numbers payments confirmed before the update, in order of confirmation.

#### Scenario: Run twice
- **WHEN** the command runs again
- **THEN** no payment gets a second number and no email is sent
