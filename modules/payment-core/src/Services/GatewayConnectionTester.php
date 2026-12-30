<?php

declare(strict_types=1);

namespace Liberu\Payment\Core\Services;

use Liberu\Payment\Contracts\Contracts\PaymentGatewayRegistryContract;
use Liberu\Payment\Contracts\DTOs\ConnectionHealthDto;
use Liberu\Payment\Core\Enums\GatewayMode;
use Throwable;

final class GatewayConnectionTester
{
    public function __construct(
        private readonly PaymentGatewayRegistryContract $registry,
        private readonly MerchantAccountResolver $accounts,
        private readonly GatewayConfigurationRepository $configuration,
    ) {}

    public function test(string $providerKey, ?GatewayMode $mode = null): ConnectionHealthDto
    {
        if (! $this->registry->has($providerKey)) {
            return new ConnectionHealthDto($providerKey, false, 'The gateway module is not installed or not enabled.');
        }

        $account = $this->accounts->unchecked($providerKey, $mode);

        try {
            $health = $this->registry->resolve($providerKey)->testConnection($account);
        } catch (Throwable $e) {
            $health = new ConnectionHealthDto($providerKey, false, 'Connection failed: '.$e->getMessage());
        }

        // A provider's error may quote what it was sent; never store or show a credential.
        $message = str_replace(array_values(array_filter($account->credentials, 'filled')), '[redacted]', $health->message);
        $health = new ConnectionHealthDto($health->providerKey, $health->healthy, $message, $health->details);

        $this->configuration->recordConnectionTest($providerKey, $health);

        return $health;
    }
}
