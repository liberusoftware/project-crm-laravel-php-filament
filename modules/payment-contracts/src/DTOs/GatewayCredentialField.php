<?php

declare(strict_types=1);

namespace Liberu\Payment\Contracts\DTOs;

use InvalidArgumentException;

final readonly class GatewayCredentialField
{
    public function __construct(
        public string $key,
        public string $label,
        public bool $secret = true,
        public bool $required = true,
        public ?string $help = null,
    ) {
        if (! preg_match('/^[a-z][a-z0-9_]*$/', $key)) {
            throw new InvalidArgumentException("Credential field key [{$key}] must be snake_case.");
        }
    }
}
