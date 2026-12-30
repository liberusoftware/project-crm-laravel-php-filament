<?php

declare(strict_types=1);

namespace Liberu\Payment\Core\Services;

use Liberu\Payment\Contracts\Enums\PaymentLifecycleState as S;

/** Which lifecycle moves a payment may make. A late or replayed provider event cannot move it backwards. */
final class PaymentStateMachine
{
    /** @return list<S> */
    public static function next(S $from): array
    {
        $open = [S::RequiresPaymentMethod, S::RequiresCustomerAction, S::Processing, S::Authorized, S::Captured, S::Failed, S::Cancelled, S::Expired];

        return match ($from) {
            S::Draft => [...$open, S::PartiallyCaptured],
            S::RequiresPaymentMethod, S::RequiresCustomerAction, S::Processing => $open,
            // A provider may retry a failed attempt on the same intent.
            S::Failed => [S::RequiresPaymentMethod, S::RequiresCustomerAction, S::Processing, S::Authorized, S::Captured],
            S::Authorized => [S::PartiallyCaptured, S::Captured, S::Voided, S::Cancelled, S::Expired, S::Failed],
            S::PartiallyCaptured => [S::Captured, S::PartiallyRefunded, S::Refunded, S::Disputed],
            S::Captured => [S::PartiallyRefunded, S::Refunded, S::Disputed],
            S::PartiallyRefunded => [S::PartiallyRefunded, S::Refunded, S::Disputed],
            S::Refunded => [S::Disputed],
            S::Disputed => [S::DisputeWon, S::DisputeLost],
            S::DisputeWon, S::DisputeLost, S::Voided, S::Cancelled, S::Expired => [],
        };
    }

    public static function allows(S $from, S $to): bool
    {
        return in_array($to, self::next($from), true);
    }
}
