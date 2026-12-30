# liberusoftware/payment-gocardless

GoCardless adapter for `liberusoftware/payment-contracts`, registering with `liberusoftware/payment-core`.

**Status: not available.** This adapter does not call the GoCardless API yet. It registers the `gocardless` provider key and claims no capability: payment core refuses every payment, refund and webhook for it, and its connection test always reports unhealthy. Its `module.json` advertises no capability, so nothing can require it. Earlier releases returned made-up results without contacting GoCardless; do not offer GoCardless to customers until a release says it is implemented.
