<?php

declare(strict_types=1);

use Liberu\Payment\Contracts\Contracts\PaymentGatewayAdapterContract;
use Liberu\Payment\Contracts\Contracts\PaymentGatewayRegistryContract;
use Liberu\Payment\Contracts\DTOs\ConnectionHealthDto;
use Liberu\Payment\Contracts\DTOs\MerchantAccountContextDto;
use Liberu\Payment\Contracts\DTOs\PaymentCapabilityDescriptorDto;
use Liberu\Payment\Core\Enums\GatewayMode;
use Liberu\Payment\Core\Exceptions\GatewayUnavailableException;
use Liberu\Payment\Core\Services\GatewayAvailability;
use Liberu\Payment\Core\Services\GatewayConfigurationRepository;
use Liberu\Payment\Core\Services\GatewayConnectionTester;
use Liberu\Payment\Core\Services\MerchantAccountResolver;
use Liberu\Payment\Core\Tests\Support\PaymentCoreTestKit;

require_once __DIR__.'/Support/PaymentCoreTestKit.php';

function unconfigurableGateway(): PaymentGatewayAdapterContract
{
    return new class() implements PaymentGatewayAdapterContract
    {
        public function providerKey(): string
        {
            return 'claims-nothing';
        }

        public function descriptor(): PaymentCapabilityDescriptorDto
        {
            return new PaymentCapabilityDescriptorDto('claims-nothing', 'Claims Nothing', [], []);
        }

        public function testConnection(MerchantAccountContextDto $account): ConnectionHealthDto
        {
            return new ConnectionHealthDto('claims-nothing', false, 'Unavailable.');
        }
    };
}

it('knows nothing about a gateway whose module did not boot', function () {
    PaymentCoreTestKit::configure('ghost');

    expect(app(GatewayAvailability::class)->status('ghost'))->toBeNull()
        ->and(app(GatewayAvailability::class)->isAvailable('ghost'))->toBeFalse();
});

it('does not offer an installed gateway until it is configured and enabled', function () {
    PaymentCoreTestKit::gateway();
    $availability = app(GatewayAvailability::class);

    $installed = $availability->status('fake');
    expect($installed->configurable)->toBeTrue()
        ->and($installed->processesPayments)->toBeTrue()
        ->and($installed->enabled)->toBeFalse()
        ->and($installed->missingCredentials)->toBe(['secret_key', 'webhook_secret'])
        ->and($installed->configured())->toBeFalse()
        ->and($installed->available())->toBeFalse()
        ->and($availability->isAvailable('fake'))->toBeFalse();

    PaymentCoreTestKit::configure(enabled: false);
    expect($availability->status('fake')->configured())->toBeTrue()
        ->and($availability->isAvailable('fake'))->toBeFalse();

    PaymentCoreTestKit::configure();
    expect($availability->status('fake')->available())->toBeTrue()
        ->and($availability->isAvailable('fake'))->toBeTrue()
        ->and($availability->status('fake')->displayName)->toBe('Fake Pay');
});

it('checks the credentials of the current mode only', function () {
    PaymentCoreTestKit::gateway();
    PaymentCoreTestKit::configure(mode: GatewayMode::Test);
    app(GatewayConfigurationRepository::class)->save('fake', true, GatewayMode::Live);

    expect(app(GatewayAvailability::class)->status('fake')->missingCredentials)->toBe(['secret_key', 'webhook_secret']);
});

it('never offers an adapter that declares no credentials or performs no payment', function () {
    app(PaymentGatewayRegistryContract::class)->register(unconfigurableGateway());
    app(GatewayConfigurationRepository::class)->save('claims-nothing', true, GatewayMode::Test);

    $status = app(GatewayAvailability::class)->status('claims-nothing');

    expect($status->configurable)->toBeFalse()
        ->and($status->processesPayments)->toBeFalse()
        ->and($status->configured())->toBeFalse()
        ->and(app(GatewayAvailability::class)->isAvailable('claims-nothing'))->toBeFalse();
});

it('matches the operation, currency and payment method', function () {
    PaymentCoreTestKit::ready();
    $availability = app(GatewayAvailability::class);

    expect($availability->isAvailable('fake', GatewayAvailability::PAYMENT, 'gbp', 'card'))->toBeTrue()
        ->and($availability->isAvailable('fake', GatewayAvailability::HOSTED_CHECKOUT))->toBeTrue()
        ->and($availability->isAvailable('fake', GatewayAvailability::OFF_SESSION))->toBeTrue()
        ->and($availability->isAvailable('fake', 'teleport'))->toBeFalse()
        ->and($availability->isAvailable('fake', currency: 'JPY'))->toBeFalse()
        ->and($availability->isAvailable('fake', method: 'crypto'))->toBeFalse();

    app(GatewayConfigurationRepository::class)->save('fake', true, GatewayMode::Test, [], ['bank_transfer', 'crypto']);

    expect($availability->status('fake')->paymentMethods)->toBe(['bank_transfer'])
        ->and($availability->isAvailable('fake', method: 'card'))->toBeFalse()
        ->and($availability->isAvailable('fake', method: 'bank_transfer'))->toBeTrue();
});

it('lists every installed gateway and only the available ones for a payment', function () {
    PaymentCoreTestKit::ready();
    PaymentCoreTestKit::gateway('other');
    app(PaymentGatewayRegistryContract::class)->register(unconfigurableGateway());

    $availability = app(GatewayAvailability::class);

    expect(array_map(fn ($status) => $status->providerKey, $availability->statuses()))->toContain('fake', 'other', 'claims-nothing')
        ->and(array_map(fn ($adapter) => $adapter->providerKey(), $availability->available(currency: 'USD')))->toBe(['fake']);
});

it('resolves the merchant account for the current mode', function () {
    PaymentCoreTestKit::ready();

    $account = app(MerchantAccountResolver::class)->account('FAKE');

    expect($account->providerKey)->toBe('fake')
        ->and($account->tenantId)->toBe('platform')
        ->and($account->sandbox)->toBeTrue()
        ->and($account->credentials['secret_key'])->toBe('sk_test_1234567890')
        ->and(app(MerchantAccountResolver::class)->account('fake', 'team-7')->tenantId)->toBe('team-7')
        ->and(app(MerchantAccountResolver::class)->unchecked('fake', GatewayMode::Live)->sandbox)->toBeFalse();
});

it('refuses an account for a gateway that is missing, disabled or not configured', function () {
    $resolver = app(MerchantAccountResolver::class);

    expect(fn () => $resolver->account('fake'))->toThrow(GatewayUnavailableException::class, 'not installed');

    PaymentCoreTestKit::gateway();
    expect(fn () => $resolver->account('fake'))->toThrow(GatewayUnavailableException::class, 'disabled');

    app(GatewayConfigurationRepository::class)->save('fake', true, GatewayMode::Test);
    expect(fn () => $resolver->account('fake'))->toThrow(GatewayUnavailableException::class, 'not configured');
});

it('tests a connection and records the result without storing a credential', function () {
    $tester = app(GatewayConnectionTester::class);
    expect($tester->test('fake')->healthy)->toBeFalse();

    $gateway = PaymentCoreTestKit::ready();
    expect($tester->test('fake')->healthy)->toBeTrue();

    $gateway->healthy = false;
    $health = $tester->test('fake');
    expect($health->message)->toBe('Rejected key [redacted]')
        ->and(app(GatewayConfigurationRepository::class)->lastConnectionTest('fake')->last_test_message)->toBe('Rejected key [redacted]');

    $gateway->throw = new RuntimeException('Invalid API key sk_test_1234567890');
    expect($tester->test('fake', GatewayMode::Test)->message)->toBe('Connection failed: Invalid API key [redacted]');
});
