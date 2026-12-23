# Spec Delta

## Purpose

Turning groups of the package's routes off.

## ADDED Requirements

### Requirement: Route switches
The system SHALL register the admin, pay and webhook routes only when their switch in `billing.routes.register` is on. All are on by default.

#### Scenario: Webhooks off
- **WHEN** the webhook switch is off
- **THEN** the webhook URL answers 404 and pay links still work

### Requirement: Missing routes
The system MUST NOT create a payment when a route the checkout needs does not exist.

#### Scenario: Return page missing
- **WHEN** the pay routes are off, the app has not registered its own return page, and a checkout starts
- **THEN** it stops with an error that names the missing route, and no payment is created

#### Scenario: Admin screens
- **WHEN** the route behind a proof or pay link does not exist
- **THEN** the admin screen does not offer that link
