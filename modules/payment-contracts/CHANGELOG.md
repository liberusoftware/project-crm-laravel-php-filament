# Changelog

## 1.2.0
- Added `ConfigurableGatewayContract` and `GatewayCredentialField`. An adapter declares the credentials an administrator must enter before it can be offered.
- Added `HostedCheckoutContract`, `CreateHostedCheckoutCommand` and `HostedCheckoutSessionDto` for provider-hosted payment pages.
- `CreatePaymentIntentCommand` takes `offSession`, to charge a saved payment method without the customer present. It defaults to `false`.

## 1.1.4
- The composer description says lifecycle states, not a state machine: the package ships an enum and no transition rules.
- The package registers through the module manager only, not Laravel package discovery.
- Tests run standalone and in CI.

## 1.1.0
- Added `OutboundPaymentAdapterContract` for provider-neutral outbound single and batch payment adapters.

## 1.0.0
- Initial release of `liberusoftware/payment-contracts` with provider-neutral gateway, intent, capture/refund, vault, webhook, dispute, settlement, and POS terminal contracts.
