# Spec Delta

## Purpose

Named exceptions, amount parsing and display.

## ADDED Requirements

### Requirement: Named exceptions
The system SHALL throw `OverlappingCoverage`, `InvalidPaymentTransition`, `RefundNotSupported` and `GatewayNotOffered` for those errors. Each MUST extend `BillingException` and keep its current message.

#### Scenario: Existing code
- **WHEN** an app catches `BillingException`
- **THEN** it still catches every one of these errors

### Requirement: Exact amounts
The system SHALL convert a typed amount to minor units exactly, or refuse it.

#### Scenario: Large amount
- **WHEN** someone types `90071992547409.93` in a two-decimal currency
- **THEN** the stored amount is `9007199254740993`

#### Scenario: Refused amounts
- **WHEN** the amount is `1e3`, negative, too large, or has too many decimals
- **THEN** it is refused with an error

#### Scenario: Decimal comma
- **WHEN** someone types `12,50` in a two-decimal currency
- **THEN** the stored amount is `1250`, as for `12.50`

#### Scenario: Ambiguous separator
- **WHEN** someone types `1,250`, or `1.250` in a currency without three decimals
- **THEN** it is refused with an error, and never read as another amount

### Requirement: Display format
An app SHALL be able to replace how amounts are displayed, everywhere the package shows one.

#### Scenario: Own format
- **WHEN** an app sets its own format
- **THEN** admin screens and pay pages use it
