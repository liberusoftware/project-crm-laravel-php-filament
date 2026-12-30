<?php

declare(strict_types=1);

namespace Liberu\Payment\Core\Services;

use Illuminate\Contracts\Config\Repository as Config;
use Liberu\Payment\Contracts\DTOs\ConnectionHealthDto;
use Liberu\Payment\Core\Enums\GatewayMode;
use Liberu\Payment\Core\Models\GatewayConfiguration;
use Liberu\Payment\Core\Support\GatewaySettings;

/**
 * Platform-wide gateway configuration. Credentials are stored encrypted and are never
 * returned in full to a caller that displays them; use masked() for that.
 * A value in config('payment-core.gateways.<provider>') wins over the stored one.
 */
final class GatewayConfigurationRepository
{
    public function __construct(private readonly Config $config) {}

    public function settings(string $providerKey): GatewaySettings
    {
        $key = strtolower($providerKey);
        /** @var GatewayConfiguration|null $row */
        $row = GatewayConfiguration::query()->where('provider_key', $key)->first();
        $override = (array) $this->config->get("payment-core.gateways.{$key}", []);
        $overridden = [];

        $enabled = (bool) ($row->enabled ?? false);
        if (isset($override['enabled'])) {
            $enabled = filter_var($override['enabled'], FILTER_VALIDATE_BOOL);
            $overridden[] = 'enabled';
        }

        $mode = GatewayMode::tryFrom((string) ($row->mode ?? '')) ?? GatewayMode::Test;
        if (isset($override['mode']) && ($fixed = GatewayMode::tryFrom((string) $override['mode'])) !== null) {
            $mode = $fixed;
            $overridden[] = 'mode';
        }

        $credentials = [];
        foreach (GatewayMode::cases() as $each) {
            $stored = array_filter((array) ($row?->credentials[$each->value] ?? []), 'filled');
            foreach ((array) ($override['credentials'][$each->value] ?? []) as $field => $value) {
                if (filled($value)) {
                    $stored[$field] = (string) $value;
                    $overridden[] = "credentials.{$each->value}.{$field}";
                }
            }
            $credentials[$each->value] = array_map(strval(...), $stored);
        }

        $methods = $row?->payment_methods;
        if (isset($override['payment_methods'])) {
            $methods = array_values(array_filter((array) $override['payment_methods'], 'is_string'));
            $overridden[] = 'payment_methods';
        }

        return new GatewaySettings($key, $enabled, $mode, $credentials, $methods, $overridden);
    }

    /**
     * Saves what an administrator entered. A blank credential keeps the stored value,
     * so a form never has to show a secret to keep it.
     *
     * @param  array<string, array<string, string|null>>  $credentials  mode => field => value
     * @param  list<string>|null  $paymentMethods
     */
    public function save(string $providerKey, bool $enabled, GatewayMode $mode, array $credentials = [], ?array $paymentMethods = null): void
    {
        $row = GatewayConfiguration::query()->firstOrNew(['provider_key' => strtolower($providerKey)]);
        $stored = (array) ($row->credentials ?? []);

        foreach ($credentials as $modeKey => $fields) {
            if (GatewayMode::tryFrom((string) $modeKey) === null) {
                continue;
            }
            foreach ($fields as $field => $value) {
                if (filled($value)) {
                    $stored[$modeKey][$field] = trim((string) $value);
                }
            }
        }

        $row->fill([
            'enabled' => $enabled,
            'mode' => $mode->value,
            'credentials' => $stored,
            'payment_methods' => $paymentMethods === null ? null : array_values(array_unique($paymentMethods)),
        ])->save();
    }

    public function forgetCredential(string $providerKey, GatewayMode $mode, string $field): void
    {
        $row = GatewayConfiguration::query()->where('provider_key', strtolower($providerKey))->first();
        if ($row === null) {
            return;
        }
        $stored = (array) ($row->credentials ?? []);
        unset($stored[$mode->value][$field]);
        $row->forceFill(['credentials' => $stored])->save();
    }

    /**
     * What a screen may show: the last four characters of each credential, never more.
     *
     * @return array<string, string|null>
     */
    public function masked(string $providerKey, GatewayMode $mode): array
    {
        return array_map(
            static fn (string $value): string => str_repeat('•', 8).(mb_strlen($value) > 8 ? mb_substr($value, -4) : ''),
            $this->settings($providerKey)->credentialsFor($mode),
        );
    }

    public function recordConnectionTest(string $providerKey, ConnectionHealthDto $health): void
    {
        GatewayConfiguration::query()->firstOrNew(['provider_key' => strtolower($providerKey)])->forceFill([
            'last_tested_at' => now(),
            'last_test_healthy' => $health->healthy,
            'last_test_message' => mb_substr($health->message, 0, 255),
        ])->save();
    }

    public function lastConnectionTest(string $providerKey): ?GatewayConfiguration
    {
        /** @var GatewayConfiguration|null */
        return GatewayConfiguration::query()->where('provider_key', strtolower($providerKey))->whereNotNull('last_tested_at')->first();
    }
}
