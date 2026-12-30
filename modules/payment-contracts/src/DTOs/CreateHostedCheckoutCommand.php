<?php

declare(strict_types=1);

namespace Liberu\Payment\Contracts\DTOs;

final readonly class CreateHostedCheckoutCommand
{
    /** @param array<string, string> $metadata */
    public function __construct(
        public MerchantAccountContextDto $account,
        public MoneyAmount $amount,
        public string $idempotencyKey,
        public string $successUrl,
        public string $cancelUrl,
        public string $lineItemName,
        public ?string $customerReference = null,
        public ?string $customerEmail = null,
        public bool $savePaymentMethod = false,
        public array $metadata = [],
    ) {}
}
