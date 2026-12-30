<?php

declare(strict_types=1);

namespace Liberu\Payment\Core\Support;

use Liberu\Payment\Contracts\DTOs\MoneyAmount;

final readonly class ChargeRequest
{
    /** @param array<string, mixed> $metadata */
    public function __construct(
        public string $providerKey,
        public MoneyAmount $amount,
        public string $idempotencyKey,
        public ?string $payableType = null,
        public ?string $payableId = null,
        public ?string $paymentMethodToken = null,
        public ?string $customerReference = null,
        public bool $offSession = false,
        public ?string $returnUrl = null,
        public ?string $description = null,
        public array $metadata = [],
    ) {}
}
