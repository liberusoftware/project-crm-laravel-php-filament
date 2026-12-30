<?php

declare(strict_types=1);

namespace Liberu\Payment\Core\Exceptions;

use RuntimeException;

final class GatewayUnavailableException extends RuntimeException
{
    public static function for(string $providerKey, string $reason): self
    {
        return new self("Payment gateway [{$providerKey}] is not available: {$reason}");
    }
}
