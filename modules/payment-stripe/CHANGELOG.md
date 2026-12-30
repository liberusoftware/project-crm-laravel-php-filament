# Changelog

## 2.1.0
- Implements `ConfigurableGatewayContract`: the secret key and webhook signing secret are required, and the publishable key is optional. Payment Core does not offer Stripe until both required values are set.
- Implements `HostedCheckoutContract` with Stripe Checkout Sessions. `savePaymentMethod` sets `setup_future_usage=off_session`, and creates a customer when none is given. Retrieving a session expands its payment intent, so the payment method can be charged again.
- `offSession` charges a saved payment method with `off_session=true`. A confirm without a return URL disables redirect-only methods, which Stripe would otherwise refuse.
- A declined card returns a `Failed` result carrying `failure_message`, `failure_code` and `decline_code`, instead of throwing. An intent's `last_payment_error` is passed on the same way.
- Refunds report their Stripe status: `succeeded` is `Refunded`, `pending` and `requires_action` are `Processing`, and `failed` and `canceled` are `Failed`. Before, every refund was reported as `Refunded`.
- Webhooks: `charge.*` and `charge.dispute.*` events name the payment intent, not the charge. `payment_intent.succeeded` carries `amount_received`, and `charge.refunded` carries the total `amount_refunded`. `checkout.session.*` events name the session. `payment_intent.processing`, `requires_action` and `amount_capturable_updated` are mapped.
- `testConnection` reports a rejected key, or a live key in test mode and the reverse, as unhealthy instead of throwing.
- Requires `payment-contracts` ^1.2. The `services.stripe.secret` fallback is kept.

## 2.0.0
- Breaking: the service provider is no longer registered through Laravel package discovery. Hosts register it through the module manager from `module.json`, or explicitly.
- The manifest no longer lists a CustomerSession feature, which the adapter does not implement.
- The package registers through the module manager only, not Laravel package discovery.
- Tests run standalone and in CI.
- Fixed: the 3-D Secure redirect URL is read from the intent array, which PHPStan can check.

## 1.0.0
- Initial unified Stripe adapter extending `liberusoftware/payment-contracts` with latest `StripeClient` API version pinning and per-request idempotency keys.
