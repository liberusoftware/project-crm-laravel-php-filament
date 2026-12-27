# liberusoftware/payment-square

Square adapter for `liberusoftware/payment-contracts`, registering with `liberusoftware/payment-core`.

**Status: not available.** This adapter does not call the Square API yet. It registers the `square` provider key and claims no capability: payment core refuses every payment, refund and webhook for it, and its connection test always reports unhealthy. Its `module.json` advertises no capability, so nothing can require it. Earlier releases returned made-up results without contacting Square; do not offer Square to customers until a release says it is implemented.
