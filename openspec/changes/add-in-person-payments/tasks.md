# Tasks

## 1. Contract

- [x] 1.1 Add the two capability interfaces and their data objects
- [x] 1.2 Tell in-person payments apart from online ones on the payment model

## 2. Flow

- [x] 2.1 Share the checkout checks, pending payment and start failure between online and in-person checkout
- [x] 2.2 Add the in-person service: open device, start, refresh, cancel
- [x] 2.3 Record a cancelled payment with its own reason, translated in English, French and German
- [x] 2.4 Check in-person payments in the reconcile command
- [x] 2.5 Hide in-person-only gateways on the pay link page and show the provider id on the payment screen

## 3. Fake provider

- [x] 3.1 Add the fake provider and the scriptable terminal
- [x] 3.2 Refuse test-only providers outside the testing environment

## 4. Tests and documentation

- [x] 4.1 Cover approval, decline, retry, cancel, timeout, mismatch, late, duplicate and out-of-order webhooks, refund and reconciliation
- [ ] 4.2 Document the flow and the fake in the README
- [ ] 4.3 Add the in-person exception to ROADMAP.md and docs/DESIGN.md, leaving the online exclusion unchanged
