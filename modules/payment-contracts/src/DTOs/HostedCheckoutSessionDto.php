<?php

declare(strict_types=1);

namespace Liberu\Payment\Contracts\DTOs;

use Liberu\Payment\Contracts\Enums\PaymentLifecycleState;

final readonly class HostedCheckoutSessionDto
{
    public function __construct(
        public string $providerKey,
        public string $sessionId,
        public PaymentLifecycleState $state,
        public ?string $url = null,
        public ?string $providerIntentId = null,
        public ?MoneyAmount $amount = null,
        public ?string $customerReference = null,
        public ?string $paymentMethodReference = null,
    ) {}
}
