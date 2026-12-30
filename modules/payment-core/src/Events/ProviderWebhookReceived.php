<?php

declare(strict_types=1);

namespace Liberu\Payment\Core\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Liberu\Payment\Contracts\DTOs\MerchantWebhookEventDto;
use Liberu\Payment\Core\Models\Payment;

/** A verified, first-seen provider event, for listeners that need more than the payment state. */
final class ProviderWebhookReceived implements ShouldDispatchAfterCommit
{
    public function __construct(
        public readonly MerchantWebhookEventDto $event,
        public readonly ?Payment $payment,
    ) {}
}
