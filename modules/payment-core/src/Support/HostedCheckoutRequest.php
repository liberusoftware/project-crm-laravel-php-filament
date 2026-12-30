<?php

declare(strict_types=1);

namespace Liberu\Payment\Core\Support;

use Liberu\Payment\Contracts\DTOs\MoneyAmount;

final readonly class HostedCheckoutRequest
{
    /** @param array<string, string> $metadata */
    public function __construct(
        public string $providerKey,
        public MoneyAmount $amount,
        public string $idempotencyKey,
        public string $successUrl,
        public string $cancelUrl,
        public string $lineItemName,
        public ?string $payableType = null,
        public ?string $payableId = null,
        public ?string $customerReference = null,
        public ?string $customerEmail = null,
        public bool $savePaymentMethod = false,
        public array $metadata = [],
    ) {}
}
