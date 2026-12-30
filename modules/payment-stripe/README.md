# liberusoftware/payment-stripe

Stripe adapter for `liberusoftware/payment-core`, built on `stripe/stripe-php` ^23 and implementing `liberusoftware/payment-contracts`. It is the first fully supported Liberu payment gateway.

## Installation

```bash
composer require liberusoftware/payment-core liberusoftware/payment-stripe
php artisan migrate
```

The module manager registers the adapter from `module.json`, and it is disabled by default. Enable the `payment-stripe` module (`config/modules.php` → `enabled`), then configure the gateway. Installing the module alone does not make Stripe available to customers.

## Configuration

In the admin panel (`liberusoftware/payment-core-filament`), enter for each mode:

| Field | Required | Where it comes from |
| --- | --- | --- |
| Secret key | yes | Stripe Dashboard → Developers → API keys (`sk_test_…`, `sk_live_…`) or a restricted key |
| Publishable key | no | Same page (`pk_…`); only needed for Stripe.js or Elements |
| Webhook signing secret | yes | Stripe Dashboard → Developers → Webhooks → the endpoint below (`whsec_…`) |

Or set them in the environment, which overrides the stored values:

```dotenv
PAYMENT_STRIPE_ENABLED=true
PAYMENT_STRIPE_MODE=test
PAYMENT_STRIPE_TEST_SECRET_KEY=sk_test_...
PAYMENT_STRIPE_TEST_WEBHOOK_SECRET=whsec_...
```

The connection test calls the balance endpoint. It reports a rejected key, or a key for the other mode, as unhealthy.

## Webhook endpoint

Create an endpoint at `https://<host>/payments/webhooks/stripe` that sends these events:

- `payment_intent.succeeded`, `payment_intent.payment_failed`, `payment_intent.canceled`, `payment_intent.processing`, `payment_intent.requires_action`, `payment_intent.amount_capturable_updated`
- `charge.refunded`, `charge.dispute.created`
- `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed`, `checkout.session.expired`

Use separate endpoints, each with its own signing secret, for test and live mode.

## What it supports

- PaymentIntents: create, confirm, cancel, capture (partial too), void
- Off-session charges of a saved payment method, used for renewals
- Hosted Stripe Checkout, optionally saving the payment method for later charges
- Refunds, full and partial, with their real status
- SetupIntents and detaching saved payment methods
- Webhook signature verification
- Disputes, settlement transactions, Terminal payments

A declined card is a `Failed` result with the reason in `rawMetadata['failure_message']`, not an exception. Network and API errors other than declines still throw. Payment Core then leaves the payment awaiting an answer, and a retry with the same idempotency key is safe.
