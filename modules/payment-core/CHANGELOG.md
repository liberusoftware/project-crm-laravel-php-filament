# Changelog

## 2.0.0
- Breaking: the service provider is no longer registered through Laravel package discovery. Hosts register it through the module manager from `module.json`, or explicitly.
- The manifest, composer description and README no longer claim idempotency, webhook processing or settlement reconciliation, which are not implemented.
- The package registers through the module manager only, not Laravel package discovery.
- Tests run standalone and in CI.

## 1.1.0
- Added `sendOutboundPayment()` and `sendOutboundBatch()` orchestration methods to `PaymentOrchestrator` using `OutboundPaymentAdapterContract`.

## 1.0.0
- Initial release of `liberusoftware/payment-core`.
