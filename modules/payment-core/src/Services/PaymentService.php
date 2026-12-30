<?php

declare(strict_types=1);

namespace Liberu\Payment\Core\Services;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Liberu\Payment\Contracts\Contracts\HostedCheckoutContract;
use Liberu\Payment\Contracts\Contracts\PaymentGatewayRegistryContract;
use Liberu\Payment\Contracts\DTOs\CreateHostedCheckoutCommand;
use Liberu\Payment\Contracts\DTOs\CreatePaymentIntentCommand;
use Liberu\Payment\Contracts\DTOs\MerchantAccountContextDto;
use Liberu\Payment\Contracts\DTOs\MerchantWebhookEventDto;
use Liberu\Payment\Contracts\DTOs\MoneyAmount;
use Liberu\Payment\Contracts\DTOs\RefundPaymentCommand;
use Liberu\Payment\Contracts\Enums\PaymentLifecycleState as S;
use Liberu\Payment\Core\Enums\GatewayMode;
use Liberu\Payment\Core\Events\PaymentFailed;
use Liberu\Payment\Core\Events\PaymentRefunded;
use Liberu\Payment\Core\Events\PaymentRequiresAction;
use Liberu\Payment\Core\Events\PaymentStateChanged;
use Liberu\Payment\Core\Events\PaymentSucceeded;
use Liberu\Payment\Core\Exceptions\GatewayUnavailableException;
use Liberu\Payment\Core\Models\Payment;
use Liberu\Payment\Core\Support\ChargeRequest;
use Liberu\Payment\Core\Support\HostedCheckoutRequest;
use Throwable;

/**
 * Records every payment and makes each one idempotent. Once a provider has answered for
 * an idempotency key, that key never reaches the provider again. A call that failed
 * before any answer leaves the payment in draft, and a retry with the same key asks again;
 * adapters pass the key on to the provider, so that retry cannot charge twice.
 */
final class PaymentService
{
    public function __construct(
        private readonly PaymentGatewayRegistryContract $registry,
        private readonly MerchantAccountResolver $accounts,
        private readonly PaymentOrchestrator $orchestrator,
        private readonly Dispatcher $events,
    ) {}

    public function charge(ChargeRequest $request): Payment
    {
        $existing = $this->find($request->idempotencyKey, $request->providerKey, $request->amount);
        if ($existing !== null && ! $existing->awaitingProvider()) {
            return $existing;
        }

        $account = $this->accounts->account($request->providerKey);
        $payment = $existing ?? $this->claim($request->idempotencyKey, $account->tenantId, [
            'provider_key' => $account->providerKey,
            'mode' => $this->mode($account),
            'amount_minor' => $request->amount->amountMinor,
            'currency' => $request->amount->currency,
            'payable_type' => $request->payableType,
            'payable_id' => $request->payableId,
            'customer_reference' => $request->customerReference,
            'payment_method_reference' => $request->paymentMethodToken,
            'metadata' => $request->metadata,
        ]);
        if (! $payment->awaitingProvider()) {
            return $payment;
        }
        // A retry asks again in the mode the key was first sent in.
        $account = $this->accounts->forPayment($payment);

        try {
            $result = $this->orchestrator->createIntent(new CreatePaymentIntentCommand(
                account: $account,
                amount: $request->amount,
                idempotencyKey: $request->idempotencyKey,
                paymentMethodToken: $request->paymentMethodToken,
                customerReference: $request->customerReference,
                description: $request->description,
                returnUrl: $request->returnUrl,
                metadata: array_merge($request->metadata, ['payment_id' => (string) $payment->id]),
                offSession: $request->offSession,
            ));
        } catch (Throwable $e) {
            $payment->forceFill(['failure_message' => $this->message($e)])->save();

            return $payment;
        }

        $payment->forceFill([
            'provider_intent_id' => $result->providerIntentId,
            'failure_message' => is_string($result->rawMetadata['failure_message'] ?? null) ? $result->rawMetadata['failure_message'] : null,
        ]);
        $this->transition($payment, $result->state, $result->state === S::Captured ? $result->amount : null);

        return $payment;
    }

    public function startHostedCheckout(HostedCheckoutRequest $request): Payment
    {
        $existing = $this->find($request->idempotencyKey, $request->providerKey, $request->amount);
        if ($existing !== null && ! $existing->awaitingProvider()) {
            return $existing;
        }

        $account = $this->accounts->account($request->providerKey);
        $adapter = $this->registry->resolve($account->providerKey);
        if (! $adapter instanceof HostedCheckoutContract) {
            throw GatewayUnavailableException::for($account->providerKey, 'it does not offer hosted checkout');
        }

        $payment = $existing ?? $this->claim($request->idempotencyKey, $account->tenantId, [
            'provider_key' => $account->providerKey,
            'mode' => $this->mode($account),
            'amount_minor' => $request->amount->amountMinor,
            'currency' => $request->amount->currency,
            'payable_type' => $request->payableType,
            'payable_id' => $request->payableId,
            'customer_reference' => $request->customerReference,
            'metadata' => $request->metadata,
        ]);
        if (! $payment->awaitingProvider()) {
            return $payment;
        }
        $account = $this->accounts->forPayment($payment);

        try {
            $session = $adapter->createCheckoutSession(new CreateHostedCheckoutCommand(
                account: $account,
                amount: $request->amount,
                idempotencyKey: $request->idempotencyKey,
                successUrl: $request->successUrl,
                cancelUrl: $request->cancelUrl,
                lineItemName: $request->lineItemName,
                customerReference: $request->customerReference,
                customerEmail: $request->customerEmail,
                savePaymentMethod: $request->savePaymentMethod,
                metadata: array_merge($request->metadata, ['payment_id' => (string) $payment->id]),
            ));
        } catch (Throwable $e) {
            $payment->forceFill(['failure_message' => $this->message($e)])->save();

            return $payment;
        }

        $payment->forceFill([
            'provider_checkout_id' => $session->sessionId,
            'provider_intent_id' => $session->providerIntentId ?? '',
            'metadata' => array_merge((array) $payment->metadata, ['checkout_url' => $session->url]),
        ]);
        $this->transition($payment, $session->state, $session->state === S::Captured ? $session->amount : null);

        return $payment;
    }

    /** Re-reads a hosted checkout from the provider: a return URL alone proves nothing. */
    public function completeHostedCheckout(Payment $payment): Payment
    {
        $adapter = $this->registry->has($payment->provider_key) ? $this->registry->resolve($payment->provider_key) : null;
        if ($payment->provider_checkout_id === null || ! $adapter instanceof HostedCheckoutContract) {
            return $payment;
        }

        $session = $adapter->retrieveCheckoutSession($this->accounts->forPayment($payment), $payment->provider_checkout_id);

        $payment->forceFill(array_filter([
            'provider_intent_id' => $session->providerIntentId,
            'customer_reference' => $session->customerReference,
            'payment_method_reference' => $session->paymentMethodReference,
        ], 'filled'));
        $this->transition($payment, $session->state, $session->state === S::Captured ? $session->amount : null);

        return $payment;
    }

    public function refund(Payment $payment, MoneyAmount $amount, string $idempotencyKey, string $reason = 'requested_by_customer'): Payment
    {
        $refunds = (array) ($payment->metadata['refunds'] ?? []);
        if (isset($refunds[$idempotencyKey])) {
            return $payment;
        }

        $refundable = (int) $payment->captured_amount_minor - $payment->refunded_amount_minor;
        if (! in_array($payment->state, [S::Captured, S::PartiallyRefunded], true)
            || strtoupper($amount->currency) !== strtoupper($payment->currency)
            || $amount->amountMinor < 1
            || $amount->amountMinor > $refundable) {
            throw new InvalidArgumentException("Payment [{$payment->id}] cannot refund {$amount->amountMinor} {$amount->currency}.");
        }

        $result = $this->orchestrator->refund(new RefundPaymentCommand(
            account: $this->accounts->forPayment($payment),
            providerReference: $payment->provider_intent_id,
            amount: $amount,
            idempotencyKey: $idempotencyKey,
            reason: $reason,
        ));

        $refunds[$idempotencyKey] = ['amount_minor' => $amount->amountMinor, 'provider_refund_id' => $result->providerRefundId, 'state' => $result->state->value];
        $payment->forceFill(['metadata' => array_merge((array) $payment->metadata, ['refunds' => $refunds])]);

        if ($result->state === S::Refunded) {
            $this->recordRefund($payment, $payment->refunded_amount_minor + $amount->amountMinor);
        } else {
            $payment->save();
        }

        return $payment;
    }

    /** Applies a verified provider event to the payment it names, if this ledger holds it. */
    public function applyProviderEvent(MerchantWebhookEventDto $event): ?Payment
    {
        $reference = $event->providerReference;
        if ($reference === null || $reference === '') {
            return null;
        }

        return DB::transaction(function () use ($event, $reference): ?Payment {
            /** @var Payment|null $payment */
            $payment = Payment::query()
                ->where('provider_key', strtolower($event->providerKey))
                ->where(fn ($query) => $query->where('provider_intent_id', $reference)->orWhere('provider_checkout_id', $reference))
                ->lockForUpdate()
                ->first();

            if ($payment === null) {
                return null;
            }

            if ($payment->provider_checkout_id === $reference) {
                return $this->completeHostedCheckout($payment);
            }

            return match ($event->targetState) {
                null => $payment,
                S::Refunded, S::PartiallyRefunded => $this->recordRefund($payment, $event->amount->amountMinor ?? (int) $payment->captured_amount_minor),
                default => $this->transitioned($payment, $event->targetState, $event->targetState === S::Captured ? $event->amount : null),
            };
        });
    }

    private function recordRefund(Payment $payment, int $refundedMinor): Payment
    {
        $captured = (int) $payment->captured_amount_minor;
        $refundedMinor = min(max($refundedMinor, $payment->refunded_amount_minor), $captured);
        if ($refundedMinor === $payment->refunded_amount_minor) {
            $payment->save();

            return $payment;
        }

        $payment->refunded_amount_minor = $refundedMinor;
        $to = $refundedMinor >= $captured ? S::Refunded : S::PartiallyRefunded;
        if ($payment->state !== $to && PaymentStateMachine::allows($payment->state, $to)) {
            $from = $payment->state;
            $payment->state = $to;
            $payment->save();
            $this->events->dispatch(new PaymentStateChanged($payment, $from, $to));
        } else {
            $payment->save();
        }
        $this->events->dispatch(new PaymentRefunded($payment));

        return $payment;
    }

    private function transitioned(Payment $payment, S $to, ?MoneyAmount $captured): Payment
    {
        $this->transition($payment, $to, $captured);

        return $payment;
    }

    private function transition(Payment $payment, S $to, ?MoneyAmount $captured = null): void
    {
        if ($captured !== null) {
            if (strtoupper($captured->currency) === strtoupper($payment->currency)) {
                $payment->captured_amount_minor = $captured->amountMinor;
            }
            if ($captured->amountMinor !== $payment->amount_minor || strtoupper($captured->currency) !== strtoupper($payment->currency)) {
                $payment->failure_message = "The provider captured {$captured->amountMinor} {$captured->currency}; {$payment->amount_minor} {$payment->currency} was requested.";
            }
        }

        $from = $payment->state;
        if ($from === $to || ! PaymentStateMachine::allows($from, $to)) {
            $payment->save();

            return;
        }

        $payment->state = $to;
        $payment->save();

        $this->events->dispatch(new PaymentStateChanged($payment, $from, $to));
        match (true) {
            $to === S::Captured && $payment->isPaid() => $this->events->dispatch(new PaymentSucceeded($payment)),
            $payment->hasFailed() => $this->events->dispatch(new PaymentFailed($payment)),
            $payment->requiresAction() => $this->events->dispatch(new PaymentRequiresAction($payment)),
            default => null,
        };
    }

    private function find(string $idempotencyKey, string $providerKey, MoneyAmount $amount): ?Payment
    {
        $payment = Payment::query()->where('idempotency_key', $idempotencyKey)->first();

        if ($payment !== null && ($payment->provider_key !== strtolower($providerKey)
            || $payment->amount_minor !== $amount->amountMinor
            || strtoupper($payment->currency) !== strtoupper($amount->currency))) {
            throw new InvalidArgumentException("Idempotency key [{$idempotencyKey}] was already used for a different payment.");
        }

        return $payment;
    }

    /** @param array<string, mixed> $attributes */
    private function claim(string $idempotencyKey, string $tenantId, array $attributes): Payment
    {
        try {
            return Payment::query()->create(array_merge($attributes, [
                'idempotency_key' => $idempotencyKey,
                'tenant_id' => $tenantId,
                'state' => S::Draft,
            ]));
        } catch (UniqueConstraintViolationException) {
            // A concurrent request claimed the key first.
            return Payment::query()->where('idempotency_key', $idempotencyKey)->firstOrFail();
        }
    }

    private function mode(MerchantAccountContextDto $account): string
    {
        return ($account->sandbox ? GatewayMode::Test : GatewayMode::Live)->value;
    }

    private function message(Throwable $e): string
    {
        return mb_substr($e->getMessage(), 0, 1000);
    }
}
