<?php

declare(strict_types=1);

namespace Liberu\Payment\Core\Enums;

enum GatewayMode: string
{
    case Test = 'test';
    case Live = 'live';

    public function other(): self
    {
        return $this === self::Test ? self::Live : self::Test;
    }
}
