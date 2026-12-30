<?php

declare(strict_types=1);

use Liberu\Payment\Contracts\DTOs\HostedCheckoutSessionDto;
use Liberu\Payment\Contracts\DTOs\MoneyAmount;
use Liberu\Payment\Contracts\Enums\PaymentLifecycleState as S;
use Liberu\Payment\Core\Enums\GatewayMode;
use Liberu\Payment\Core\Exceptions\GatewayUnavailableException;
use Liberu\Payment\Core\Models\Payment;
use Liberu\Payment\Core\Services\GatewayConfigurationRepository;
use Liberu\Payment\Core\Services\MerchantAccountResolver;
use Liberu\Payment\Core\Services\PaymentService;
use Liberu\Payment\Core\Support\ChargeRequest;
use Liberu\Payment\Core\Support\HostedCheckoutRequest;
use Liberu\Payment\Core\Tests\Support\PaymentCoreTestKit;

require_once __DIR__.'/Support/PaymentCoreTestKit.php';

function takeTestPayment(): Payment
{
    return app(PaymentService::class)->charge(new ChargeRequest('fake', new MoneyAmount(1000, 'GBP'), 'order-mode-1'));
}

function goLive(bool $enabled = true): void
{
    app(GatewayConfigurationRepository::class)->save('fake', $enabled, GatewayMode::Live, ['live' => ['secret_key' => 'sk_live_9999999999', 'webhook_secret' => 'whsec_live']]);
}

it('records the mode each payment was taken in', function () {
    PaymentCoreTestKit::ready();

    expect(takeTestPayment()->mode)->toBe('test');

    goLive();
    expect(app(PaymentService::class)->charge(new ChargeRequest('fake', new MoneyAmount(500, 'GBP'), 'order-mode-2'))->mode)->toBe('live');
});

it('refunds with the credentials of the mode the payment was taken in', function () {
    $gateway = PaymentCoreTestKit::ready();
    $payment = takeTestPayment();
    goLive();

    app(PaymentService::class)->refund($payment, new MoneyAmount(400, 'GBP'), 'refund-1');

    $account = collect($gateway->calls)->firstWhere(0, 'refund')[1]->account;
    expect($account->sandbox)->toBeTrue()
        ->and($account->credentials['secret_key'])->toBe('sk_test_1234567890');
});

it('still refunds and completes payments after the gateway is disabled', function () {
    $gateway = PaymentCoreTestKit::ready();
    $service = app(PaymentService::class);
    $payment = takeTestPayment();
    $gateway->session = new HostedCheckoutSessionDto('fake', 'cs_1', S::RequiresCustomerAction, 'https://pay.test/cs_1');
    $checkout = $service->startHostedCheckout(new HostedCheckoutRequest('fake', new MoneyAmount(900, 'GBP'), 'order-mode-3', 'https://shop.test/ok', 'https://shop.test/no', 'Order'));
    PaymentCoreTestKit::configure(enabled: false);

    $gateway->session = new HostedCheckoutSessionDto('fake', 'cs_1', S::Captured, null, 'pi_cs_1', new MoneyAmount(900, 'GBP'));
    expect($service->completeHostedCheckout($checkout)->isPaid())->toBeTrue()
        ->and($service->refund($payment, new MoneyAmount(1000, 'GBP'), 'refund-2')->state)->toBe(S::Refunded);

    expect(fn () => $service->charge(new ChargeRequest('fake', new MoneyAmount(100, 'GBP'), 'order-mode-4')))
        ->toThrow(GatewayUnavailableException::class, 'it is disabled');
});

it('retries an unanswered charge in the mode it was first sent in', function () {
    $gateway = PaymentCoreTestKit::ready();
    $gateway->throw = new RuntimeException('Timed out');
    $draft = takeTestPayment();
    expect($draft->awaitingProvider())->toBeTrue();

    goLive();
    $gateway->throw = null;
    $payment = takeTestPayment();

    expect($payment->isPaid())->toBeTrue()
        ->and($payment->mode)->toBe('test')
        ->and(collect($gateway->calls)->where(0, 'createIntent')->last()[1]->account->sandbox)->toBeTrue();
});

it('refuses to act on a payment whose mode has lost its credentials or whose module is gone', function () {
    PaymentCoreTestKit::ready();
    $payment = takeTestPayment();
    app(GatewayConfigurationRepository::class)->forgetCredential('fake', GatewayMode::Test, 'secret_key');

    expect(fn () => app(MerchantAccountResolver::class)->forPayment($payment))
        ->toThrow(GatewayUnavailableException::class, 'it is not configured for test mode');

    $orphan = $payment->replicate()->forceFill(['provider_key' => 'gone']);
    expect(fn () => app(MerchantAccountResolver::class)->forPayment($orphan))
        ->toThrow(GatewayUnavailableException::class, 'its module is not installed');
});

it('uses the current mode for a payment recorded before modes were', function () {
    PaymentCoreTestKit::ready();
    $payment = takeTestPayment()->forceFill(['mode' => null]);

    expect(app(MerchantAccountResolver::class)->forPayment($payment)->sandbox)->toBeTrue();
});
