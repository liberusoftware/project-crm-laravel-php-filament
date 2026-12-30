<?php

declare(strict_types=1);

use Liberu\Payment\Contracts\Enums\PaymentLifecycleState as S;
use Liberu\Payment\Core\Services\PaymentStateMachine;

it('lets a payment move forward through its lifecycle', function () {
    expect(PaymentStateMachine::allows(S::Draft, S::Captured))->toBeTrue()
        ->and(PaymentStateMachine::allows(S::Processing, S::Captured))->toBeTrue()
        ->and(PaymentStateMachine::allows(S::Authorized, S::Captured))->toBeTrue()
        ->and(PaymentStateMachine::allows(S::Captured, S::PartiallyRefunded))->toBeTrue()
        ->and(PaymentStateMachine::allows(S::PartiallyRefunded, S::Refunded))->toBeTrue()
        ->and(PaymentStateMachine::allows(S::Failed, S::Captured))->toBeTrue()
        ->and(PaymentStateMachine::allows(S::Disputed, S::DisputeLost))->toBeTrue();
});

it('never lets a late event move a payment backwards', function () {
    expect(PaymentStateMachine::allows(S::Captured, S::Processing))->toBeFalse()
        ->and(PaymentStateMachine::allows(S::Captured, S::Failed))->toBeFalse()
        ->and(PaymentStateMachine::allows(S::Refunded, S::Captured))->toBeFalse()
        ->and(PaymentStateMachine::allows(S::Cancelled, S::Captured))->toBeFalse();
});

it('defines the moves out of every state', function (S $state) {
    $next = PaymentStateMachine::next($state);

    expect($next)->toBeArray()
        ->and(in_array(S::Draft, $next, true))->toBeFalse();
})->with(S::cases());
