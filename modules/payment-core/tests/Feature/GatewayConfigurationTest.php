<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Liberu\Payment\Contracts\DTOs\ConnectionHealthDto;
use Liberu\Payment\Core\Enums\GatewayMode;
use Liberu\Payment\Core\Models\GatewayConfiguration;
use Liberu\Payment\Core\Services\GatewayConfigurationRepository;

beforeEach(function () {
    $this->repository = app(GatewayConfigurationRepository::class);
});

it('starts a gateway disabled, in test mode, with nothing configured', function () {
    $settings = $this->repository->settings('stripe');

    expect($settings->providerKey)->toBe('stripe')
        ->and($settings->enabled)->toBeFalse()
        ->and($settings->mode)->toBe(GatewayMode::Test)
        ->and($settings->credentialsFor())->toBe([])
        ->and($settings->paymentMethods)->toBeNull()
        ->and($settings->overridden)->toBe([]);
});

it('saves settings and stores credentials encrypted', function () {
    $this->repository->save('Fake', true, GatewayMode::Live, [
        'live' => ['secret_key' => ' sk_live_abcdefghijkl '],
        'test' => ['secret_key' => 'sk_test_1'],
        'staging' => ['secret_key' => 'ignored'],
    ], ['card', 'card']);

    $settings = $this->repository->settings('fake');
    $raw = (string) DB::table('payment_core_gateway_configurations')->value('credentials');

    expect($settings->enabled)->toBeTrue()
        ->and($settings->mode)->toBe(GatewayMode::Live)
        ->and($settings->credentialsFor())->toBe(['secret_key' => 'sk_live_abcdefghijkl'])
        ->and($settings->credentialsFor(GatewayMode::Test))->toBe(['secret_key' => 'sk_test_1'])
        ->and($settings->paymentMethods)->toBe(['card'])
        ->and($raw)->not->toContain('sk_live')
        ->and($raw)->not->toContain('ignored')
        ->and(GatewayConfiguration::query()->first()->toArray())->not->toHaveKey('credentials');
});

it('keeps a stored credential when the form leaves it blank', function () {
    $this->repository->save('fake', true, GatewayMode::Test, ['test' => ['secret_key' => 'sk_test_keep', 'webhook_secret' => 'whsec_1']]);
    $this->repository->save('fake', false, GatewayMode::Test, ['test' => ['secret_key' => '', 'webhook_secret' => null]]);

    expect($this->repository->settings('fake')->credentialsFor())->toBe(['secret_key' => 'sk_test_keep', 'webhook_secret' => 'whsec_1'])
        ->and($this->repository->settings('fake')->enabled)->toBeFalse();
});

it('forgets one credential', function () {
    $this->repository->forgetCredential('fake', GatewayMode::Test, 'secret_key');
    $this->repository->save('fake', true, GatewayMode::Test, ['test' => ['secret_key' => 'sk_test_1', 'webhook_secret' => 'whsec_1']]);
    $this->repository->forgetCredential('fake', GatewayMode::Test, 'secret_key');

    expect($this->repository->settings('fake')->credentialsFor())->toBe(['webhook_secret' => 'whsec_1']);
});

it('shows at most the last four characters of a credential', function () {
    $this->repository->save('fake', true, GatewayMode::Test, ['test' => ['secret_key' => 'sk_test_abcdefWXYZ', 'webhook_secret' => 'short']]);

    expect($this->repository->masked('fake', GatewayMode::Test))->toBe([
        'secret_key' => '••••••••WXYZ',
        'webhook_secret' => '••••••••',
    ])->and($this->repository->masked('fake', GatewayMode::Live))->toBe([]);
});

it('lets the environment override what an administrator saved', function () {
    $this->repository->save('fake', false, GatewayMode::Test, ['live' => ['secret_key' => 'sk_live_saved']], ['card']);
    config(['payment-core.gateways.fake' => [
        'enabled' => 'true',
        'mode' => 'live',
        'credentials' => ['live' => ['secret_key' => 'sk_live_env', 'webhook_secret' => null]],
        'payment_methods' => ['bank_transfer', 3],
    ]]);

    $settings = $this->repository->settings('fake');

    expect($settings->enabled)->toBeTrue()
        ->and($settings->mode)->toBe(GatewayMode::Live)
        ->and($settings->credentialsFor())->toBe(['secret_key' => 'sk_live_env'])
        ->and($settings->paymentMethods)->toBe(['bank_transfer'])
        ->and($settings->isOverridden('enabled'))->toBeTrue()
        ->and($settings->isOverridden('credentials.live.secret_key'))->toBeTrue()
        ->and($settings->isOverridden('credentials.live.webhook_secret'))->toBeFalse()
        ->and($settings->overridden)->toBe(['enabled', 'mode', 'credentials.live.secret_key', 'payment_methods']);
});

it('ignores an unknown mode override', function () {
    config(['payment-core.gateways.fake.mode' => 'staging']);

    expect($this->repository->settings('fake')->mode)->toBe(GatewayMode::Test)
        ->and($this->repository->settings('fake')->isOverridden('mode'))->toBeFalse();
});

it('records the last connection test', function () {
    expect($this->repository->lastConnectionTest('fake'))->toBeNull();

    $this->repository->recordConnectionTest('fake', new ConnectionHealthDto('fake', false, str_repeat('x', 300)));
    $last = $this->repository->lastConnectionTest('fake');

    expect($last->last_test_healthy)->toBeFalse()
        ->and(mb_strlen($last->last_test_message))->toBe(255)
        ->and($last->last_tested_at)->not->toBeNull()
        ->and(GatewayMode::Test->other())->toBe(GatewayMode::Live)
        ->and(GatewayMode::Live->other())->toBe(GatewayMode::Test);
});
