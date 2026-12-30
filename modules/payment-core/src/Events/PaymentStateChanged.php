<?php

declare(strict_types=1);

namespace Liberu\Payment\Core\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Liberu\Payment\Contracts\Enums\PaymentLifecycleState;
use Liberu\Payment\Core\Models\Payment;

final class PaymentStateChanged implements ShouldDispatchAfterCommit
{
    public function __construct(
        public readonly Payment $payment,
        public readonly PaymentLifecycleState $from,
        public readonly PaymentLifecycleState $to,
    ) {}
}
