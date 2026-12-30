<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Liberu\Payment\Contracts\DTOs\MoneyAmount;
use Liberu\Payment\Contracts\Enums\PaymentLifecycleState as S;
use Liberu\Payment\Core\Enums\GatewayMode;
use Liberu\Payment\Core\Events\ProviderWebhookReceived;
use Liberu\Payment\Core\Models\Payment;
use Liberu\Payment\Core\Models\WebhookEvent;
use Liberu\Payment\Core\Services\GatewayConfigurationRepository;
use Liberu\Payment\Core\Services\PaymentService;
use Liberu\Payment\Core\Support\ChargeRequest;
use Liberu\Payment\Core\Tests\Support\FakeGateway;
use Liberu\Payment\Core\Tests\Support\PaymentCoreTestKit;

require_once __DIR__.'/Support/PaymentCoreTestKit.php';

function postFakeWebhook(array $event, string $secret = 'whsec_test', string $provider = 'fake'): TestResponse
{
    $body = json_encode($event, JSON_THROW_ON_ERROR);

    return test()->call('POST', "/payments/webhooks/{$provider}", [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_FAKE_SIGNATURE' => FakeGateway::sign($body, $secret),
    ], $body);
}

function processingPayment(): Payment
{
    $gateway = PaymentCoreTestKit::ready();
    $gateway->intentState = S::Processing;

    return app(PaymentService::class)->charge(new ChargeRequest('fake', new MoneyAmount(1000, 'USD'), 'order-1'));
}

it('refuses every webhook while no signing secret is configured', function () {
    PaymentCoreTestKit::gateway();

    postFakeWebhook(['id' => 'evt_1'])->assertStatus(503);

    expect(WebhookEvent::query()->count())->toBe(0);
});

it('refuses a webhook for a gateway that is not installed', function () {
    postFakeWebhook(['id' => 'evt_1'], provider: 'nobody')->assertNotFound();
});

it('refuses a webhook whose signature does not verify', function () {
    processingPayment();

    postFakeWebhook(['id' => 'evt_1', 'reference' => 'pi_order-1', 'state' => 'captured', 'amount' => 1000], 'whsec_wrong')->assertStatus(400);

    expect(Payment::query()->first()->state)->toBe(S::Processing)
        ->and(WebhookEvent::query()->count())->toBe(0);
});

it('applies a verified event once and acknowledges a redelivery', function () {
    Event::fake([ProviderWebhookReceived::class]);
    processingPayment();
    $event = ['id' => 'evt_1', 'type' => 'payment.captured', 'reference' => 'pi_order-1', 'state' => 'captured', 'amount' => 1000];

    postFakeWebhook($event)->assertOk()->assertJson(['status' => 'processed']);
    postFakeWebhook($event)->assertOk()->assertJson(['status' => 'duplicate']);

    $inbox = WebhookEvent::query()->sole();
    expect(Payment::query()->first()->isPaid())->toBeTrue()
        ->and($inbox->status)->toBe(WebhookEvent::PROCESSED)
        ->and($inbox->attempts)->toBe(1)
        ->and($inbox->event_type)->toBe('payment.captured')
        ->and($inbox->processed_at)->not->toBeNull();
    Event::assertDispatchedTimes(ProviderWebhookReceived::class, 1);
});

it('records an event this ledger does not hold and lets listeners see it', function () {
    Event::fake([ProviderWebhookReceived::class]);
    PaymentCoreTestKit::ready();

    postFakeWebhook(['id' => 'evt_2', 'type' => 'customer.updated'])->assertOk();

    Event::assertDispatched(ProviderWebhookReceived::class, fn ($received) => $received->payment === null && $received->event->eventType === 'customer.updated');
});

it('accepts the other mode\'s secret while the mode is being switched', function () {
    processingPayment();
    app(GatewayConfigurationRepository::class)->save('fake', true, GatewayMode::Live, ['live' => ['secret_key' => 'sk_live_1', 'webhook_secret' => 'whsec_live']]);

    postFakeWebhook(['id' => 'evt_3', 'reference' => 'pi_order-1', 'state' => 'captured', 'amount' => 1000])->assertOk();
    postFakeWebhook(['id' => 'evt_4'], 'whsec_live')->assertOk();
});

it('refuses an event that names another provider or no event id', function (array $event) {
    PaymentCoreTestKit::ready();

    postFakeWebhook($event)->assertStatus(400);
})->with([[['id' => 'evt_5', 'provider' => 'stripe']], [['type' => 'x']]]);

it('processes a failed event again when the provider redelivers it', function () {
    processingPayment();
    $event = ['id' => 'evt_6', 'reference' => 'pi_order-1', 'state' => 'captured', 'amount' => 1000];
    Event::listen(ProviderWebhookReceived::class, function (): void {
        throw new RuntimeException('Listener failed');
    });

    $this->withoutExceptionHandling();
    expect(fn () => postFakeWebhook($event))->toThrow(RuntimeException::class, 'Listener failed');

    $inbox = WebhookEvent::query()->sole();
    expect($inbox->status)->toBe(WebhookEvent::FAILED)
        ->and($inbox->error)->toBe('Listener failed');

    app('events')->forget(ProviderWebhookReceived::class);
    postFakeWebhook($event)->assertOk()->assertJson(['status' => 'processed']);

    expect($inbox->fresh()->status)->toBe(WebhookEvent::PROCESSED)
        ->and($inbox->fresh()->attempts)->toBe(2)
        ->and($inbox->fresh()->error)->toBeNull();
});

it('registers the webhook route outside the web middleware group', function () {
    $route = app('router')->getRoutes()->getByName('payment-core.webhooks');

    expect($route->uri())->toBe('payments/webhooks/{provider}')
        ->and($route->gatherMiddleware())->not->toContain('web');
});
