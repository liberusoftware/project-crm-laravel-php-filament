<?php

declare(strict_types=1);

namespace Liberu\Payment\Core\Support;

use Liberu\Payment\Core\Enums\GatewayMode;

/** Why a gateway is or is not offered to customers. */
final readonly class GatewayStatus
{
    /**
     * @param  list<string>  $missingCredentials
     * @param  list<string>  $paymentMethods  the methods customers can use
     */
    public function __construct(
        public string $providerKey,
        public string $displayName,
        public bool $configurable,
        public bool $processesPayments,
        public bool $enabled,
        public GatewayMode $mode,
        public array $missingCredentials,
        public array $paymentMethods,
    ) {}

    public function configured(): bool
    {
        return $this->configurable && $this->missingCredentials === [];
    }

    public function available(): bool
    {
        return $this->processesPayments && $this->enabled && $this->configured();
    }
}
