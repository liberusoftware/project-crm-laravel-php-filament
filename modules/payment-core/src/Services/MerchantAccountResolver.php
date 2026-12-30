<?php

declare(strict_types=1);

namespace Liberu\Payment\Core\Services;

use Illuminate\Contracts\Config\Repository as Config;
use Liberu\Payment\Contracts\DTOs\MerchantAccountContextDto;
use Liberu\Payment\Core\Enums\GatewayMode;
use Liberu\Payment\Core\Exceptions\GatewayUnavailableException;

/** Builds the merchant account an adapter is called with, from the platform configuration. */
final class MerchantAccountResolver
{
    public function __construct(
        private readonly GatewayConfigurationRepository $configuration,
        private readonly GatewayAvailability $availability,
        private readonly Config $config,
    ) {}

    public function account(string $providerKey, ?string $tenantId = null): MerchantAccountContextDto
    {
        $status = $this->availability->status($providerKey);
        if ($status === null) {
            throw GatewayUnavailableException::for($providerKey, 'its module is not installed or not enabled');
        }
        if (! $status->enabled) {
            throw GatewayUnavailableException::for($providerKey, 'it is disabled');
        }
        if (! $status->configured()) {
            throw GatewayUnavailableException::for($providerKey, 'it is not configured');
        }

        return $this->unchecked($providerKey, $status->mode, $tenantId);
    }

    /** An account for the given mode whether or not the gateway is enabled, as a connection test needs. */
    public function unchecked(string $providerKey, ?GatewayMode $mode = null, ?string $tenantId = null): MerchantAccountContextDto
    {
        $settings = $this->configuration->settings($providerKey);
        $mode ??= $settings->mode;

        return new MerchantAccountContextDto(
            tenantId: $tenantId ?? (string) $this->config->get('payment-core.tenant', 'platform'),
            providerKey: $settings->providerKey,
            credentials: $settings->credentialsFor($mode),
            sandbox: $mode === GatewayMode::Test,
        );
    }
}
