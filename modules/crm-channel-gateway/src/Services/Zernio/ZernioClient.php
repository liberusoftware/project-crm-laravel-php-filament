<?php

declare(strict_types=1);

namespace Liberu\CRM\ChannelGateway\Services\Zernio;

use Liberu\CRM\MarketingResources\Services\PlatformConfiguration;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class ZernioClient
{
    public const BASE_URL = 'https://api.zernio.com/v2';

    private const V1_BASE_URLS = ['https://zernio.com/api/v1', 'https://www.zernio.com/api/v1', 'https://api.zernio.com/v1'];

    private const PAGE_SIZE = 100;

    private const CAMPAIGN_METRICS = 'impressions,clicks,spend,reach,cpc,cpm,ctr';

    public function request(): PendingRequest
    {
        $apiKey = (string) app(PlatformConfiguration::class)->credential('zernio_api_key', config('services.zernio.api_key'));
        if ($apiKey === '') {
            throw new ZernioException('Zernio is not configured.');
        }

        return Http::baseUrl($this->baseUrl())
            ->acceptJson()
            ->asJson()
            ->withToken($apiKey)
            ->timeout(max(1, (int) config('services.zernio.timeout', 30)));
    }

    /** @return array<string, mixed> */
    public function createPost(array $payload, ?string $idempotencyKey = null): array
    {
        return $this->send('post', '/posts', $payload, [], $this->idempotencyHeader($idempotencyKey));
    }

    /** @return array<string, mixed> */
    public function createProfile(string $name, ?string $description = null): array
    {
        return $this->send('post', '/profiles', array_filter([
            'name' => $name,
            'description' => $description,
        ], static fn (mixed $value): bool => $value !== null), [], $this->idempotencyHeader());
    }

    /** @return array<string, mixed> */
    public function getPost(string $postId): array
    {
        return $this->send('get', '/posts/'.rawurlencode($postId));
    }

    /** @return array<string, mixed> */
    public function listPosts(array $query = []): array
    {
        return $this->send('get', '/posts', $query);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function updatePost(string $postId, array $payload): array
    {
        return $this->send('patch', '/posts/'.rawurlencode($postId), $payload);
    }

    /** @return array<string, mixed> */
    public function validatePost(array $payload): array
    {
        return $this->send('post', '/posts/validations', $payload);
    }

    /** @return list<array<string, mixed>> */
    public function listAccounts(?string $profileId = null): array
    {
        $accounts = [];
        $cursor = null;
        do {
            $page = $this->send('get', '/accounts', array_filter(['profileId' => $profileId, 'limit' => self::PAGE_SIZE, 'cursor' => $cursor]));
            if (! is_array($page['data'] ?? null)) {
                throw new ZernioException('Zernio returned an invalid account list.');
            }
            array_push($accounts, ...array_values(array_filter($page['data'], 'is_array')));
            $cursor = data_get($page, 'pagination.nextCursor');
        } while (is_string($cursor) && $cursor !== '');

        return $accounts;
    }

    /** @return array<string, mixed> */
    public function getConnectUrl(string $platform, string $profileId, ?string $redirectUrl = null): array
    {
        $login = match ($platform) {
            'telegram' => [],
            'bluesky' => ['redirectUrl' => $redirectUrl],
            'whatsapp' => ['redirectUrl' => $redirectUrl, 'signup' => 'hosted'],
            default => ['redirectUrl' => $redirectUrl, 'hostedSelection' => true],
        };

        return $this->send('post', '/connections', array_filter(['platform' => $platform, 'profileId' => $profileId] + $login));
    }

    /** @return array<string, mixed> */
    public function getAnalytics(array $query = []): array
    {
        return $this->send('get', '/metrics/posts', $query);
    }

    /** @return array<string, mixed> */
    public function getInboxAnalytics(array $query = []): array
    {
        return $this->send('get', '/metrics/inbox', $query);
    }

    /** @return array<string, mixed> */
    public function getCampaignAnalytics(string $campaignId, array $query = []): array
    {
        return $this->send('get', '/metrics/campaigns', $query + ['campaignId' => $campaignId, 'metrics' => self::CAMPAIGN_METRICS]);
    }

    /** @return array<string, mixed> */
    public function getAdAnalytics(string $adId, array $query = []): array
    {
        return $this->send('get', '/metrics/ads', $query + ['adId' => $adId]);
    }

    /** @return array<string, mixed> */
    public function listAds(string $adAccountId = 'all', array $query = []): array
    {
        return $this->send('get', '/ad-accounts/'.rawurlencode($adAccountId).'/ads', $query);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function createCampaign(string $adAccountId, string $connectionId, array $payload, ?string $idempotencyKey = null): array
    {
        return $this->send('post', '/ad-accounts/'.rawurlencode($adAccountId).'/campaigns', $payload, ['connectionId' => $connectionId], $this->idempotencyHeader($idempotencyKey));
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function updateCampaign(string $campaignId, array $payload): array
    {
        return $this->send('patch', '/campaigns/'.rawurlencode($campaignId), $payload);
    }

    /** @return array<string, mixed> */
    public function listConnectionAdAccounts(string $connectionId): array
    {
        return $this->send('get', '/accounts/'.rawurlencode($connectionId).'/ad-accounts');
    }

    /** @return array<string, mixed> */
    public function listCampaigns(string $adAccountId, array $query = []): array
    {
        return $this->send('get', '/ad-accounts/'.rawurlencode($adAccountId).'/campaigns', $query);
    }

    /** @return array<string, mixed> */
    public function deleteCampaign(string $id): array
    {
        return $this->send('delete', '/campaigns/'.rawurlencode($id));
    }

    public function deletePost(string $id): array
    {
        return $this->send('delete', '/posts/'.rawurlencode($id));
    }

    /** @return array<string, mixed> */
    public function listConversations(array $query = []): array
    {
        return $this->send('get', '/conversations', $query);
    }

    /** @return array<string, mixed> */
    public function getConversation(string $conversationId, array $query = []): array
    {
        return $this->send('get', '/conversations/'.rawurlencode($conversationId), [], $query);
    }

    /** @return array<string, mixed> */
    public function listComments(array $query = []): array
    {
        return $this->send('get', '/comments/posts', $query);
    }

    /** @return array<string, mixed> */
    public function listReviews(array $query = []): array
    {
        return $this->send('get', '/reviews', $query);
    }

    /** @return array<string, mixed> */
    public function replyToComment(string $commentId, string $message): array
    {
        return $this->send('post', '/comments/'.rawurlencode($commentId).'/replies', ['text' => $message], [], $this->idempotencyHeader());
    }

    /** @return array<string, mixed> */
    public function sendInboxMessage(string $conversationId, string $accountId, string $message): array
    {
        return $this->send('post', '/messages', [
            'conversationId' => $conversationId,
            'accountId' => $accountId,
            'message' => $message,
        ], [], $this->idempotencyHeader());
    }

    private function baseUrl(): string
    {
        $configured = rtrim((string) config('services.zernio.base_url'), '/');

        return $configured === '' || in_array($configured, self::V1_BASE_URLS, true) ? self::BASE_URL : $configured;
    }

    /** @return array{Idempotency-Key: string} */
    private function idempotencyHeader(?string $key = null): array
    {
        return ['Idempotency-Key' => $key ?? (string) Str::uuid()];
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function send(string $method, string $uri, array $payload = [], array $query = [], array $headers = []): array
    {
        if ($query !== []) {
            $uri .= '?'.http_build_query($query);
        }

        $request = $this->request()->withHeaders($headers);
        $response = $method === 'get'
            ? $request->get($uri, $payload)
            : $request->{$method}($uri, $payload);

        return $this->parse($response, $uri);
    }

    /** @return array<string, mixed> */
    private function parse(Response $response, string $uri): array
    {
        if ($response->successful()) {
            $json = $response->json();

            return is_array($json) ? $json : [];
        }

        $error = $response->json('error.message') ?? $response->json('error');
        $message = is_string($error) ? $error : $response->reason();
        throw new ZernioException("Zernio request failed for {$uri}: {$message}", $response->status(), null, array_values((array) $response->json('error.accepted')));
    }
}
