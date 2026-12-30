<?php

declare(strict_types=1);

namespace Liberu\CRM\ChannelGateway\Services\Zernio;

use RuntimeException;
use Throwable;

final class ZernioException extends RuntimeException
{
    /** @param list<string> $acceptedConnections */
    public function __construct(string $message = '', int $code = 0, ?Throwable $previous = null, public readonly array $acceptedConnections = [])
    {
        parent::__construct($message, $code, $previous);
    }
}
