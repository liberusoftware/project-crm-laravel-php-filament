<?php

declare(strict_types=1);

use Liberu\Payment\Contracts\Contracts\ConfigurableGatewayContract;
use Liberu\Payment\Contracts\Contracts\HostedCheckoutContract;
use Liberu\Payment\Contracts\DTOs\ConfirmPaymentIntentCommand;
use Liberu\Payment\Contracts\DTOs\CreateHostedCheckoutCommand;
use Liberu\Payment\Contracts\DTOs\CreatePaymentIntentCommand;
use Liberu\Payment\Contracts\DTOs\MoneyAmount;
use Liberu\Payment\Contracts\DTOs\RefundPaymentCommand;
use Liberu\Payment\Contracts\Enums\PaymentLifecycleState as S;
use Liberu\Payment\Stripe\StripePaymentAdapter;
use Stripe\ApiRequestor;
use Stripe\HttpClient\CurlClient;
use Tests\ModulePackageTestCase;

require_once __DIR__.'/../Support/stripe.php';

uses(ModulePackageTestCase::class);

afterEach(function () {
    ApiRequestor::setHttpClient(CurlClient::instance());
});

function cardDeclined(?array $intent = ['id' => 'pi_declined', 'object' => 'payment_intent', 'amount' => 2500, 'currency' => 'gbp']): array
{
    return ['status' => 402, 'body' => ['error' => array_filter([
        'type' => 'card_error',
        'code' => 'card_declined',
        'decline_code' => 'insufficient_funds',
        'message' => 'Your card has insufficient funds.',
        'payment_intent' => $intent,
    ])]];
}

it('names the credentials an administrator must enter', function () {
    $adapter = new StripePaymentAdapter();
    $fields = collect($adapter->credentialFields())->keyBy('key');

    expect($adapter)->toBeInstanceOf(ConfigurableGatewayContract::class)
        ->and($adapter)->toBeInstanceOf(HostedCheckoutContract::class)
        ->and($fields->keys()->all())->toBe(['secret_key', 'publishable_key', 'webhook_secret'])
        ->and($fields['secret_key']->secret && $fields['secret_key']->required)->toBeTrue()
        ->and($fields['publishable_key']->secret || $fields['publishable_key']->required)->toBeFalse()
        ->and($fields['webhook_secret']->secret && $fields['webhook_secret']->required)->toBeTrue();
});

it('reports a rejected key as unhealthy instead of throwing', function () {
    installFakeStripeHttpClient([['status' => 401, 'body' => ['error' => ['type' => 'invalid_request_error', 'message' => 'Invalid API Key provided.']]]]);

    $health = (new StripePaymentAdapter())->testConnection(stripeAccount());

    expect($health->healthy)->toBeFalse()
        ->and($health->message)->toBe('Stripe rejected the request: Invalid API Key provided.')
        ->and($health->details)->toBe(['http_status' => 401]);
});

it('reports a key whose mode does not match the configured mode', function (bool $sandbox, bool $livemode, string $message) {
    installFakeStripeHttpClient([['body' => ['object' => 'balance', 'livemode' => $livemode]]]);

    $health = (new StripePaymentAdapter())->testConnection(stripeAccount(sandbox: $sandbox));

    expect($health->healthy)->toBeFalse()->and($health->message)->toBe($message);
})->with([
    'live key in test mode' => [true, true, 'A live key is configured for test mode.'],
    'test key in live mode' => [false, false, 'A test key is configured for live mode.'],
]);

it('charges a saved payment method off session without redirects', function () {
    $fake = installFakeStripeHttpClient([['body' => ['id' => 'pi_1', 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => 2500, 'currency' => 'gbp']]]);

    $result = (new StripePaymentAdapter())->createIntent(new CreatePaymentIntentCommand(
        account: stripeAccount(),
        amount: new MoneyAmount(2500, 'GBP'),
        idempotencyKey: 'renewal-1',
        paymentMethodToken: 'pm_saved',
        customerReference: 'cus_1',
        offSession: true,
    ));

    $params = $fake->requests[0]['params'];
    expect($result->state)->toBe(S::Captured)
        ->and($result->rawMetadata)->toBe([])
        ->and($params['off_session'])->toBe('true')
        ->and($params['confirm'])->toBe('true')
        ->and($params['automatic_payment_methods'])->toBe(['enabled' => 'true', 'allow_redirects' => 'never'])
        ->and($fake->requests[0]['headers'])->toContain('Idempotency-Key: renewal-1');
});

it('returns a declined card as a failed result with the reason', function () {
    installFakeStripeHttpClient([cardDeclined()]);

    $result = (new StripePaymentAdapter())->createIntent(new CreatePaymentIntentCommand(
        account: stripeAccount(),
        amount: new MoneyAmount(2500, 'GBP'),
        idempotencyKey: 'order-1',
        paymentMethodToken: 'pm_card_chargeDeclined',
    ));

    expect($result->state)->toBe(S::Failed)
        ->and($result->providerIntentId)->toBe('pi_declined')
        ->and($result->amount->amountMinor)->toBe(2500)
        ->and($result->rawMetadata)->toBe([
            'failure_message' => 'Your card has insufficient funds.',
            'failure_code' => 'card_declined',
            'decline_code' => 'insufficient_funds',
        ]);
});

it('returns a decline without an intent against the requested amount', function () {
    installFakeStripeHttpClient([cardDeclined(null)]);

    $result = (new StripePaymentAdapter())->createIntent(new CreatePaymentIntentCommand(
        account: stripeAccount(),
        amount: new MoneyAmount(700, 'EUR'),
        idempotencyKey: 'order-2',
        paymentMethodToken: 'pm_x',
    ));

    expect($result->providerIntentId)->toBe('')
        ->and($result->amount->amountMinor)->toBe(700)
        ->and($result->amount->currency)->toBe('EUR');
});

it('returns a declined confirmation as a failed result', function (?array $intent, string $intentId, int $amount) {
    installFakeStripeHttpClient([cardDeclined($intent)]);

    $result = (new StripePaymentAdapter())->confirmIntent(new ConfirmPaymentIntentCommand(
        account: stripeAccount(),
        providerIntentId: 'pi_confirming',
        idempotencyKey: 'confirm-1',
    ));

    expect($result->state)->toBe(S::Failed)
        ->and($result->providerIntentId)->toBe($intentId)
        ->and($result->amount->amountMinor)->toBe($amount);
})->with([
    'with the intent' => [['id' => 'pi_confirming', 'object' => 'payment_intent', 'amount' => 900, 'currency' => 'usd'], 'pi_confirming', 900],
    'without the intent' => [null, 'pi_confirming', 0],
]);

it('passes on why an intent needs a new payment method', function () {
    installFakeStripeHttpClient([['body' => [
        'id' => 'pi_1', 'object' => 'payment_intent', 'status' => 'requires_payment_method', 'amount' => 100, 'currency' => 'usd',
        'last_payment_error' => ['type' => 'card_error', 'message' => 'Your card was declined.'],
    ]]]);

    $result = (new StripePaymentAdapter())->confirmIntent(new ConfirmPaymentIntentCommand(account: stripeAccount(), providerIntentId: 'pi_1', idempotencyKey: 'c'));

    expect($result->state)->toBe(S::RequiresPaymentMethod)
        ->and($result->rawMetadata)->toBe(['failure_message' => 'Your card was declined.']);
});

it('reports a refund by its Stripe status', function (string $status, S $state) {
    installFakeStripeHttpClient([['body' => ['id' => 're_1', 'object' => 'refund', 'status' => $status, 'amount' => 300, 'currency' => 'gbp']]]);

    $result = (new StripePaymentAdapter())->refund(new RefundPaymentCommand(
        account: stripeAccount(),
        providerReference: 'pi_1',
        amount: new MoneyAmount(300, 'GBP'),
        idempotencyKey: 'refund-1',
        reason: 'requested_by_customer',
    ));

    expect($result->state)->toBe($state);
})->with([
    ['succeeded', S::Refunded],
    ['pending', S::Processing],
    ['requires_action', S::Processing],
    ['failed', S::Failed],
    ['canceled', S::Failed],
]);

it('creates a hosted checkout session for one payment', function () {
    $fake = installFakeStripeHttpClient([['body' => [
        'id' => 'cs_1', 'object' => 'checkout.session', 'status' => 'open', 'payment_status' => 'unpaid',
        'url' => 'https://checkout.stripe.com/c/pay/cs_1', 'payment_intent' => null, 'amount_total' => 4200, 'currency' => 'gbp', 'customer' => null,
    ]]]);

    $session = (new StripePaymentAdapter())->createCheckoutSession(new CreateHostedCheckoutCommand(
        account: stripeAccount(),
        amount: new MoneyAmount(4200, 'GBP'),
        idempotencyKey: 'order-42',
        successUrl: 'https://shop.test/checkout/success?session_id={CHECKOUT_SESSION_ID}',
        cancelUrl: 'https://shop.test/checkout/cancel',
        lineItemName: 'Order #42',
        customerEmail: 'customer@example.test',
        metadata: ['order_id' => '42'],
    ));

    $params = $fake->requests[0]['params'];
    expect($session->sessionId)->toBe('cs_1')
        ->and($session->state)->toBe(S::RequiresCustomerAction)
        ->and($session->url)->toBe('https://checkout.stripe.com/c/pay/cs_1')
        ->and($session->providerIntentId)->toBeNull()
        ->and($session->amount->amountMinor)->toBe(4200)
        ->and($session->customerReference)->toBeNull()
        ->and($fake->requests[0]['url'])->toContain('/v1/checkout/sessions')
        ->and($fake->requests[0]['headers'])->toContain('Idempotency-Key: order-42')
        ->and($params['mode'])->toBe('payment')
        ->and($params['line_items'][0]['price_data'])->toBe(['currency' => 'gbp', 'unit_amount' => 4200, 'product_data' => ['name' => 'Order #42']])
        ->and($params['customer_email'])->toBe('customer@example.test')
        ->and($params['client_reference_id'])->toBe('order-42')
        ->and($params['metadata'])->toBe(['order_id' => '42', 'tenant_id' => 'tenant_1'])
        ->and($params)->not->toHaveKey('customer_creation')
        ->and($params['payment_intent_data'])->not->toHaveKey('setup_future_usage');
});

it('saves the payment method for later charges when asked', function (?string $customer, bool $creates) {
    $fake = installFakeStripeHttpClient([['body' => ['id' => 'cs_2', 'object' => 'checkout.session', 'status' => 'open', 'payment_status' => 'unpaid']]]);

    (new StripePaymentAdapter())->createCheckoutSession(new CreateHostedCheckoutCommand(
        account: stripeAccount(),
        amount: new MoneyAmount(999, 'USD'),
        idempotencyKey: 'sub-1',
        successUrl: 'https://app.test/ok',
        cancelUrl: 'https://app.test/no',
        lineItemName: 'Plan',
        customerReference: $customer,
        customerEmail: 'ignored@example.test',
        savePaymentMethod: true,
    ));

    $params = $fake->requests[0]['params'];
    expect($params['payment_intent_data']['setup_future_usage'])->toBe('off_session')
        ->and(isset($params['customer_creation']))->toBe($creates)
        ->and($params['customer'] ?? null)->toBe($customer);
    if ($customer !== null) {
        expect($params)->not->toHaveKey('customer_email');
    }
})->with([
    'existing customer' => ['cus_1', false],
    'new customer' => [null, true],
]);

it('re-reads a checkout session with its payment intent', function (array $session, S $state, ?string $intent, ?string $method, ?string $customer) {
    $fake = installFakeStripeHttpClient([['body' => array_merge(['id' => 'cs_1', 'object' => 'checkout.session', 'amount_total' => 4200, 'currency' => 'gbp'], $session)]]);

    $result = (new StripePaymentAdapter())->retrieveCheckoutSession(stripeAccount(), 'cs_1');

    expect($result->state)->toBe($state)
        ->and($result->providerIntentId)->toBe($intent)
        ->and($result->paymentMethodReference)->toBe($method)
        ->and($result->customerReference)->toBe($customer)
        ->and($fake->requests[0]['url'])->toContain('/v1/checkout/sessions/cs_1')
        ->and($fake->requests[0]['params']['expand'])->toBe(['payment_intent']);
})->with([
    'paid, intent expanded' => [['status' => 'complete', 'payment_status' => 'paid', 'customer' => 'cus_1', 'payment_intent' => ['id' => 'pi_1', 'object' => 'payment_intent', 'payment_method' => 'pm_1']], S::Captured, 'pi_1', 'pm_1', 'cus_1'],
    'paid, method expanded' => [['status' => 'complete', 'payment_status' => 'paid', 'customer' => ['id' => 'cus_2', 'object' => 'customer'], 'payment_intent' => ['id' => 'pi_2', 'object' => 'payment_intent', 'payment_method' => ['id' => 'pm_2', 'object' => 'payment_method']]], S::Captured, 'pi_2', 'pm_2', 'cus_2'],
    'complete, payment pending' => [['status' => 'complete', 'payment_status' => 'unpaid', 'payment_intent' => 'pi_3'], S::Processing, 'pi_3', null, null],
    'expired' => [['status' => 'expired', 'payment_status' => 'unpaid', 'payment_intent' => null], S::Expired, null, null, null],
    'still open' => [['status' => 'open', 'payment_status' => 'unpaid'], S::RequiresCustomerAction, null, null, null],
]);
