# liberusoftware/payment-paypal

PayPal adapter for `liberusoftware/payment-contracts`, registering with `liberusoftware/payment-core`.

**Status: not available.** This adapter does not call the PayPal API yet. It registers the `paypal` provider key and claims no capability: payment core refuses every payment, refund and webhook for it, and its connection test always reports unhealthy. Its `module.json` advertises no capability, so nothing can require it. Earlier releases returned made-up results without contacting PayPal; do not offer PayPal to customers until a release says it is implemented.
