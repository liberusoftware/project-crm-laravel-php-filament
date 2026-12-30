<?php

declare(strict_types=1);

use Liberu\Payment\Contracts\Contracts\ConfigurableGatewayContract;
use Liberu\Payment\Contracts\Contracts\HostedCheckoutContract;
use Liberu\Payment\Contracts\DTOs\CreateHostedCheckoutCommand;
use Liberu\Payment\Contracts\DTOs\CreatePaymentIntentCommand;
use Liberu\Payment\Contracts\DTOs\GatewayCredentialField;
use Liberu\Payment\Contracts\DTOs\HostedCheckoutSessionDto;
use Liberu\Payment\Contracts\DTOs\MerchantAccountContextDto;
use Liberu\Payment\Contracts\DTOs\MoneyAmount;
use Liberu\Payment\Contracts\Enums\PaymentLifecycleState;

it('describes a credential field', function () {
    $field = new GatewayCredentialField('secret_key', 'Secret key', help: 'Starts with sk_');

    expect($field->key)->toBe('secret_key')
        ->and($field->label)->toBe('Secret key')
        ->and($field->secret)->toBeTrue()
        ->and($field->required)->toBeTrue()
        ->and($field->help)->toBe('Starts with sk_')
        ->and((new GatewayCredentialField('account_id', 'Account', secret: false, required: false))->secret)->toBeFalse();
});

it('refuses a credential field key that is not snake_case', function (string $key) {
    expect(fn () => new GatewayCredentialField($key, 'Label'))->toThrow(InvalidArgumentException::class);
})->with(['SecretKey', 'secret-key', '1key', '']);

it('carries a hosted checkout request and session', function () {
    $account = new MerchantAccountContextDto('platform', 'stripe', ['secret_key' => 'sk_test'], true);
    $command = new CreateHostedCheckoutCommand(
        account: $account,
        amount: new MoneyAmount(1500, 'gbp'),
        idempotencyKey: 'order-1',
        successUrl: 'https://shop.test/success',
        cancelUrl: 'https://shop.test/cancel',
        lineItemName: 'Order 1',
        customerEmail: 'ada@example.test',
        savePaymentMethod: true,
        metadata: ['order_id' => '1'],
    );
    $session = new HostedCheckoutSessionDto('stripe', 'cs_1', PaymentLifecycleState::RequiresCustomerAction, 'https://checkout.test/cs_1');

    expect($command->amount->currency)->toBe('GBP')
        ->and($command->savePaymentMethod)->toBeTrue()
        ->and($command->customerReference)->toBeNull()
        ->and($session->url)->toBe('https://checkout.test/cs_1')
        ->and($session->providerIntentId)->toBeNull()
        ->and($session->paymentMethodReference)->toBeNull();
});

it('charges off session only when asked', function () {
    $account = new MerchantAccountContextDto('platform', 'stripe');
    $amount = new MoneyAmount(500, 'USD');

    expect((new CreatePaymentIntentCommand($account, $amount, 'k'))->offSession)->toBeFalse()
        ->and((new CreatePaymentIntentCommand($account, $amount, 'k', offSession: true))->offSession)->toBeTrue();
});

it('defines the configuration and hosted checkout contracts', function () {
    expect(interface_exists(ConfigurableGatewayContract::class))->toBeTrue()
        ->and(get_class_methods(ConfigurableGatewayContract::class))->toBe(['credentialFields'])
        ->and(get_class_methods(HostedCheckoutContract::class))->toBe(['createCheckoutSession', 'retrieveCheckoutSession']);
});
