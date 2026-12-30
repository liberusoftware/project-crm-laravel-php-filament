<?php

declare(strict_types=1);

namespace Liberu\Payment\Core\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Liberu\Payment\Core\Models\Payment;

final class PaymentRequiresAction implements ShouldDispatchAfterCommit
{
    public function __construct(public readonly Payment $payment) {}
}
