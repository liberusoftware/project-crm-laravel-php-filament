# Changelog

## 2.0.1
- Tests: the capability test checks only the contracts the installed payment-contracts release defines, so the suite passes against 1.0.0, the oldest release this package supports. No change to the adapter.

## 2.0.0
- Breaking: the adapter implements only `PaymentGatewayAdapterContract`. The intent, capture and refund, vault, webhook, dispute and settlement interfaces it used to implement are removed, so code calling those methods on it directly fails instead of receiving made-up results.
- Breaking: `module.json` advertises no capability. `payments.gateway.paypal` is removed, so a module that requires it no longer resolves against this adapter. The features list says the adapter is unavailable.
- Security: the adapter no longer returns made-up payment, capture, refund, vault, dispute or settlement results, and no longer accepts webhooks without a valid signature. It now implements only the base adapter contract, so payment core refuses every operation and webhook, and its connection test always reports unhealthy.
- The package registers through the module manager only, not Laravel package discovery.
- Tests run standalone and in CI.

## 1.0.0
- Initial unified PayPal adapter extending `liberusoftware/payment-contracts`.
