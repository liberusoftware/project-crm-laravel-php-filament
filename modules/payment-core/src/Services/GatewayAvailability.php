<?php

declare(strict_types=1);

namespace Liberu\Payment\Core\Services;

use Liberu\Payment\Contracts\Contracts\ConfigurableGatewayContract;
use Liberu\Payment\Contracts\Contracts\HostedCheckoutContract;
use Liberu\Payment\Contracts\Contracts\PaymentGatewayAdapterContract;
use Liberu\Payment\Contracts\Contracts\PaymentGatewayRegistryContract;
use Liberu\Payment\Contracts\Contracts\PaymentIntentServiceContract;
use Liberu\Payment\Core\Enums\GatewayMode;
use Liberu\Payment\Core\Support\GatewayStatus;

/**
 * A gateway is offered only when its module booted (its adapter is registered), an
 * administrator enabled it, every required credential is present for the current mode,
 * and the adapter really performs the operation and supports the payment.
 */
final class GatewayAvailability
{
    public const PAYMENT = 'payment';

    public const HOSTED_CHECKOUT = 'hosted_checkout';

    public const OFF_SESSION = 'off_session';

    public function __construct(
        private readonly PaymentGatewayRegistryContract $registry,
        private readonly GatewayConfigurationRepository $configuration,
    ) {}

    public function status(string $providerKey): ?GatewayStatus
    {
        if (! $this->registry->has($providerKey)) {
            return null;
        }

        $adapter = $this->registry->resolve($providerKey);
        $descriptor = $adapter->descriptor();
        $settings = $this->configuration->settings($adapter->providerKey());
        $configurable = $adapter instanceof ConfigurableGatewayContract;
        $missing = $this->missingCredentials($adapter->providerKey(), $settings->mode) ?? [];
        $methods = $settings->paymentMethods === null
            ? $descriptor->supportedMethods
            : array_values(array_intersect($descriptor->supportedMethods, $settings->paymentMethods));

        return new GatewayStatus(
            providerKey: $adapter->providerKey(),
            displayName: $descriptor->displayName,
            configurable: $configurable,
            processesPayments: $adapter instanceof PaymentIntentServiceContract || $adapter instanceof HostedCheckoutContract,
            enabled: $settings->enabled,
            mode: $settings->mode,
            missingCredentials: $missing,
            paymentMethods: $methods,
        );
    }

    /**
     * The required credentials not set for a mode, or null when the gateway is not installed.
     *
     * @return list<string>|null
     */
    public function missingCredentials(string $providerKey, GatewayMode $mode): ?array
    {
        if (! $this->registry->has($providerKey)) {
            return null;
        }

        $adapter = $this->registry->resolve($providerKey);
        if (! $adapter instanceof ConfigurableGatewayContract) {
            return [];
        }

        $credentials = $this->configuration->settings($adapter->providerKey())->credentialsFor($mode);
        $missing = [];
        foreach ($adapter->credentialFields() as $field) {
            if ($field->required && blank($credentials[$field->key] ?? null)) {
                $missing[] = $field->key;
            }
        }

        return $missing;
    }

    /** @return list<GatewayStatus> every installed gateway, available or not */
    public function statuses(): array
    {
        return array_values(array_filter(array_map(
            fn (string $key): ?GatewayStatus => $this->status($key),
            array_keys($this->registry->all()),
        )));
    }

    public function isAvailable(string $providerKey, string $operation = self::PAYMENT, ?string $currency = null, ?string $method = null): bool
    {
        $status = $this->status($providerKey);
        if ($status === null || ! $status->available()) {
            return false;
        }

        $adapter = $this->registry->resolve($providerKey);
        $descriptor = $adapter->descriptor();

        $performs = match ($operation) {
            self::PAYMENT => $adapter instanceof PaymentIntentServiceContract,
            self::HOSTED_CHECKOUT => $adapter instanceof HostedCheckoutContract,
            self::OFF_SESSION => $adapter instanceof PaymentIntentServiceContract && $descriptor->supportsVaulting,
            default => false,
        };

        return $performs
            && ($currency === null || in_array(strtoupper($currency), array_map('strtoupper', $descriptor->supportedCurrencies), true))
            && ($method === null || in_array($method, $status->paymentMethods, true));
    }

    /** @return list<PaymentGatewayAdapterContract> the gateways a customer may be offered for this payment */
    public function available(string $operation = self::PAYMENT, ?string $currency = null, ?string $method = null): array
    {
        return array_values(array_filter(
            $this->registry->all(),
            fn (PaymentGatewayAdapterContract $adapter): bool => $this->isAvailable($adapter->providerKey(), $operation, $currency, $method),
        ));
    }
}
