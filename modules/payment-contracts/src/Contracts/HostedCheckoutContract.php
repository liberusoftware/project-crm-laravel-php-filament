<?php

declare(strict_types=1);

namespace Liberu\Payment\Contracts\Contracts;

use Liberu\Payment\Contracts\DTOs\CreateHostedCheckoutCommand;
use Liberu\Payment\Contracts\DTOs\HostedCheckoutSessionDto;
use Liberu\Payment\Contracts\DTOs\MerchantAccountContextDto;

/** A provider-hosted payment page the customer is redirected to. */
interface HostedCheckoutContract
{
    public function createCheckoutSession(CreateHostedCheckoutCommand $command): HostedCheckoutSessionDto;

    /** Re-reads a session from the provider; never trust a redirect's query string alone. */
    public function retrieveCheckoutSession(MerchantAccountContextDto $account, string $sessionId): HostedCheckoutSessionDto;
}
