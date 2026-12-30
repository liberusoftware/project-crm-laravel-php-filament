<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Liberu\Payment\Contracts\Contracts\ConfigurableGatewayContract;
use Liberu\Payment\Contracts\Contracts\PaymentGatewayAdapterContract;
use Liberu\Payment\Contracts\Contracts\PaymentGatewayRegistryContract;
use Liberu\Payment\Contracts\DTOs\ConnectionHealthDto;
use Liberu\Payment\Contracts\DTOs\HostedCheckoutSessionDto;
use Liberu\Payment\Contracts\DTOs\MerchantAccountContextDto;
use Liberu\Payment\Contracts\DTOs\MerchantWebhookEventDto;
use Liberu\Payment\Contracts\DTOs\MoneyAmount;
use Liberu\Payment\Contracts\DTOs\PaymentCapabilityDescriptorDto;
use Liberu\Payment\Contracts\Enums\PaymentLifecycleState as S;
use Liberu\Payment\Core\Events\PaymentFailed;
use Liberu\Payment\Core\Events\PaymentRefunded;
use Liberu\Payment\Core\Events\PaymentRequiresAction;
use Liberu\Payment\Core\Events\PaymentStateChanged;
use Liberu\Payment\Core\Events\PaymentSucceeded;
use Liberu\Payment\Core\Exceptions\GatewayUnavailableException;
use Liberu\Payment\Core\Models\Payment;
use Liberu\Payment\Core\Services\PaymentService;
use Liberu\Payment\Core\Support\ChargeRequest;
use Liberu\Payment\Core\Support\HostedCheckoutRequest;
use Liberu\Payment\Core\Tests\Support\PaymentCoreTestKit;

require_once __DIR__.'/Support/PaymentCoreTestKit.php';

function chargeFor(int $minor = 1250, string $key = 'order-1', array $extra = []): ChargeRequest
{
    return new ChargeRequest(...array_merge([
        'providerKey' => 'fake',
        'amount' => new MoneyAmount($minor, 'USD'),
        'idempotencyKey' => $key,
        'payableType' => 'order',
        'payableId' => '42',
        'paymentMethodToken' => 'pm_1',
        'customerReference' => 'cus_1',
    ], $extra));
}

function hostedCheckoutFor(string $key = 'order-9'): HostedCheckoutRequest
{
    return new HostedCheckoutRequest('fake', new MoneyAmount(900, 'GBP'), $key, 'https://shop.test/ok', 'https://shop.test/cancel', 'Order 9', 'order', '9', customerEmail: 'ada@example.test', savePaymentMethod: true);
}

it('charges once, records the payment and announces success', function () {
    Event::fake([PaymentSucceeded::class, PaymentStateChanged::class]);
    $gateway = PaymentCoreTestKit::ready();

    $payment = app(PaymentService::class)->charge(chargeFor(extra: ['offSession' => true, 'description' => 'Order 42', 'returnUrl' => 'https://shop.test/return', 'metadata' => ['order' => '42']]));
    $again = app(PaymentService::class)->charge(chargeFor());

    $command = $gateway->calls[0][1];
    expect($payment->isPaid())->toBeTrue()
        ->and($payment->state)->toBe(S::Captured)
        ->and($payment->provider_intent_id)->toBe('pi_order-1')
        ->and($payment->captured_amount_minor)->toBe(1250)
        ->and($payment->payable_type)->toBe('order')
        ->and($payment->payable_id)->toBe('42')
        ->and($payment->amount()->amountMinor)->toBe(1250)
        ->and($again->is($payment))->toBeTrue()
        ->and($gateway->calls)->toHaveCount(1)
        ->and($command->offSession)->toBeTrue()
        ->and($command->idempotencyKey)->toBe('order-1')
        ->and($command->metadata)->toBe(['order' => '42', 'payment_id' => (string) $payment->id])
        ->and($command->account->sandbox)->toBeTrue();

    Event::assertDispatched(PaymentSucceeded::class, fn ($event) => $event->payment->is($payment));
    Event::assertDispatched(PaymentStateChanged::class, fn ($event) => $event->from === S::Draft && $event->to === S::Captured);
});

it('asks the provider again after a call that got no answer, with the same key', function () {
    $gateway = PaymentCoreTestKit::ready();
    $gateway->throw = new RuntimeException('Connection timed out');

    $first = app(PaymentService::class)->charge(chargeFor());
    expect($first->awaitingProvider())->toBeTrue()
        ->and($first->isPaid())->toBeFalse()
        ->and($first->failure_message)->toBe('Connection timed out');

    $gateway->throw = null;
    $second = app(PaymentService::class)->charge(chargeFor());

    expect($second->is($first))->toBeTrue()
        ->and($second->isPaid())->toBeTrue()
        ->and($second->failure_message)->toBeNull()
        ->and(array_map(fn ($call) => $call[1]->idempotencyKey, $gateway->calls))->toBe(['order-1', 'order-1']);
});

it('refuses to reuse an idempotency key for a different payment', function () {
    PaymentCoreTestKit::ready();
    app(PaymentService::class)->charge(chargeFor());

    expect(fn () => app(PaymentService::class)->charge(chargeFor(999)))->toThrow(InvalidArgumentException::class, 'already used');
});

it('records a decline and announces the failure', function () {
    Event::fake([PaymentFailed::class]);
    $gateway = PaymentCoreTestKit::ready();
    $gateway->intentState = S::Failed;

    $payment = app(PaymentService::class)->charge(chargeFor());

    expect($payment->hasFailed())->toBeTrue()
        ->and($payment->failure_message)->toBe('Card declined.');
    Event::assertDispatched(PaymentFailed::class);
});

it('announces a payment that needs the customer', function () {
    Event::fake([PaymentRequiresAction::class]);
    $gateway = PaymentCoreTestKit::ready();
    $gateway->intentState = S::RequiresCustomerAction;

    expect(app(PaymentService::class)->charge(chargeFor())->requiresAction())->toBeTrue();
    Event::assertDispatched(PaymentRequiresAction::class);
});

it('does not count a capture for a different amount as paid', function () {
    Event::fake([PaymentSucceeded::class]);
    $gateway = PaymentCoreTestKit::ready();
    $gateway->capturedMinor = 100;

    $payment = app(PaymentService::class)->charge(chargeFor());

    expect($payment->state)->toBe(S::Captured)
        ->and($payment->isPaid())->toBeFalse()
        ->and($payment->failure_message)->toBe('The provider captured 100 USD; 1250 USD was requested.');
    Event::assertNotDispatched(PaymentSucceeded::class);
});

it('creates no payment for a gateway that is not available', function () {
    PaymentCoreTestKit::gateway();

    expect(fn () => app(PaymentService::class)->charge(chargeFor()))->toThrow(GatewayUnavailableException::class)
        ->and(Payment::query()->count())->toBe(0);
});

it('returns the payment a concurrent request claimed first', function () {
    PaymentCoreTestKit::ready();
    Payment::creating(function (Payment $payment): void {
        Payment::flushEventListeners();
        DB::table('payment_core_intents')->insert([
            'tenant_id' => 'platform', 'provider_key' => 'fake', 'provider_intent_id' => 'pi_other', 'idempotency_key' => $payment->idempotency_key,
            'state' => 'captured', 'amount_minor' => 1250, 'currency' => 'USD', 'captured_amount_minor' => 1250, 'refunded_amount_minor' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    });

    $payment = app(PaymentService::class)->charge(chargeFor());

    expect($payment->provider_intent_id)->toBe('pi_other')
        ->and(Payment::query()->count())->toBe(1);
});

it('starts a hosted checkout once and completes it from the provider', function () {
    Event::fake([PaymentSucceeded::class]);
    $gateway = PaymentCoreTestKit::ready();

    $payment = app(PaymentService::class)->startHostedCheckout(hostedCheckoutFor());
    $again = app(PaymentService::class)->startHostedCheckout(hostedCheckoutFor());

    expect($payment->requiresAction())->toBeTrue()
        ->and($payment->provider_checkout_id)->toBe('cs_order-9')
        ->and($payment->checkoutUrl())->toBe('https://pay.test/cs_order-9')
        ->and($again->is($payment))->toBeTrue()
        ->and($gateway->calls[0][1]->savePaymentMethod)->toBeTrue()
        ->and($gateway->calls[0][1]->customerEmail)->toBe('ada@example.test');

    $gateway->session = new HostedCheckoutSessionDto('fake', 'cs_order-9', S::Captured, null, 'pi_9', new MoneyAmount(900, 'GBP'), 'cus_9', 'pm_9');
    $completed = app(PaymentService::class)->completeHostedCheckout($payment);

    expect($completed->isPaid())->toBeTrue()
        ->and($completed->provider_intent_id)->toBe('pi_9')
        ->and($completed->customer_reference)->toBe('cus_9')
        ->and($completed->payment_method_reference)->toBe('pm_9');
    Event::assertDispatched(PaymentSucceeded::class);
});

it('keeps a hosted checkout in draft when the provider did not answer', function () {
    $gateway = PaymentCoreTestKit::ready();
    $gateway->throw = new RuntimeException('Timeout');

    $payment = app(PaymentService::class)->startHostedCheckout(hostedCheckoutFor());

    expect($payment->awaitingProvider())->toBeTrue()
        ->and($payment->checkoutUrl())->toBeNull()
        ->and($payment->failure_message)->toBe('Timeout');
});

it('refuses hosted checkout through a gateway that does not offer it', function () {
    PaymentCoreTestKit::ready();
    $registry = app(PaymentGatewayRegistryContract::class);
    $registry->register(new class('direct') implements ConfigurableGatewayContract, PaymentGatewayAdapterContract
    {
        public function __construct(private string $key) {}

        public function providerKey(): string
        {
            return $this->key;
        }

        public function descriptor(): PaymentCapabilityDescriptorDto
        {
            return new PaymentCapabilityDescriptorDto($this->key, 'Direct');
        }

        public function credentialFields(): array
        {
            return [];
        }

        public function testConnection(MerchantAccountContextDto $account): ConnectionHealthDto
        {
            return new ConnectionHealthDto($this->key, true, 'ok');
        }
    });
    PaymentCoreTestKit::configure('direct');

    $request = new HostedCheckoutRequest('direct', new MoneyAmount(900, 'GBP'), 'k', 'https://a.test', 'https://b.test', 'Item');

    expect(fn () => app(PaymentService::class)->startHostedCheckout($request))->toThrow(GatewayUnavailableException::class, 'hosted checkout')
        ->and(app(PaymentService::class)->completeHostedCheckout(Payment::query()->make(['provider_key' => 'direct', 'provider_checkout_id' => 'cs_1'])))->toBeInstanceOf(Payment::class);
});

it('leaves a payment without a hosted checkout as it is', function () {
    $payment = Payment::query()->make(['provider_key' => 'fake']);

    expect(app(PaymentService::class)->completeHostedCheckout($payment))->toBe($payment);
});

it('refunds in full and in part, once per idempotency key', function () {
    Event::fake([PaymentRefunded::class]);
    $gateway = PaymentCoreTestKit::ready();
    $service = app(PaymentService::class);
    $payment = $service->charge(chargeFor(1000));

    $service->refund($payment, new MoneyAmount(400, 'USD'), 'refund-1', 'requested_by_customer');
    $service->refund($payment, new MoneyAmount(400, 'USD'), 'refund-1');
    expect($payment->state)->toBe(S::PartiallyRefunded)
        ->and($payment->refunded_amount_minor)->toBe(400)
        ->and($payment->metadata['refunds']['refund-1'])->toBe(['amount_minor' => 400, 'provider_refund_id' => 're_refund-1', 'state' => 'refunded']);

    $service->refund($payment, new MoneyAmount(600, 'USD'), 'refund-2');
    expect($payment->state)->toBe(S::Refunded)
        ->and($payment->refunded_amount_minor)->toBe(1000)
        ->and(collect($gateway->calls)->where(0, 'refund')->count())->toBe(2);
    Event::assertDispatchedTimes(PaymentRefunded::class, 2);
});

it('keeps a pending refund until the provider confirms it', function () {
    $gateway = PaymentCoreTestKit::ready();
    $payment = app(PaymentService::class)->charge(chargeFor(1000));
    $gateway->refundState = S::Processing;

    app(PaymentService::class)->refund($payment, new MoneyAmount(1000, 'USD'), 'refund-1');

    expect($payment->state)->toBe(S::Captured)
        ->and($payment->refunded_amount_minor)->toBe(0)
        ->and($payment->metadata['refunds']['refund-1']['state'])->toBe('processing');
});

it('refuses a refund the payment cannot cover', function (int $minor, string $currency) {
    PaymentCoreTestKit::ready();
    $payment = app(PaymentService::class)->charge(chargeFor(1000));

    expect(fn () => app(PaymentService::class)->refund($payment, new MoneyAmount($minor, $currency), 'r'))->toThrow(InvalidArgumentException::class);
})->with([[1001, 'USD'], [0, 'USD'], [500, 'GBP']]);

it('refuses to refund a payment that was not captured', function () {
    $gateway = PaymentCoreTestKit::ready();
    $gateway->intentState = S::Failed;
    $payment = app(PaymentService::class)->charge(chargeFor(1000));

    expect(fn () => app(PaymentService::class)->refund($payment, new MoneyAmount(100, 'USD'), 'r'))->toThrow(InvalidArgumentException::class);
});

it('applies provider events to the payment they name', function () {
    $gateway = PaymentCoreTestKit::ready();
    $gateway->intentState = S::Processing;
    $service = app(PaymentService::class);
    $payment = $service->charge(chargeFor(1000));
    $event = fn (?string $reference, ?S $state, ?MoneyAmount $amount = null) => new MerchantWebhookEventDto('fake', 'evt', 'x', $reference, $state, $amount);

    expect($service->applyProviderEvent($event(null, S::Captured)))->toBeNull()
        ->and($service->applyProviderEvent($event('', S::Captured)))->toBeNull()
        ->and($service->applyProviderEvent($event('pi_unknown', S::Captured)))->toBeNull()
        ->and($service->applyProviderEvent($event('pi_order-1', null))->state)->toBe(S::Processing);

    $captured = $service->applyProviderEvent($event('pi_order-1', S::Captured, new MoneyAmount(1000, 'USD')));
    expect($captured->isPaid())->toBeTrue();

    // A replayed earlier state cannot move the payment backwards.
    expect($service->applyProviderEvent($event('pi_order-1', S::Processing))->state)->toBe(S::Captured);

    $refunded = $service->applyProviderEvent($event('pi_order-1', S::Refunded, new MoneyAmount(300, 'USD')));
    expect($refunded->state)->toBe(S::PartiallyRefunded)
        ->and($refunded->refunded_amount_minor)->toBe(300);

    expect($service->applyProviderEvent($event('pi_order-1', S::Refunded, new MoneyAmount(300, 'USD')))->refunded_amount_minor)->toBe(300)
        ->and($service->applyProviderEvent($event('pi_order-1', S::Refunded))->state)->toBe(S::Refunded);
});

it('does not record a capture in another currency', function () {
    $gateway = PaymentCoreTestKit::ready();
    $gateway->intentState = S::Processing;
    app(PaymentService::class)->charge(chargeFor(1000));

    $payment = app(PaymentService::class)->applyProviderEvent(new MerchantWebhookEventDto('fake', 'evt', 'x', 'pi_order-1', S::Captured, new MoneyAmount(1000, 'GBP')));

    expect($payment->captured_amount_minor)->toBeNull()
        ->and($payment->isPaid())->toBeFalse()
        ->and($payment->failure_message)->toContain('1000 GBP');
});

it('re-reads a hosted checkout when an event names its session', function () {
    $gateway = PaymentCoreTestKit::ready();
    app(PaymentService::class)->startHostedCheckout(hostedCheckoutFor());
    $gateway->session = new HostedCheckoutSessionDto('fake', 'cs_order-9', S::Captured, null, 'pi_9', new MoneyAmount(900, 'GBP'));

    $payment = app(PaymentService::class)->applyProviderEvent(new MerchantWebhookEventDto('fake', 'evt', 'checkout.completed', 'cs_order-9', S::Captured));

    expect($payment->isPaid())->toBeTrue()
        ->and(collect($gateway->calls)->where(0, 'retrieveCheckoutSession')->count())->toBe(1);
});

it('records a second partial refund without changing the state', function () {
    PaymentCoreTestKit::ready();
    $service = app(PaymentService::class);
    $service->charge(chargeFor(1000));
    $event = fn (int $minor) => new MerchantWebhookEventDto('fake', 'evt', 'refund', 'pi_order-1', S::Refunded, new MoneyAmount($minor, 'USD'));

    $service->applyProviderEvent($event(300));
    $payment = $service->applyProviderEvent($event(500));

    expect($payment->state)->toBe(S::PartiallyRefunded)
        ->and($payment->refunded_amount_minor)->toBe(500);
});

it('returns the hosted checkout a concurrent request started first', function () {
    PaymentCoreTestKit::ready();
    Payment::creating(function (Payment $payment): void {
        Payment::flushEventListeners();
        DB::table('payment_core_intents')->insert([
            'tenant_id' => 'platform', 'provider_key' => 'fake', 'provider_intent_id' => '', 'provider_checkout_id' => 'cs_other',
            'idempotency_key' => $payment->idempotency_key, 'state' => 'requires_customer_action', 'amount_minor' => 900, 'currency' => 'GBP',
            'refunded_amount_minor' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    });

    expect(app(PaymentService::class)->startHostedCheckout(hostedCheckoutFor())->provider_checkout_id)->toBe('cs_other');
});
