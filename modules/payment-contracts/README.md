# liberusoftware/payment-contracts

Provider-neutral merchant payment gateway interfaces, immutable money/intent DTOs, and canonical payment lifecycle states extended by all Liberu merchant payment adapters (`payment-stripe`, `payment-paypal`, `payment-paddle`, `payment-adyen`, `payment-mollie`, `payment-square`, `payment-gocardless`).

## Contracts

An adapter implements `PaymentGatewayAdapterContract` and then only the operations it really performs:

| Contract | What the adapter does |
| --- | --- |
| `PaymentIntentServiceContract` | Creates, confirms and cancels payments |
| `PaymentCaptureAndRefundContract` | Captures, voids and refunds |
| `HostedCheckoutContract` | Sends the customer to a provider-hosted payment page and reads the result back |
| `SavedPaymentMethodVaultContract` | Saves a payment method for later, off-session charges |
| `MerchantWebhookVerifierContract` | Verifies a webhook's signature and maps it to a lifecycle state |
| `ConfigurableGatewayContract` | Declares the credentials an administrator must enter |
| `DisputeAndChargebackHandlerContract`, `PayoutAndSettlementReconcilerContract`, `POSHardwareTerminalContract`, `OutboundPaymentAdapterContract` | Disputes, settlements, card terminals and payouts |

An adapter that implements none of the operation contracts processes nothing. `payment-core` will not offer it to customers.
