<?php

declare(strict_types=1);

namespace Liberu\Payment\Core\Support;

use Liberu\Payment\Core\Enums\GatewayMode;

/** A gateway's effective settings: what an administrator saved, with environment overrides applied. */
final readonly class GatewaySettings
{
    /**
     * @param  array<string, array<string, string>>  $credentials  mode => field => value
     * @param  list<string>|null  $paymentMethods  null means every method the adapter supports
     * @param  list<string>  $overridden  setting paths fixed by the environment, e.g. "enabled", "credentials.live.secret_key"
     */
    public function __construct(
        public string $providerKey,
        public bool $enabled,
        public GatewayMode $mode,
        public array $credentials,
        public ?array $paymentMethods,
        public array $overridden,
    ) {}

    /** @return array<string, string> */
    public function credentialsFor(?GatewayMode $mode = null): array
    {
        return $this->credentials[($mode ?? $this->mode)->value] ?? [];
    }

    public function isOverridden(string $path): bool
    {
        return in_array($path, $this->overridden, true);
    }
}
