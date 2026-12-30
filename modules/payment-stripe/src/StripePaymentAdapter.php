<?php

declare(strict_types=1);

namespace Liberu\Payment\Stripe;

use Liberu\Payment\Contracts\Contracts\ConfigurableGatewayContract;
use Liberu\Payment\Contracts\Contracts\DisputeAndChargebackHandlerContract;
use Liberu\Payment\Contracts\Contracts\HostedCheckoutContract;
use Liberu\Payment\Contracts\Contracts\MerchantWebhookVerifierContract;
use Liberu\Payment\Contracts\Contracts\PaymentCaptureAndRefundContract;
use Liberu\Payment\Contracts\Contracts\PaymentGatewayAdapterContract;
use Liberu\Payment\Contracts\Contracts\PaymentIntentServiceContract;
use Liberu\Payment\Contracts\Contracts\PayoutAndSettlementReconcilerContract;
use Liberu\Payment\Contracts\Contracts\POSHardwareTerminalContract;
use Liberu\Payment\Contracts\Contracts\SavedPaymentMethodVaultContract;
use Liberu\Payment\Contracts\DTOs\BeginPaymentMethodSetupCommand;
use Liberu\Payment\Contracts\DTOs\CancelPaymentIntentCommand;
use Liberu\Payment\Contracts\DTOs\CapturePaymentCommand;
use Liberu\Payment\Contracts\DTOs\ConfirmPaymentIntentCommand;
use Liberu\Payment\Contracts\DTOs\ConfirmPaymentMethodSetupCommand;
use Liberu\Payment\Contracts\DTOs\ConnectionHealthDto;
use Liberu\Payment\Contracts\DTOs\CreateHostedCheckoutCommand;
use Liberu\Payment\Contracts\DTOs\CreatePaymentIntentCommand;
use Liberu\Payment\Contracts\DTOs\CreateTerminalPaymentCommand;
use Liberu\Payment\Contracts\DTOs\DetachPaymentMethodCommand;
use Liberu\Payment\Contracts\DTOs\GatewayCredentialField;
use Liberu\Payment\Contracts\DTOs\HostedCheckoutSessionDto;
use Liberu\Payment\Contracts\DTOs\MerchantAccountContextDto;
use Liberu\Payment\Contracts\DTOs\MerchantWebhookEventDto;
use Liberu\Payment\Contracts\DTOs\MoneyAmount;
use Liberu\Payment\Contracts\DTOs\PaymentCapabilityDescriptorDto;
use Liberu\Payment\Contracts\DTOs\PaymentCaptureResultDto;
use Liberu\Payment\Contracts\DTOs\PaymentDisputeDto;
use Liberu\Payment\Contracts\DTOs\PaymentIntentResultDto;
use Liberu\Payment\Contracts\DTOs\PaymentMethodSetupDto;
use Liberu\Payment\Contracts\DTOs\PaymentRefundResultDto;
use Liberu\Payment\Contracts\DTOs\PaymentVoidResultDto;
use Liberu\Payment\Contracts\DTOs\RawWebhookPayloadDto;
use Liberu\Payment\Contracts\DTOs\RefundPaymentCommand;
use Liberu\Payment\Contracts\DTOs\SettlementQueryDto;
use Liberu\Payment\Contracts\DTOs\SettlementTransactionDto;
use Liberu\Payment\Contracts\DTOs\SubmitDisputeEvidenceCommand;
use Liberu\Payment\Contracts\DTOs\TerminalPaymentResultDto;
use Liberu\Payment\Contracts\DTOs\VaultedPaymentMethodDto;
use Liberu\Payment\Contracts\DTOs\VoidPaymentCommand;
use Liberu\Payment\Contracts\Enums\PaymentLifecycleState;
use Stripe\Checkout\Session;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\CardException;
use Stripe\PaymentIntent;
use Stripe\StripeClient;
use Stripe\Webhook;

final readonly class StripePaymentAdapter implements ConfigurableGatewayContract, DisputeAndChargebackHandlerContract, HostedCheckoutContract, MerchantWebhookVerifierContract, PaymentCaptureAndRefundContract, PaymentGatewayAdapterContract, PaymentIntentServiceContract, PayoutAndSettlementReconcilerContract, POSHardwareTerminalContract, SavedPaymentMethodVaultContract
{
    public const DEFAULT_API_VERSION = '2026-02-25.clover';

    public function providerKey(): string
    {
        return 'stripe';
    }

    public function descriptor(): PaymentCapabilityDescriptorDto
    {
        return new PaymentCapabilityDescriptorDto(
            providerKey: 'stripe',
            displayName: 'Stripe',
            supportedMethods: ['card', 'apple_pay', 'google_pay', 'link', 'sepa_debit', 'us_bank_account', 'klarna'],
            supportedCurrencies: ['USD', 'EUR', 'GBP', 'CAD', 'AUD', 'JPY'],
            supportsAuthorizeOnly: true,
            supportsPartialCapture: true,
            supportsPartialRefund: true,
            supportsVaulting: true,
            supportsMandates: true,
            supportsDisputes: true,
            supportsSettlementReconciliation: true,
            supportsPosTerminal: true,
            isMerchantOfRecord: false,
        );
    }

    public function credentialFields(): array
    {
        return [
            new GatewayCredentialField('secret_key', 'Secret key', help: 'sk_test_… or sk_live_…, or a restricted key with PaymentIntents, Checkout, Refunds and Customers access.'),
            new GatewayCredentialField('publishable_key', 'Publishable key', secret: false, required: false, help: 'pk_test_… or pk_live_…; needed only for Stripe.js and Elements.'),
            new GatewayCredentialField('webhook_secret', 'Webhook signing secret', help: 'whsec_… from the webhook endpoint that points at this application.'),
        ];
    }

    public function testConnection(MerchantAccountContextDto $account): ConnectionHealthDto
    {
        try {
            $balance = $this->client($account)->balance->retrieve();
        } catch (ApiErrorException $e) {
            return new ConnectionHealthDto('stripe', false, 'Stripe rejected the request: '.$e->getMessage(), ['http_status' => $e->getHttpStatus()]);
        }

        $livemode = (bool) ($balance->livemode ?? ! $account->sandbox);
        if ($livemode === $account->sandbox) {
            return new ConnectionHealthDto('stripe', false, $livemode ? 'A live key is configured for test mode.' : 'A test key is configured for live mode.', ['livemode' => $livemode]);
        }

        return new ConnectionHealthDto(
            providerKey: 'stripe',
            healthy: true,
            message: 'Stripe API connection verified.',
            details: ['livemode' => $livemode],
        );
    }

    public function createCheckoutSession(CreateHostedCheckoutCommand $command): HostedCheckoutSessionDto
    {
        $metadata = array_merge($command->metadata, ['tenant_id' => $command->account->tenantId]);
        $params = [
            'mode' => 'payment',
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => strtolower($command->amount->currency),
                    'unit_amount' => $command->amount->amountMinor,
                    'product_data' => ['name' => $command->lineItemName],
                ],
            ]],
            'success_url' => $command->successUrl,
            'cancel_url' => $command->cancelUrl,
            'client_reference_id' => $command->idempotencyKey,
            'metadata' => $metadata,
            'payment_intent_data' => ['metadata' => $metadata],
        ];
        if ($command->customerReference !== null) {
            $params['customer'] = $command->customerReference;
        } elseif ($command->customerEmail !== null) {
            $params['customer_email'] = $command->customerEmail;
        }
        if ($command->savePaymentMethod) {
            $params['payment_intent_data']['setup_future_usage'] = 'off_session';
            if ($command->customerReference === null) {
                $params['customer_creation'] = 'always';
            }
        }

        $session = $this->client($command->account)->checkout->sessions->create($params, ['idempotency_key' => $command->idempotencyKey]);

        return $this->session($session);
    }

    public function retrieveCheckoutSession(MerchantAccountContextDto $account, string $sessionId): HostedCheckoutSessionDto
    {
        return $this->session($this->client($account)->checkout->sessions->retrieve($sessionId, ['expand' => ['payment_intent']]));
    }

    public function createIntent(CreatePaymentIntentCommand $command): PaymentIntentResultDto
    {
        $params = [
            'amount' => $command->amount->amountMinor,
            'currency' => strtolower($command->amount->currency),
            'capture_method' => $command->captureImmediately ? 'automatic' : 'manual',
            'automatic_payment_methods' => ['enabled' => true],
            'metadata' => array_merge($command->metadata, ['tenant_id' => $command->account->tenantId]),
        ];
        if ($command->paymentMethodToken !== null) {
            $params['payment_method'] = $command->paymentMethodToken;
            $params['confirm'] = true;
            if ($command->returnUrl !== null) {
                $params['return_url'] = $command->returnUrl;
            } else {
                // Without a return URL Stripe refuses to confirm methods that redirect.
                $params['automatic_payment_methods']['allow_redirects'] = 'never';
            }
        }
        if ($command->offSession) {
            $params['off_session'] = true;
        }
        if ($command->customerReference !== null) {
            $params['customer'] = $command->customerReference;
        }
        if ($command->description !== null) {
            $params['description'] = $command->description;
        }

        try {
            $intent = $this->client($command->account)->paymentIntents->create(
                $params,
                ['idempotency_key' => $command->idempotencyKey],
            );
        } catch (CardException $e) {
            return $this->declined($e, $command->amount);
        }

        return new PaymentIntentResultDto(
            providerKey: 'stripe',
            providerIntentId: (string) $intent->id,
            state: $this->mapIntentStatus((string) $intent->status),
            amount: new MoneyAmount((int) $intent->amount, strtoupper((string) $intent->currency)),
            clientSecret: is_string($intent->client_secret ?? null) ? $intent->client_secret : null,
            redirectUrl: $this->redirectUrl(($intent->next_action ?? null)?->toArray() ?? []),
            rawMetadata: $this->failure($intent),
        );
    }

    public function confirmIntent(ConfirmPaymentIntentCommand $command): PaymentIntentResultDto
    {
        $params = $command->payload;
        if ($command->paymentMethodToken !== null) {
            $params['payment_method'] = $command->paymentMethodToken;
        }

        try {
            $intent = $this->client($command->account)->paymentIntents->confirm(
                $command->providerIntentId,
                $params,
                ['idempotency_key' => $command->idempotencyKey],
            );
        } catch (CardException $e) {
            return $this->declined($e, null, $command->providerIntentId);
        }

        return new PaymentIntentResultDto(
            providerKey: 'stripe',
            providerIntentId: (string) $intent->id,
            state: $this->mapIntentStatus((string) $intent->status),
            amount: new MoneyAmount((int) $intent->amount, strtoupper((string) $intent->currency)),
            clientSecret: is_string($intent->client_secret ?? null) ? $intent->client_secret : null,
            redirectUrl: $this->redirectUrl(($intent->next_action ?? null)?->toArray() ?? []),
            rawMetadata: $this->failure($intent),
        );
    }

    public function cancelIntent(CancelPaymentIntentCommand $command): PaymentIntentResultDto
    {
        $params = $command->reason !== null ? ['cancellation_reason' => $command->reason] : [];
        $intent = $this->client($command->account)->paymentIntents->cancel(
            $command->providerIntentId,
            $params,
            ['idempotency_key' => $command->idempotencyKey],
        );

        return new PaymentIntentResultDto(
            providerKey: 'stripe',
            providerIntentId: (string) $intent->id,
            state: PaymentLifecycleState::Cancelled,
            amount: new MoneyAmount((int) $intent->amount, strtoupper((string) $intent->currency)),
        );
    }

    public function capture(CapturePaymentCommand $command): PaymentCaptureResultDto
    {
        $params = $command->amount !== null ? ['amount_to_capture' => $command->amount->amountMinor] : [];
        $intent = $this->client($command->account)->paymentIntents->capture(
            $command->providerIntentId,
            $params,
            ['idempotency_key' => $command->idempotencyKey],
        );
        $received = (int) ($intent->amount_received ?? $intent->amount);

        return new PaymentCaptureResultDto(
            providerKey: 'stripe',
            providerIntentId: (string) $intent->id,
            providerCaptureId: (string) ($intent->latest_charge ?? $intent->id),
            state: $received < (int) $intent->amount ? PaymentLifecycleState::PartiallyCaptured : PaymentLifecycleState::Captured,
            capturedAmount: new MoneyAmount($received, strtoupper((string) $intent->currency)),
        );
    }

    public function voidAuthorization(VoidPaymentCommand $command): PaymentVoidResultDto
    {
        $this->client($command->account)->paymentIntents->cancel(
            $command->providerIntentId,
            [],
            ['idempotency_key' => $command->idempotencyKey],
        );

        return new PaymentVoidResultDto('stripe', $command->providerIntentId, PaymentLifecycleState::Voided);
    }

    public function refund(RefundPaymentCommand $command): PaymentRefundResultDto
    {
        $refund = $this->client($command->account)->refunds->create([
            'payment_intent' => $command->providerReference,
            'amount' => $command->amount->amountMinor,
            'reason' => $command->reason,
        ], ['idempotency_key' => $command->idempotencyKey]);

        return new PaymentRefundResultDto(
            providerKey: 'stripe',
            providerReference: $command->providerReference,
            providerRefundId: (string) $refund->id,
            state: match ((string) $refund->status) {
                'succeeded' => PaymentLifecycleState::Refunded,
                'failed', 'canceled' => PaymentLifecycleState::Failed,
                default => PaymentLifecycleState::Processing,
            },
            refundedAmount: new MoneyAmount((int) $refund->amount, strtoupper((string) $refund->currency)),
        );
    }

    public function beginSetup(BeginPaymentMethodSetupCommand $command): PaymentMethodSetupDto
    {
        $setup = $this->client($command->account)->setupIntents->create([
            'customer' => $command->customerReference,
            'automatic_payment_methods' => ['enabled' => true],
            'metadata' => $command->metadata,
        ], ['idempotency_key' => $command->idempotencyKey]);

        return new PaymentMethodSetupDto(
            providerKey: 'stripe',
            setupReferenceId: (string) $setup->id,
            clientSecret: is_string($setup->client_secret) ? $setup->client_secret : null,
        );
    }

    public function confirmSetup(ConfirmPaymentMethodSetupCommand $command): VaultedPaymentMethodDto
    {
        $setup = $this->client($command->account)->setupIntents->retrieve($command->setupReferenceId);

        return new VaultedPaymentMethodDto(
            providerKey: 'stripe',
            providerMethodId: (string) $setup->payment_method,
            methodType: 'card',
            customerReference: is_string($setup->customer) ? $setup->customer : null,
            mandateReference: is_string($setup->mandate) ? $setup->mandate : null,
        );
    }

    public function detachPaymentMethod(DetachPaymentMethodCommand $command): void
    {
        $this->client($command->account)->paymentMethods->detach($command->providerMethodId);
    }

    public function verifyAndParse(RawWebhookPayloadDto $payload): MerchantWebhookEventDto
    {
        $signature = $payload->headers['stripe-signature'] ?? $payload->headers['Stripe-Signature'] ?? '';
        if (is_array($signature)) {
            $signature = $signature[0] ?? '';
        }
        $event = Webhook::constructEvent($payload->rawBody, (string) $signature, $payload->signingSecret);
        $type = (string) $event->type;
        $object = $event->data->object;
        $currency = is_string($object->currency ?? null) ? strtoupper($object->currency) : null;
        $money = static fn (mixed $minor): ?MoneyAmount => $currency !== null && is_int($minor) ? new MoneyAmount($minor, $currency) : null;

        // Charges and disputes name their payment intent; the ledger records intents and checkout sessions.
        [$reference, $state, $amount] = match (true) {
            $type === 'payment_intent.succeeded' => [$object->id ?? null, PaymentLifecycleState::Captured, $money($object->amount_received ?? null)],
            $type === 'payment_intent.payment_failed' => [$object->id ?? null, PaymentLifecycleState::Failed, null],
            $type === 'payment_intent.canceled' => [$object->id ?? null, PaymentLifecycleState::Cancelled, null],
            $type === 'payment_intent.processing' => [$object->id ?? null, PaymentLifecycleState::Processing, null],
            $type === 'payment_intent.requires_action' => [$object->id ?? null, PaymentLifecycleState::RequiresCustomerAction, null],
            $type === 'payment_intent.amount_capturable_updated' => [$object->id ?? null, PaymentLifecycleState::Authorized, null],
            $type === 'charge.refunded' => [$object->payment_intent ?? null, PaymentLifecycleState::Refunded, $money($object->amount_refunded ?? null)],
            $type === 'charge.dispute.created' => [$object->payment_intent ?? null, PaymentLifecycleState::Disputed, null],
            str_starts_with($type, 'checkout.session.') => [$object->id ?? null, null, null],
            default => [is_string($object->payment_intent ?? null) ? $object->payment_intent : ($object->id ?? null), null, null],
        };

        return new MerchantWebhookEventDto(
            providerKey: 'stripe',
            providerEventId: (string) $event->id,
            eventType: $type,
            providerReference: is_string($reference) ? $reference : null,
            targetState: $state,
            amount: $amount,
            payload: $event->toArray(),
        );
    }

    public function fetchDispute(string $providerDisputeId, MerchantAccountContextDto $account): PaymentDisputeDto
    {
        $dispute = $this->client($account)->disputes->retrieve($providerDisputeId);

        return new PaymentDisputeDto(
            providerKey: 'stripe',
            providerDisputeId: (string) $dispute->id,
            providerPaymentReference: (string) ($dispute->payment_intent ?? $dispute->charge),
            status: (string) $dispute->status,
            reason: (string) $dispute->reason,
            amount: new MoneyAmount((int) $dispute->amount, strtoupper((string) $dispute->currency)),
        );
    }

    public function submitEvidence(SubmitDisputeEvidenceCommand $command): PaymentDisputeDto
    {
        $dispute = $this->client($command->account)->disputes->update($command->providerDisputeId, [
            'evidence' => $command->evidence,
            'submit' => $command->submit,
        ]);

        return new PaymentDisputeDto(
            providerKey: 'stripe',
            providerDisputeId: (string) $dispute->id,
            providerPaymentReference: (string) ($dispute->payment_intent ?? $dispute->charge),
            status: (string) $dispute->status,
            reason: (string) $dispute->reason,
            amount: new MoneyAmount((int) $dispute->amount, strtoupper((string) $dispute->currency)),
        );
    }

    public function listSettlementTransactions(SettlementQueryDto $query): iterable
    {
        $params = ['limit' => $query->limit];
        if ($query->payoutId !== null) {
            $params['payout'] = $query->payoutId;
        }
        $txns = $this->client($query->account)->balanceTransactions->all($params);
        $items = [];
        foreach ($txns->autoPagingIterator() as $txn) {
            $currency = strtoupper((string) $txn->currency);
            $items[] = new SettlementTransactionDto(
                providerKey: 'stripe',
                settlementTransactionId: (string) $txn->id,
                providerPaymentReference: is_string($txn->source) ? $txn->source : null,
                grossAmount: new MoneyAmount((int) $txn->amount, $currency),
                feeAmount: new MoneyAmount((int) $txn->fee, $currency),
                netAmount: new MoneyAmount((int) $txn->net, $currency),
                type: (string) $txn->type,
                occurredAtIso8601: gmdate('c', (int) $txn->created),
            );
        }

        return $items;
    }

    public function createTerminalPayment(CreateTerminalPaymentCommand $command): TerminalPaymentResultDto
    {
        $intent = $this->client($command->account)->paymentIntents->create([
            'amount' => $command->amount->amountMinor,
            'currency' => strtolower($command->amount->currency),
            'payment_method_types' => ['card_present'],
            'capture_method' => 'automatic',
            'metadata' => $command->metadata,
        ], ['idempotency_key' => $command->idempotencyKey]);

        $this->client($command->account)->terminal->readers->processPaymentIntent($command->readerId, [
            'payment_intent' => $intent->id,
        ]);

        return new TerminalPaymentResultDto(
            providerKey: 'stripe',
            readerId: $command->readerId,
            providerPaymentId: (string) $intent->id,
            state: $this->mapIntentStatus((string) $intent->status),
            amount: $command->amount,
        );
    }

    private function session(Session $session): HostedCheckoutSessionDto
    {
        $intent = $session->payment_intent ?? null;
        $intentId = $intent instanceof PaymentIntent ? (string) $intent->id : (is_string($intent) ? $intent : null);
        $method = $intent instanceof PaymentIntent ? ($intent->payment_method ?? null) : null;
        $method = is_object($method) ? (string) ($method->id ?? '') : $method;
        $customer = $session->customer ?? null;
        $customer = is_object($customer) ? (string) ($customer->id ?? '') : $customer;

        return new HostedCheckoutSessionDto(
            providerKey: 'stripe',
            sessionId: (string) $session->id,
            state: match ([(string) $session->status, (string) $session->payment_status]) {
                ['complete', 'paid'] => PaymentLifecycleState::Captured,
                ['complete', 'unpaid'] => PaymentLifecycleState::Processing,
                ['expired', 'unpaid'], ['expired', 'paid'], ['expired', 'no_payment_required'] => PaymentLifecycleState::Expired,
                default => PaymentLifecycleState::RequiresCustomerAction,
            },
            url: is_string($session->url ?? null) ? $session->url : null,
            providerIntentId: $intentId,
            amount: is_int($session->amount_total ?? null) ? new MoneyAmount($session->amount_total, strtoupper((string) $session->currency)) : null,
            customerReference: is_string($customer) && $customer !== '' ? $customer : null,
            paymentMethodReference: is_string($method) && $method !== '' ? $method : null,
        );
    }

    private function declined(CardException $e, ?MoneyAmount $amount, ?string $intentId = null): PaymentIntentResultDto
    {
        $intent = $e->getError()?->payment_intent;
        $intent = $intent instanceof PaymentIntent ? $intent : null;

        return new PaymentIntentResultDto(
            providerKey: 'stripe',
            providerIntentId: $intent !== null ? (string) $intent->id : ($intentId ?? ''),
            state: PaymentLifecycleState::Failed,
            amount: $intent !== null ? new MoneyAmount((int) $intent->amount, strtoupper((string) $intent->currency)) : ($amount ?? new MoneyAmount(0, 'USD')),
            rawMetadata: array_filter([
                'failure_message' => $e->getMessage(),
                'failure_code' => $e->getStripeCode(),
                'decline_code' => $e->getDeclineCode(),
            ], is_string(...)),
        );
    }

    /** @return array<string, string> */
    private function failure(PaymentIntent $intent): array
    {
        $error = $intent->last_payment_error ?? null;

        return $error !== null && is_string($error->message ?? null) ? ['failure_message' => $error->message] : [];
    }

    private function client(MerchantAccountContextDto $account): StripeClient
    {
        $apiKey = (string) ($account->credentials['secret_key'] ?? config('services.stripe.secret', ''));

        return new StripeClient([
            'api_key' => $apiKey,
            'stripe_version' => $account->apiVersion ?? config('services.stripe.api_version', self::DEFAULT_API_VERSION),
            'max_network_retries' => 2,
        ]);
    }

    private function redirectUrl(array $nextAction): ?string
    {
        $url = $nextAction['redirect_to_url']['url'] ?? null;

        return is_string($url) ? $url : null;
    }

    private function mapIntentStatus(string $status): PaymentLifecycleState
    {
        return match ($status) {
            'requires_payment_method' => PaymentLifecycleState::RequiresPaymentMethod,
            'requires_confirmation', 'requires_action' => PaymentLifecycleState::RequiresCustomerAction,
            'processing' => PaymentLifecycleState::Processing,
            'requires_capture' => PaymentLifecycleState::Authorized,
            'succeeded' => PaymentLifecycleState::Captured,
            'canceled' => PaymentLifecycleState::Cancelled,
            default => PaymentLifecycleState::Processing,
        };
    }
}
