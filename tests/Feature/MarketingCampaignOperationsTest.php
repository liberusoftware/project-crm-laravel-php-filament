<?php

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Liberu\CRM\Advertising\Models\AdvertisingAccount;
use Liberu\CRM\Advertising\Models\Campaign;
use Liberu\CRM\Advertising\Services\AdvertisingManager;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->user = User::factory()->withPersonalTeam()->create();
    $this->actingAs($this->user);
    $this->team = $this->user->currentTeam;
    $this->team->forceFill(['zernio_profile_id' => 'own-profile'])->save();
    $this->account = AdvertisingAccount::factory()->create([
        'team_id' => $this->team->id, 'platform' => 'facebook', 'account_id' => 'act_123',
        'access_token' => 'owned-ad-token', 'metadata' => ['zernio_account_id' => 'own-connection'],
    ]);
    $this->campaign = Campaign::factory()->create([
        'team_id' => $this->team->id, 'advertising_account_id' => $this->account->id,
        'external_id' => 'remote-campaign', 'status' => 'paused', 'budget' => 25, 'budget_type' => 'daily',
    ]);
    config(['services.zernio.mode' => 'direct', 'services.zernio.api_key' => 'test-key', 'services.facebook.graph_version' => 'v23.0']);
    Http::preventStrayRequests();
});

it('applies owned Meta campaign operations and preserves the correct local status', function (string $operation, string $status) {
    Http::fake([
        '*/remote-campaign?*' => Http::response(['account_id' => '123']),
        '*/remote-campaign/insights?*' => Http::response(['data' => [['spend' => '12.00']]]),
        '*/remote-campaign' => Http::response(['success' => true]),
    ]);
    app(AdvertisingManager::class)->execute($this->user, $this->team, $this->campaign, $operation);
    expect($this->campaign->fresh()->status)->toBe($status);
    Http::assertSentCount(2);
    if (in_array($operation, ['activate', 'pause', 'archive'], true)) {
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['status'] === match ($operation) {
            'activate' => 'ACTIVE', 'pause' => 'PAUSED', 'archive' => 'ARCHIVED',
        });
    }
})->with([['update', 'paused'], ['activate', 'active'], ['pause', 'paused'], ['archive', 'archived'], ['analytics', 'paused']]);

it('releases a rejected creation claim so an operator can retry a definite client error', function () {
    $this->campaign->update(['external_id' => null]);
    Http::fake(['*/act_123/campaigns' => Http::sequence()->push(['error' => 'Invalid request'], 400)->push(['id' => 'new-campaign'], 201)]);
    $manager = app(AdvertisingManager::class);
    expect(fn () => $manager->execute($this->user, $this->team, $this->campaign, 'create'))->toThrow(RuntimeException::class, 'HTTP 400');
    expect(data_get($this->campaign->fresh()->metadata, 'creation_pending'))->toBeFalse();
    $manager->execute($this->user, $this->team, $this->campaign, 'create');
    expect($this->campaign->fresh()->external_id)->toBe('new-campaign');
});

it('keeps an uncertain creation claim when the provider returns no campaign identifier', function () {
    $this->campaign->update(['external_id' => null]);
    Http::fake(['*/act_123/campaigns' => Http::response([], 201)]);
    expect(fn () => app(AdvertisingManager::class)->execute($this->user, $this->team, $this->campaign, 'create'))
        ->toThrow(RuntimeException::class, 'campaign identifier');
    expect(data_get($this->campaign->fresh()->metadata, 'creation_pending'))->toBeTrue();
});

it('creates paused Zernio campaigns using the networks supported budget contract', function (string $platform, string $goal, string $expectedGoal) {
    config(['services.zernio.mode' => 'zernio']);
    $this->account->update(['platform' => $platform]);
    $this->campaign->update(['external_id' => null, 'objective' => $goal]);
    Http::fake([
        '*/accounts*' => Http::response(['data' => [['id' => 'own-connection']]]),
        '*/ad-accounts/act_123/campaigns?*' => Http::response(['campaignId' => 'zernio-id', 'platformCampaignId' => 'created-campaign'], 201),
    ]);
    app(AdvertisingManager::class)->execute($this->user, $this->team, $this->campaign, 'create');
    expect($this->campaign->fresh()->external_id)->toBe('created-campaign')->and($this->campaign->fresh()->status)->toBe('paused');
    Http::assertSent(fn ($request) => $request->method() === 'POST' && str_contains($request->url(), 'connectionId=own-connection') && $request['goal'] === $expectedGoal && $request['status'] === 'PAUSED'
        && $request->hasHeader('Idempotency-Key', 'crm-campaign-'.$this->team->id.'-'.$this->campaign->id)
        && ($platform === 'LinkedIn Business' ? ! isset($request['budgetAmount']) : (float) $request['budgetAmount'] === 25.0));
})->with([['Facebook Advertising', 'awareness', 'awareness'], ['LinkedIn Business', 'conversion', 'conversions'], ['Google AdWords', 'consideration', 'traffic']]);

it('changes Zernio campaign status and archives only after remote ownership verification', function (string $operation, string $status) {
    config(['services.zernio.mode' => 'zernio']);
    Http::fake([
        '*/accounts*' => Http::response(['data' => [['id' => 'own-connection']]]),
        '*/ad-accounts/act_123/campaigns?*' => Http::response(['data' => [['platformCampaignId' => 'remote-campaign']]]),
        '*/campaigns/remote-campaign' => Http::response(status: $operation === 'archive' ? 204 : 200),
    ]);
    app(AdvertisingManager::class)->execute($this->user, $this->team, $this->campaign, $operation);
    expect($this->campaign->fresh()->status)->toBe($status);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/campaigns/remote-campaign')
        && ($operation === 'archive' ? $request->method() === 'DELETE' : $request->method() === 'PATCH' && $request->data() === ['status' => $status]));
})->with([['activate', 'active'], ['pause', 'paused'], ['archive', 'archived']]);

it('refuses a Zernio campaign that the workspace connection does not hold', function () {
    config(['services.zernio.mode' => 'zernio']);
    Http::fake([
        '*/accounts*' => Http::response(['data' => [['id' => 'own-connection']]]),
        '*/ad-accounts/act_123/campaigns?*' => Http::response(['data' => []]),
    ]);
    expect(fn () => app(AdvertisingManager::class)->execute($this->user, $this->team, $this->campaign, 'pause'))->toThrow(HttpException::class);
    Http::assertSentCount(2);
});

it('reads delivery metrics of a Zernio campaign', function () {
    config(['services.zernio.mode' => 'zernio']);
    Http::fake([
        '*/accounts*' => Http::response(['data' => [['id' => 'own-connection']]]),
        '*/ad-accounts/act_123/campaigns?*' => Http::response(['data' => [['platformCampaignId' => 'remote-campaign']]]),
        '*/metrics/campaigns?*' => Http::response(['data' => [['campaignId' => 'remote-campaign', 'metrics' => ['spend' => 12]]]]),
    ]);
    $result = app(AdvertisingManager::class)->execute($this->user, $this->team, $this->campaign, 'analytics');
    expect(data_get($result, 'data.0.metrics.spend'))->toBe(12);
    Http::assertSent(fn ($request) => str_contains($request->url(), '/metrics/campaigns') && str_contains($request->url(), 'campaignId=remote-campaign') && str_contains($request->url(), 'metrics=impressions'));
});

it('creates a campaign through the workspace connection that reaches the ad account', function () {
    config(['services.zernio.mode' => 'zernio']);
    $this->account->update(['platform' => 'LinkedIn Business']);
    $this->campaign->update(['external_id' => null]);
    Http::fake([
        '*/accounts*' => Http::response(['data' => [['id' => 'own-connection', 'platform' => 'linkedin'], ['id' => 'expired-ads', 'platform' => 'linkedinads', 'needsReconnection' => true], ['id' => 'own-ads', 'platform' => 'linkedinads', 'needsReconnection' => false]]]),
        '*/ad-accounts/act_123/campaigns?*' => Http::sequence()
            ->push(['error' => ['code' => 'invalid_field_value', 'message' => 'Not an active connection', 'accepted' => ['foreign-ads', 'expired-ads', 'own-ads']]], 422)
            ->push(['campaignId' => null, 'platformCampaignId' => 'created-campaign'], 201),
    ]);
    $result = app(AdvertisingManager::class)->execute($this->user, $this->team, $this->campaign->fresh(), 'create');
    expect($result['campaignId'])->toBe('created-campaign')->and($this->campaign->fresh()->external_id)->toBe('created-campaign');
    Http::assertSent(fn ($request) => $request->method() === 'POST' && str_contains($request->url(), 'connectionId=own-ads'));
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'foreign-ads'));
});

it('never creates a campaign through a connection of another workspace', function () {
    config(['services.zernio.mode' => 'zernio']);
    $this->campaign->update(['external_id' => null]);
    Http::fake([
        '*/accounts*' => Http::response(['data' => [['id' => 'own-connection', 'platform' => 'metaads', 'isActive' => true]]]),
        '*/ad-accounts/act_123/campaigns?*' => Http::response(['error' => ['message' => 'Not an active connection', 'accepted' => ['foreign-ads']]], 422),
    ]);
    expect(fn () => app(AdvertisingManager::class)->execute($this->user, $this->team, $this->campaign->fresh(), 'create'))
        ->toThrow(RuntimeException::class, 'Not an active connection');
    expect(data_get($this->campaign->fresh()->metadata, 'creation_pending'))->toBeFalse();
    Http::assertSentCount(2);
});

it('reads the ad accounts of the Facebook page when the workspace has no Meta Ads connection', function (string $saved) {
    config(['services.zernio.mode' => 'zernio']);
    $this->account->update(['metadata' => ['zernio_account_id' => $saved]]);
    $this->campaign->update(['external_id' => null]);
    Http::fake([
        '*/accounts/page/ad-accounts' => Http::response(['data' => []]),
        '*/accounts?*' => Http::response(['data' => [
            ['id' => 'profile', 'platform' => 'instagram', 'isActive' => true],
            ['id' => 'old-page', 'platform' => 'facebook', 'isActive' => false], ['id' => 'page', 'platform' => 'facebook', 'isActive' => true],
            ['id' => 'old-ads', 'platform' => 'metaads', 'isActive' => false], ['id' => 'managed', 'platform' => 'metaads', 'isActive' => true, 'managedByZernio' => true],
        ]]),
        '*/ad-accounts/act_123/campaigns?*' => Http::response(['platformCampaignId' => 'created-campaign'], 201),
    ]);
    app(AdvertisingManager::class)->execute($this->user, $this->team, $this->campaign->fresh(), 'create');
    Http::assertSentInOrder([
        fn ($request) => str_contains($request->url(), '/accounts?'),
        fn ($request) => str_ends_with($request->url(), '/accounts/page/ad-accounts'),
        fn ($request) => $request->method() === 'POST' && str_contains($request->url(), 'connectionId=page'),
    ]);
})->with(['page', 'profile']);
