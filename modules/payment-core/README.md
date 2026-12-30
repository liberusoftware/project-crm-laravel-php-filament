# liberusoftware/payment-core

Provider-neutral payment processing for Liberu applications, built over `liberusoftware/payment-contracts`. Gateway adapters such as `liberusoftware/payment-stripe` register with it; applications charge through it and react to its events.

## What it does

| Part | Class |
| --- | --- |
| Gateway registry; adapters register when their module boots | `PaymentGatewayRegistry` |
| Platform gateway configuration: enabled, test or live mode, encrypted credentials, payment methods | `GatewayConfigurationRepository` |
| Which gateways a customer may be offered | `GatewayAvailability` |
| The merchant account an adapter is called with | `MerchantAccountResolver` |
| Connection tests | `GatewayConnectionTester` |
| Idempotent payment ledger: charges, hosted checkout, refunds | `PaymentService`, `Payment` |
| Webhook verification, deduplication and processing | `WebhookProcessor`, `POST /payments/webhooks/{provider}` |

## When a gateway is offered

A gateway is available only when all of these hold:

1. Its module is installed and booted, so its adapter is in the registry.
2. An administrator enabled it, or `PAYMENT_<PROVIDER>_ENABLED` does.
3. Every required credential for the current mode is set.
4. The adapter really performs the operation: `PaymentIntentServiceContract` for a payment, `HostedCheckoutContract` for hosted checkout, vaulting for off-session charges.
5. The adapter supports the currency and the payment method, and an administrator has not switched that method off.

An adapter that implements none of the operation contracts, like the unavailable PayPal, Paddle, Adyen, Mollie, Square and GoCardless adapters, is never offered.

## Configuration

Gateways are configured once for the platform, not per store or team. Administrators use `liberusoftware/payment-core-filament`. Environment variables override stored values and appear as fixed in that screen:

```dotenv
PAYMENT_STRIPE_ENABLED=true
PAYMENT_STRIPE_MODE=test            # or live
PAYMENT_STRIPE_TEST_SECRET_KEY=sk_test_...
PAYMENT_STRIPE_TEST_PUBLISHABLE_KEY=pk_test_...
PAYMENT_STRIPE_TEST_WEBHOOK_SECRET=whsec_...
PAYMENT_STRIPE_LIVE_SECRET_KEY=sk_live_...
PAYMENT_STRIPE_LIVE_PUBLISHABLE_KEY=pk_live_...
PAYMENT_STRIPE_LIVE_WEBHOOK_SECRET=whsec_...
PAYMENT_WEBHOOKS_PATH=payments/webhooks
```

Stored credentials are encrypted with the application key (`encrypted:array`). Changing `APP_KEY` without re-encrypting makes them unreadable.

## Charging

```php
use Liberu\Payment\Contracts\DTOs\MoneyAmount;
use Liberu\Payment\Core\Services\PaymentService;
use Liberu\Payment\Core\Support\ChargeRequest;

$payment = app(PaymentService::class)->charge(new ChargeRequest(
    providerKey: 'stripe',
    amount: new MoneyAmount(1999, 'GBP'),
    idempotencyKey: "order-{$order->id}",
    payableType: 'order',
    payableId: (string) $order->id,
    paymentMethodToken: $paymentMethodId,
));

$payment->isPaid();          // captured for exactly the requested amount
$payment->requiresAction();  // the customer must authenticate (3-D Secure)
$payment->hasFailed();       // declined, cancelled or expired
$payment->awaitingProvider(); // no answer yet: retry with the same key
```

- **Idempotency.** Once the provider has answered for an idempotency key, calling again returns the recorded payment and never reaches the provider. If the call died before any answer, the payment stays in `draft` and a retry asks again with the same key, which the adapter passes to the provider.
- **Hosted checkout.** `startHostedCheckout()` returns a payment whose `checkoutUrl()` is the provider's page. A return URL proves nothing: call `completeHostedCheckout()` or wait for the webhook, both of which re-read the session from the provider.
- **Refunds.** `refund($payment, $amount, $idempotencyKey)` refunds once per key, and never more than was captured.

## Webhooks

Point the provider at `https://<host>/payments/webhooks/<provider>` and set that provider's webhook signing secret.

| Response | Meaning |
| --- | --- |
| `200 {"status":"processed"}` | Verified and applied |
| `200 {"status":"duplicate"}` | Already processed; not applied again |
| `400` | The signature did not verify |
| `404` | The gateway module is not installed or not enabled |
| `503` | No signing secret is configured; the provider retries |
| `500` | Processing failed; the event is processed again when the provider redelivers it |

The route is outside the `web` middleware group, so it needs no CSRF exemption.

## Events

All are dispatched after the database transaction commits.

| Event | When |
| --- | --- |
| `PaymentSucceeded` | Captured for exactly the requested amount |
| `PaymentFailed` | Declined, cancelled or expired |
| `PaymentRequiresAction` | The customer must act |
| `PaymentRefunded` | The refunded amount grew |
| `PaymentStateChanged` | Any lifecycle move |
| `ProviderWebhookReceived` | A verified, first-processed provider event, with the payment it named if any |

Listeners must be idempotent. A webhook whose processing failed is processed, and its events dispatched, again on redelivery.
