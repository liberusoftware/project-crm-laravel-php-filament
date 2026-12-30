<?php

declare(strict_types=1);

namespace Liberu\Payment\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Liberu\Payment\Contracts\DTOs\MoneyAmount;
use Liberu\Payment\Contracts\Enums\PaymentLifecycleState;

/**
 * One payment attempt, keyed by the caller's idempotency key.
 *
 * @property int $id
 * @property string $tenant_id
 * @property string $provider_key
 * @property string|null $mode
 * @property string $provider_intent_id
 * @property string|null $provider_checkout_id
 * @property string $idempotency_key
 * @property PaymentLifecycleState $state
 * @property int $amount_minor
 * @property string $currency
 * @property int|null $captured_amount_minor
 * @property int $refunded_amount_minor
 * @property string|null $payable_type
 * @property string|null $payable_id
 * @property string|null $customer_reference
 * @property string|null $payment_method_reference
 * @property string|null $failure_message
 * @property array<string, mixed>|null $metadata
 */
final class Payment extends Model
{
    protected $table = 'payment_core_intents';

    protected $guarded = ['id'];

    protected $attributes = ['provider_intent_id' => '', 'refunded_amount_minor' => 0];

    protected function casts(): array
    {
        return [
            'state' => PaymentLifecycleState::class,
            'amount_minor' => 'integer',
            'captured_amount_minor' => 'integer',
            'refunded_amount_minor' => 'integer',
            'metadata' => 'array',
        ];
    }

    public function amount(): MoneyAmount
    {
        return new MoneyAmount($this->amount_minor, $this->currency);
    }

    /** Captured for exactly the amount and currency that was requested. */
    public function isPaid(): bool
    {
        return in_array($this->state, [PaymentLifecycleState::Captured, PaymentLifecycleState::PartiallyRefunded, PaymentLifecycleState::Refunded], true)
            && $this->captured_amount_minor === $this->amount_minor;
    }

    public function requiresAction(): bool
    {
        return $this->state === PaymentLifecycleState::RequiresCustomerAction;
    }

    public function hasFailed(): bool
    {
        return in_array($this->state, [PaymentLifecycleState::Failed, PaymentLifecycleState::Cancelled, PaymentLifecycleState::Expired], true);
    }

    /** No provider answer yet: a retry with the same idempotency key asks the provider again. */
    public function awaitingProvider(): bool
    {
        return $this->state === PaymentLifecycleState::Draft;
    }

    public function checkoutUrl(): ?string
    {
        $url = $this->metadata['checkout_url'] ?? null;

        return is_string($url) ? $url : null;
    }
}
