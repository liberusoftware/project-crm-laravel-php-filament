<?php

declare(strict_types=1);

namespace Liberu\Payment\Core\Services;

use Illuminate\Contracts\Config\Repository as Config;
use Liberu\Payment\Contracts\DTOs\MerchantAccountContextDto;
use Liberu\Payment\Core\Enums\GatewayMode;
use Liberu\Payment\Core\Exceptions\GatewayUnavailableException;
use Liberu\Payment\Core\Models\Payment;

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

    /**
     * The account an existing payment was taken with, for its refunds and completion. A
     * gateway disabled since then still serves the payments it already took, in the mode
     * they were taken in.
     */
    public function forPayment(Payment $payment): MerchantAccountContextDto
    {
        $mode = GatewayMode::tryFrom((string) $payment->mode) ?? $this->configuration->settings($payment->provider_key)->mode;
        $missing = $this->availability->missingCredentials($payment->provider_key, $mode);
        if ($missing === null) {
            throw GatewayUnavailableException::for($payment->provider_key, 'its module is not installed or not enabled');
        }
        if ($missing !== []) {
            throw GatewayUnavailableException::for($payment->provider_key, "it is not configured for {$mode->value} mode");
        }

        return $this->unchecked($payment->provider_key, $mode, $payment->tenant_id);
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
