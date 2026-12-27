# liberusoftware/payment-mollie

Mollie adapter for `liberusoftware/payment-contracts`, registering with `liberusoftware/payment-core`.

**Status: not available.** This adapter does not call the Mollie API yet. It registers the `mollie` provider key and claims no capability: payment core refuses every payment, refund and webhook for it, and its connection test always reports unhealthy. Its `module.json` advertises no capability, so nothing can require it. Earlier releases returned made-up results without contacting Mollie; do not offer Mollie to customers until a release says it is implemented.
