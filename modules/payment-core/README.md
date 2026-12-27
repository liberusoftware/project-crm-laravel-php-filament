# liberusoftware/payment-core

Provider-neutral gateway registry and capability-checked orchestration across registered payment adapters. Built over `liberusoftware/payment-contracts`.

Idempotency, webhook processing and reconciliation are not implemented yet. The migration creates `payment_core_intents` and `payment_core_webhook_inbox`, but no code reads or writes them.
