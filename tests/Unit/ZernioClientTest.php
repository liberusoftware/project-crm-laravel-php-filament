<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Liberu\CRM\Advertising\Services\ZernioAdvertisingService;
use Liberu\CRM\ChannelGateway\Services\Zernio\ZernioClient;
use Liberu\CRM\ChannelGateway\Services\Zernio\ZernioException;
use Liberu\CRM\ChannelGateway\Services\Zernio\ZernioPublisher;
use Liberu\CRM\ChannelGateway\Services\Zernio\ZernioTenantService;
use Liberu\CRM\MarketingResources\Models\SocialMediaPost;
use Liberu\Foundation\Organizations\Models\Team;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ZernioClientTest extends TestCase
{
    use RefreshDatabase;

    public function test_client_authenticates_and_posts_using_zernio_contract(): void
    {
        config()->set('services.zernio.api_key', 'sk_'.str_repeat('a', 64));
        Http::fake(['https://api.zernio.com/*' => Http::response(['id' => 'post_1', 'status' => 'publishing'], 202)]);
        $post = SocialMediaPost::factory()->create(['content' => 'Hello', 'link' => 'https://example.com/launch', 'platforms' => ['twitter']]);

        $result = app(ZernioPublisher::class)->publish($post, [['platform' => 'twitter', 'account_id' => 'account_1']]);

        self::assertSame('post_1', $result['id']);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.zernio.com/v2/posts'
            && $request->hasHeader('Authorization', 'Bearer sk_'.str_repeat('a', 64))
            && $request->hasHeader('Idempotency-Key')
            && $request['content'] === "Hello\nhttps://example.com/launch"
            && ! isset($request['link'])
            && data_get($request->data(), 'platforms.0.accountId') === 'account_1');
    }

    public function test_installs_that_still_configure_the_v1_url_call_v2(): void
    {
        config()->set('services.zernio.api_key', 'sk_'.str_repeat('a', 64));
        config()->set('services.zernio.base_url', 'https://zernio.com/api/v1');
        Http::fake(['https://api.zernio.com/v2/posts/post_1' => Http::response(['id' => 'post_1'])]);

        self::assertSame('post_1', app(ZernioClient::class)->getPost('post_1')['id']);
    }

    public function test_a_custom_base_url_is_kept(): void
    {
        config()->set('services.zernio.api_key', 'sk_'.str_repeat('a', 64));
        config()->set('services.zernio.base_url', 'https://proxy.example.test/zernio/');
        Http::fake(['https://proxy.example.test/zernio/posts/post_1' => Http::response(['id' => 'post_1'])]);

        self::assertSame('post_1', app(ZernioClient::class)->getPost('post_1')['id']);
    }

    public function test_errors_carry_the_message_and_status_from_the_api(): void
    {
        config()->set('services.zernio.api_key', 'sk_'.str_repeat('a', 64));
        Http::fake(['*/posts' => Http::response(['error' => ['code' => 'unknown_field', 'message' => 'Unknown field "link".']], 400)]);

        $this->expectException(ZernioException::class);
        $this->expectExceptionCode(400);
        $this->expectExceptionMessage('Unknown field "link".');
        app(ZernioClient::class)->createPost(['link' => 'https://example.com']);
    }

    public function test_accounts_are_read_from_every_page(): void
    {
        config()->set('services.zernio.api_key', 'sk_'.str_repeat('a', 64));
        Http::fake(['*/accounts*' => Http::sequence()
            ->push(['data' => [['id' => 'one']], 'pagination' => ['nextCursor' => 'next', 'hasMore' => true]])
            ->push(['data' => [['id' => 'two']], 'pagination' => ['nextCursor' => null, 'hasMore' => false]])]);

        self::assertSame(['one', 'two'], array_column(app(ZernioClient::class)->listAccounts('team-profile'), 'id'));
        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'cursor=next') && str_contains($request->url(), 'profileId=team-profile'));
    }

    #[DataProvider('connectionRequests')]
    public function test_connections_open_the_hosted_login_of_each_network(string $platform, array $expected): void
    {
        config()->set('services.zernio.api_key', 'sk_'.str_repeat('a', 64));
        Http::fake(['*/connections' => Http::response(['id' => 'connection_1', 'authUrl' => 'https://example.com/login'], 201)]);

        app(ZernioClient::class)->getConnectUrl($platform, 'team-profile', 'https://crm.example.com/connections');

        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && $request->data() === ['platform' => $platform, 'profileId' => 'team-profile'] + $expected);
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function connectionRequests(): array
    {
        $redirect = ['redirectUrl' => 'https://crm.example.com/connections'];

        return [
            'facebook' => ['facebook', $redirect + ['hostedSelection' => true]],
            'whatsapp' => ['whatsapp', $redirect + ['signup' => 'hosted']],
            'bluesky' => ['bluesky', $redirect],
            'telegram' => ['telegram', []],
        ];
    }

    public function test_missing_configuration_and_missing_account_fail_closed(): void
    {
        $post = SocialMediaPost::factory()->create(['platforms' => ['twitter']]);
        $this->expectException(ZernioException::class);
        app(ZernioPublisher::class)->publish($post, ['twitter']);
    }

    public function test_publisher_reports_when_every_target_has_an_account(): void
    {
        config()->set('services.zernio.api_key', 'sk_'.str_repeat('a', 64));
        self::assertTrue(app(ZernioPublisher::class)->canPublish([['platform' => 'twitter', 'account_id' => 'account_1']]));
        self::assertFalse(app(ZernioPublisher::class)->canPublish(['twitter']));
    }

    public function test_team_profile_is_provisioned_and_persisted(): void
    {
        config()->set('services.zernio.api_key', 'sk_'.str_repeat('a', 64));
        Http::fake([
            'https://api.zernio.com/v2/profiles' => Http::response(['id' => 'profile_team_1'], 201),
        ]);

        $team = Team::factory()->create();
        $profileId = app(ZernioTenantService::class)->ensureProfile($team);

        self::assertSame('profile_team_1', $profileId);
        self::assertSame('profile_team_1', $team->fresh()->zernio_profile_id);
        Http::assertSent(fn ($request): bool => data_get($request->data(), 'name') === 'crm_team_'.$team->id
            && Str::isUuid($request->header('Idempotency-Key')[0] ?? ''));
    }

    public function test_team_profile_connect_rejects_unsupported_platform(): void
    {
        $team = Team::factory()->create(['zernio_profile_id' => 'profile_team_1']);

        $this->expectException(ZernioException::class);
        app(ZernioTenantService::class)->connectUrl($team, 'unknown');
    }

    public function test_team_post_rejects_an_account_from_another_profile(): void
    {
        config()->set('services.zernio.api_key', 'sk_'.str_repeat('a', 64));
        $team = Team::factory()->create(['zernio_profile_id' => 'profile_team_1']);
        Http::fake([
            'https://api.zernio.com/v2/accounts*' => Http::response([
                'data' => [['id' => 'team_account', 'platform' => 'twitter']],
            ]),
        ]);
        $post = SocialMediaPost::factory()->create([
            'team_id' => $team->id,
            'platforms' => [['platform' => 'twitter', 'account_id' => 'other_team_account']],
        ]);

        $this->expectException(ZernioException::class);
        app(ZernioPublisher::class)->publish($post, $post->platforms);
    }

    public function test_team_analytics_and_advertising_always_override_global_profile(): void
    {
        config()->set('services.zernio.api_key', 'sk_'.str_repeat('a', 64));
        config()->set('services.zernio.profile_id', 'global-profile');
        $team = Team::factory()->create(['zernio_profile_id' => 'team-profile']);
        Http::fake([
            'https://api.zernio.com/v2/metrics/posts*' => Http::response(['data' => []]),
            'https://api.zernio.com/v2/ad-accounts/all/ads*' => Http::response(['data' => []]),
        ]);

        app(ZernioTenantService::class)->analytics($team, ['profileId' => 'caller-profile']);
        app(ZernioAdvertisingService::class)->listAds($team, ['profileId' => 'caller-profile']);

        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'profileId=team-profile'));
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'global-profile') || str_contains($request->url(), 'caller-profile'));
    }

    public function test_analytics_of_one_post_leave_out_rows_of_other_profiles(): void
    {
        config()->set('services.zernio.api_key', 'sk_'.str_repeat('a', 64));
        $team = Team::factory()->create(['zernio_profile_id' => 'team-profile']);
        Http::fake(['*/metrics/posts*' => Http::response(['data' => [
            ['profileId' => 'team-profile', 'platform' => 'twitter'], ['profileId' => 'foreign-profile', 'platform' => 'facebook'],
        ]])]);

        $response = app(ZernioTenantService::class)->analytics($team, ['postId' => 'post_1']);

        self::assertSame(['twitter'], array_column($response['data'], 'platform'));
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'postId=post_1') && ! str_contains($request->url(), 'profileId'));
    }

    public function test_inbox_reply_names_the_conversation_and_its_account(): void
    {
        config()->set('services.zernio.api_key', 'sk_'.str_repeat('a', 64));
        Http::fake(['https://api.zernio.com/v2/messages' => Http::response(['conversationId' => 'conversation_1', 'messageId' => 'message_1'])]);

        app(ZernioClient::class)->sendInboxMessage('conversation_1', 'account_1', 'Reply');

        Http::assertSent(fn ($request): bool => $request->hasHeader('Idempotency-Key')
            && $request->data() === ['conversationId' => 'conversation_1', 'accountId' => 'account_1', 'message' => 'Reply']);
    }
}
