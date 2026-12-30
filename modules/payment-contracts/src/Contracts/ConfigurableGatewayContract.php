<?php

declare(strict_types=1);

namespace Liberu\Payment\Contracts\Contracts;

use Liberu\Payment\Contracts\DTOs\GatewayCredentialField;

/** An adapter that can be configured by an administrator declares the credentials it needs. */
interface ConfigurableGatewayContract
{
    /** @return list<GatewayCredentialField> */
    public function credentialFields(): array;
}
