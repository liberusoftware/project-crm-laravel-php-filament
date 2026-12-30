# Changelog

## 2.1.1
- Fixed: once an administrator disabled a gateway, its refunds and hosted checkout completions failed, and so did the webhooks for payments it had already taken. Disabling a gateway now stops only new payments.
- Fixed: after a switch between test and live mode, a payment was refunded, or re-read, with the other mode's credentials. Each payment now records its mode (new `mode` column), and its refunds and completion use that mode's credentials. A charge that got no answer is retried in the mode it was first sent in.
- `MerchantAccountResolver::forPayment()` and `GatewayAvailability::missingCredentials()`.

## 2.1.0
- Gateway configuration: `GatewayConfigurationRepository` stores each gateway's enabled flag, test or live mode, per-mode credentials (encrypted) and payment methods. `config('payment-core.gateways.<provider>')` overrides stored values, and `masked()` never returns more than a credential's last four characters.
- Availability: `GatewayAvailability` offers a gateway only when its module booted, it is enabled, every required credential for the current mode is present, and the adapter performs the operation (payment, hosted checkout or off-session) for the currency and method.
- `MerchantAccountResolver` builds the merchant account from that configuration, and `GatewayConnectionTester` records each connection test with credentials redacted from the message.
- Ledger: `PaymentService` records every charge, hosted checkout and refund in `payment_core_intents`. An idempotency key reaches the provider once it has answered; a call that got no answer stays in `draft`, and a retry asks again with the same key. `PaymentStateMachine` stops late or replayed events from moving a payment backwards.
- Webhooks: `POST /payments/webhooks/{provider}` verifies the signature with the configured secret and refuses every webhook (503) while none is set. Each event is recorded once in `payment_core_webhook_inbox`; a failed one is processed again when the provider redelivers it.
- Events: `PaymentSucceeded`, `PaymentFailed`, `PaymentRequiresAction`, `PaymentRefunded`, `PaymentStateChanged` and `ProviderWebhookReceived`, all dispatched after the database transaction commits.
- Requires `payment-contracts` ^1.2.

## 2.0.0
- Breaking: the service provider is no longer registered through Laravel package discovery. Hosts register it through the module manager from `module.json`, or explicitly.
- The manifest, composer description and README no longer claim idempotency, webhook processing or settlement reconciliation, which are not implemented.
- The package registers through the module manager only, not Laravel package discovery.
- Tests run standalone and in CI.

## 1.1.0
- Added `sendOutboundPayment()` and `sendOutboundBatch()` orchestration methods to `PaymentOrchestrator` using `OutboundPaymentAdapterContract`.

## 1.0.0
- Initial release of `liberusoftware/payment-core`.
