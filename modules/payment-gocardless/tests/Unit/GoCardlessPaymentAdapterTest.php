<?php

declare(strict_types=1);

use Liberu\Payment\Contracts\Contracts\DisputeAndChargebackHandlerContract;
use Liberu\Payment\Contracts\Contracts\MerchantWebhookVerifierContract;
use Liberu\Payment\Contracts\Contracts\OutboundPaymentAdapterContract;
use Liberu\Payment\Contracts\Contracts\PaymentCaptureAndRefundContract;
use Liberu\Payment\Contracts\Contracts\PaymentGatewayAdapterContract;
use Liberu\Payment\Contracts\Contracts\PaymentGatewayRegistryContract;
use Liberu\Payment\Contracts\Contracts\PaymentIntentServiceContract;
use Liberu\Payment\Contracts\Contracts\PayoutAndSettlementReconcilerContract;
use Liberu\Payment\Contracts\Contracts\POSHardwareTerminalContract;
use Liberu\Payment\Contracts\Contracts\SavedPaymentMethodVaultContract;
use Liberu\Payment\Contracts\DTOs\MerchantAccountContextDto;
use Liberu\Payment\GoCardless\GoCardlessPaymentAdapter;
use Liberu\Payment\GoCardless\GoCardlessPaymentServiceProvider;
use Tests\ModulePackageTestCase;

uses(ModulePackageTestCase::class);

it('registers GoCardlessPaymentAdapter as singleton and into PaymentGatewayRegistryContract on boot', function () {
    $adapter = app(GoCardlessPaymentAdapter::class);
    expect($adapter)->toBe(app(GoCardlessPaymentAdapter::class));

    $items = [];
    $registry = new class($items) implements PaymentGatewayRegistryContract
    {
        public function __construct(public array &$items) {}

        public function register(PaymentGatewayAdapterContract $adapter): void
        {
            $this->items[$adapter->providerKey()] = $adapter;
        }

        public function has(string $providerKey): bool
        {
            return isset($this->items[$providerKey]);
        }

        public function resolve(string $providerKey): PaymentGatewayAdapterContract
        {
            return $this->items[$providerKey];
        }

        public function all(): array
        {
            return $this->items;
        }
    };

    app()->instance(PaymentGatewayRegistryContract::class, $registry);
    (new GoCardlessPaymentServiceProvider(app()))->boot();

    expect($registry->has('gocardless'))->toBeTrue()
        ->and($registry->resolve('gocardless'))->toBe($adapter);
});

it('claims no payment capability', function () {
    $descriptor = (new GoCardlessPaymentAdapter())->descriptor();

    expect($descriptor->providerKey)->toBe('gocardless')
        ->and($descriptor->supportedMethods)->toBe([])
        ->and($descriptor->supportedCurrencies)->toBe([])
        ->and($descriptor->supportsAuthorizeOnly)->toBeFalse()
        ->and($descriptor->supportsPartialCapture)->toBeFalse()
        ->and($descriptor->supportsPartialRefund)->toBeFalse()
        ->and($descriptor->supportsVaulting)->toBeFalse()
        ->and($descriptor->supportsMandates)->toBeFalse()
        ->and($descriptor->supportsDisputes)->toBeFalse()
        ->and($descriptor->supportsSettlementReconciliation)->toBeFalse()
        ->and($descriptor->supportsPosTerminal)->toBeFalse();
});

it('never reports a healthy connection, even with credentials', function (array $credentials, bool $sandbox) {
    $health = (new GoCardlessPaymentAdapter())->testConnection(new MerchantAccountContextDto('t1', 'gocardless', $credentials, $sandbox));

    expect($health->healthy)->toBeFalse()
        ->and($health->message)->toBe(GoCardlessPaymentAdapter::UNAVAILABLE)
        ->and($health->details)->toBe(['implemented' => false]);
})->with([
    'no credentials' => [[], false],
    'sandbox credentials' => [['api_key' => 'test_key', 'secret' => 'test_secret'], true],
    'live credentials' => [['api_key' => 'live_key', 'secret' => 'live_secret'], false],
]);

// Some contracts are newer than the oldest payment-contracts release this supports.
it('implements no operation, so payments, refunds and webhooks are refused', function (string $contract) {
    expect(new GoCardlessPaymentAdapter())->not->toBeInstanceOf($contract);
})->with(array_values(array_filter([
    PaymentIntentServiceContract::class,
    PaymentCaptureAndRefundContract::class,
    MerchantWebhookVerifierContract::class,
    SavedPaymentMethodVaultContract::class,
    DisputeAndChargebackHandlerContract::class,
    PayoutAndSettlementReconcilerContract::class,
    POSHardwareTerminalContract::class,
    OutboundPaymentAdapterContract::class,
], interface_exists(...))));

it('implements only the base adapter contract', function () {
    expect(array_values(class_implements(GoCardlessPaymentAdapter::class)))->toBe([PaymentGatewayAdapterContract::class]);
});

it('advertises no capability in its manifest', function () {
    $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/module.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($manifest['capabilities'])->toBe([])
        ->and($manifest['default_enabled'])->toBeFalse()
        ->and($manifest['features'])->toBe(['Unavailable: no payment capability until the GoCardless API is implemented']);
});
