<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Liberu\Affiliate\Contracts\AffiliateContractsServiceProvider;
use Liberu\Affiliate\Core\AffiliateCoreServiceProvider;
use Liberu\Affiliate\Core\Services\CommissionCalculator;
use Liberu\Passkeys\PasskeysServiceProvider;
use Liberu\Passkeys\Services\WebAuthnCeremonyService;
use Liberu\Payment\Adyen\AdyenPaymentAdapter;
use Liberu\Payment\Contracts\Contracts\MerchantWebhookVerifierContract;
use Liberu\Payment\Contracts\Contracts\PaymentCaptureAndRefundContract;
use Liberu\Payment\Contracts\Contracts\PaymentGatewayAdapterContract;
use Liberu\Payment\Contracts\Contracts\PaymentIntentServiceContract;
use Liberu\Payment\Contracts\DTOs\CancelPaymentIntentCommand;
use Liberu\Payment\Contracts\DTOs\CapturePaymentCommand;
use Liberu\Payment\Contracts\DTOs\ConfirmPaymentIntentCommand;
use Liberu\Payment\Contracts\DTOs\ConnectionHealthDto;
use Liberu\Payment\Contracts\DTOs\CreatePaymentIntentCommand;
use Liberu\Payment\Contracts\DTOs\MerchantAccountContextDto;
use Liberu\Payment\Contracts\DTOs\MerchantWebhookEventDto;
use Liberu\Payment\Contracts\DTOs\MoneyAmount;
use Liberu\Payment\Contracts\DTOs\PaymentCapabilityDescriptorDto;
use Liberu\Payment\Contracts\DTOs\PaymentCaptureResultDto;
use Liberu\Payment\Contracts\DTOs\PaymentIntentResultDto;
use Liberu\Payment\Contracts\DTOs\PaymentRefundResultDto;
use Liberu\Payment\Contracts\DTOs\PaymentVoidResultDto;
use Liberu\Payment\Contracts\DTOs\RawWebhookPayloadDto;
use Liberu\Payment\Contracts\DTOs\RefundPaymentCommand;
use Liberu\Payment\Contracts\DTOs\SettlementTransactionDto;
use Liberu\Payment\Contracts\DTOs\VoidPaymentCommand;
use Liberu\Payment\Contracts\Enums\PaymentLifecycleState;
use Liberu\Payment\Core\Services\PaymentGatewayRegistry;
use Liberu\Payment\Core\Services\PaymentOrchestrator;
use Liberu\Payment\GoCardless\GoCardlessPaymentAdapter;
use Liberu\Payment\Mollie\MolliePaymentAdapter;
use Liberu\Payment\Paddle\PaddlePaymentAdapter;
use Liberu\Payment\PayPal\PayPalPaymentAdapter;
use Liberu\Payment\Square\SquarePaymentAdapter;
use Liberu\Payment\Stripe\StripePaymentAdapter;

it('calculates affiliate commissions including zero and negative amounts', function () {
    $calculator = new CommissionCalculator();

    expect($calculator->calculateMinor(0, 1000, 50))->toBe(0)
        ->and($calculator->calculateMinor(-500, 1000, 50))->toBe(0)
        ->and($calculator->calculateMinor(10000, 1500, 25))->toBe(1525)
        ->and(class_exists(AffiliateContractsServiceProvider::class))->toBeTrue()
        ->and(class_exists(AffiliateCoreServiceProvider::class))->toBeTrue();
});

it('builds WebAuthn registration and assertion ceremony options', function () {
    $actor = new class() implements Authenticatable
    {
        public string $email = 'ada@example.test';

        public string $name = 'Ada Lovelace';

        public function getAuthIdentifierName(): string
        {
            return 'id';
        }

        public function getAuthIdentifier(): int
        {
            return 42;
        }

        public function getAuthPasswordName(): string
        {
            return 'password';
        }

        public function getAuthPassword(): string
        {
            return '';
        }

        public function getRememberToken(): string
        {
            return '';
        }

        public function setRememberToken($value): void {}

        public function getRememberTokenName(): string
        {
            return 'remember_token';
        }
    };

    $service = new WebAuthnCeremonyService();
    $registration = $service->beginRegistration($actor, 'crm.example.test', 'Liberu CRM');
    $assertion = $service->beginAssertion('crm.example.test', $actor);

    expect($registration['rp'])->toBe(['id' => 'crm.example.test', 'name' => 'Liberu CRM'])
        ->and($registration['user']['name'])->toBe('ada@example.test')
        ->and($registration['user']['displayName'])->toBe('Ada Lovelace')
        ->and($registration['challenge'])->not->toBeEmpty()
        ->and($assertion['rpId'])->toBe('crm.example.test')
        ->and($assertion['challenge'])->not->toBeEmpty()
        ->and(class_exists(PasskeysServiceProvider::class))->toBeTrue();
});

it('validates MoneyAmount currency and routes payments through PaymentGatewayRegistry and PaymentOrchestrator', function () {
    $amount = new MoneyAmount(2500, ' gbp ');
    expect($amount->amountMinor)->toBe(2500)
        ->and($amount->currency)->toBe('GBP');

    expect(fn () => new MoneyAmount(100, 'US'))->toThrow(InvalidArgumentException::class);

    $registry = new PaymentGatewayRegistry();

    $emptyKeyAdapter = new class() implements PaymentGatewayAdapterContract
    {
        public function providerKey(): string
        {
            return '   ';
        }

        public function descriptor(): PaymentCapabilityDescriptorDto
        {
            return new PaymentCapabilityDescriptorDto('empty', 'Empty', [], [], false, false, false, false, false, false, false, false, false);
        }

        public function testConnection(MerchantAccountContextDto $account): ConnectionHealthDto
        {
            return new ConnectionHealthDto('empty', false, 'no');
        }
    };

    expect(fn () => $registry->register($emptyKeyAdapter))->toThrow(InvalidArgumentException::class);
    expect($registry->has('charging'))->toBeFalse();
    expect(fn () => $registry->resolve('missing'))->toThrow(InvalidArgumentException::class);

    $minimalAdapter = new class() implements PaymentGatewayAdapterContract
    {
        public function providerKey(): string
        {
            return 'minimal';
        }

        public function descriptor(): PaymentCapabilityDescriptorDto
        {
            return new PaymentCapabilityDescriptorDto('minimal', 'Minimal', [], [], false, false, false, false, false, false, false, false, false);
        }

        public function testConnection(MerchantAccountContextDto $account): ConnectionHealthDto
        {
            return new ConnectionHealthDto('minimal', true, 'ok');
        }
    };

    // A test double for an adapter that implements the payment operations; no shipped
    // adapter other than Stripe does, and Stripe needs the network.
    $charging = new class() implements MerchantWebhookVerifierContract, PaymentCaptureAndRefundContract, PaymentGatewayAdapterContract, PaymentIntentServiceContract
    {
        public function providerKey(): string
        {
            return 'charging';
        }

        public function descriptor(): PaymentCapabilityDescriptorDto
        {
            return new PaymentCapabilityDescriptorDto('charging', 'Charging');
        }

        public function testConnection(MerchantAccountContextDto $account): ConnectionHealthDto
        {
            return new ConnectionHealthDto('charging', true, 'ok');
        }

        public function createIntent(CreatePaymentIntentCommand $command): PaymentIntentResultDto
        {
            return new PaymentIntentResultDto('charging', 'pi_'.$command->idempotencyKey, PaymentLifecycleState::Authorized, $command->amount);
        }

        public function confirmIntent(ConfirmPaymentIntentCommand $command): PaymentIntentResultDto
        {
            throw new LogicException('Not used by this test.');
        }

        public function cancelIntent(CancelPaymentIntentCommand $command): PaymentIntentResultDto
        {
            throw new LogicException('Not used by this test.');
        }

        public function capture(CapturePaymentCommand $command): PaymentCaptureResultDto
        {
            return new PaymentCaptureResultDto('charging', $command->providerIntentId, 'cap_'.$command->idempotencyKey, PaymentLifecycleState::Captured, $command->amount);
        }

        public function voidAuthorization(VoidPaymentCommand $command): PaymentVoidResultDto
        {
            throw new LogicException('Not used by this test.');
        }

        public function refund(RefundPaymentCommand $command): PaymentRefundResultDto
        {
            return new PaymentRefundResultDto('charging', $command->providerReference, 're_'.$command->idempotencyKey, PaymentLifecycleState::Refunded, $command->amount);
        }

        public function verifyAndParse(RawWebhookPayloadDto $payload): MerchantWebhookEventDto
        {
            return new MerchantWebhookEventDto('charging', 'evt_1', 'payment.captured');
        }
    };

    $registry->register($minimalAdapter);
    $registry->register($charging);

    expect($registry->has('CHARGING'))->toBeTrue()
        ->and($registry->resolve('charging'))->toBe($charging)
        ->and($registry->all())->toHaveKeys(['minimal', 'charging']);

    $orchestrator = new PaymentOrchestrator($registry);
    $account = new MerchantAccountContextDto('tenant-1', 'charging', ['api_key' => 'secret'], true);
    $minimalAccount = new MerchantAccountContextDto('tenant-1', 'minimal', [], true);

    $intent = $orchestrator->createIntent(new CreatePaymentIntentCommand($account, $amount, 'idem-1'));
    expect($intent->providerKey)->toBe('charging')
        ->and($intent->providerIntentId)->toBe('pi_idem-1');

    $capture = $orchestrator->capture(new CapturePaymentCommand($account, $intent->providerIntentId, 'idem-2', $amount));
    expect($capture->state)->toBe(PaymentLifecycleState::Captured)
        ->and($capture->capturedAmount->amountMinor)->toBe(2500);

    $refund = $orchestrator->refund(new RefundPaymentCommand($account, $intent->providerIntentId, $amount, 'idem-3', 'requested_by_customer'));
    expect($refund->state)->toBe(PaymentLifecycleState::Refunded);

    $event = $orchestrator->verifyWebhook(new RawWebhookPayloadDto('charging', '{}', [], 'whsec'));
    expect($event->providerEventId)->toBe('evt_1');

    expect(fn () => $orchestrator->createIntent(new CreatePaymentIntentCommand($minimalAccount, $amount, 'i1')))->toThrow(RuntimeException::class)
        ->and(fn () => $orchestrator->capture(new CapturePaymentCommand($minimalAccount, 'p1', 'i2')))->toThrow(RuntimeException::class)
        ->and(fn () => $orchestrator->refund(new RefundPaymentCommand($minimalAccount, 'p1', $amount, 'i3')))->toThrow(RuntimeException::class)
        ->and(fn () => $orchestrator->verifyWebhook(new RawWebhookPayloadDto('minimal', '{}', [], 's')))->toThrow(RuntimeException::class);
});

it('offers no payment capability through an unavailable gateway adapter', function (string $class, string $key) {
    $adapter = new $class();
    $account = new MerchantAccountContextDto('tenant-1', $key, ['api_key' => 'k'], true);
    $descriptor = $adapter->descriptor();

    expect($adapter->providerKey())->toBe($key)
        ->and($descriptor->providerKey)->toBe($key)
        ->and($descriptor->supportedMethods)->toBe([])
        ->and($descriptor->supportedCurrencies)->toBe([])
        ->and($adapter->testConnection($account)->healthy)->toBeFalse()
        ->and($adapter)->not->toBeInstanceOf(PaymentIntentServiceContract::class)
        ->and($adapter)->not->toBeInstanceOf(PaymentCaptureAndRefundContract::class)
        ->and($adapter)->not->toBeInstanceOf(MerchantWebhookVerifierContract::class);

    $registry = new PaymentGatewayRegistry();
    $registry->register($adapter);
    $orchestrator = new PaymentOrchestrator($registry);
    $body = json_encode(['id' => 'ev-1', 'type' => 'payment.captured'], JSON_THROW_ON_ERROR);

    expect(fn () => $orchestrator->createIntent(new CreatePaymentIntentCommand($account, new MoneyAmount(5000, 'USD'), 'k1')))
        ->toThrow(RuntimeException::class, 'does not support payment intents')
        ->and(fn () => $orchestrator->verifyWebhook(new RawWebhookPayloadDto($key, $body, [], 'secret')))
        ->toThrow(RuntimeException::class, 'does not support webhook verification');
})->with([
    [AdyenPaymentAdapter::class, 'adyen'],
    [GoCardlessPaymentAdapter::class, 'gocardless'],
    [MolliePaymentAdapter::class, 'mollie'],
    [PaddlePaymentAdapter::class, 'paddle'],
    [PayPalPaymentAdapter::class, 'paypal'],
    [SquarePaymentAdapter::class, 'square'],
]);

it('describes the Stripe adapter and settlement transactions', function () {
    $amount = new MoneyAmount(5000, 'USD');
    $stripe = new StripePaymentAdapter();
    $txn = new SettlementTransactionDto('stripe', 'txn_1', 'pi_1', $amount, new MoneyAmount(150, 'USD'), new MoneyAmount(4850, 'USD'), 'charge', '2026-11-22T00:00:00+00:00');
    expect($stripe->providerKey())->toBe('stripe')
        ->and($stripe->descriptor()->displayName)->toBe('Stripe')
        ->and($txn->netAmount->amountMinor)->toBe(4850);
});
