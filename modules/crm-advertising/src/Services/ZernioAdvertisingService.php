<?php

declare(strict_types=1);

namespace Liberu\CRM\Advertising\Services;


use Liberu\CRM\ChannelGateway\Services\Zernio\ZernioClient;
use Liberu\CRM\ChannelGateway\Services\Zernio\ZernioTenantService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

final class ZernioAdvertisingService
{
    public function __construct(private readonly ZernioClient $client) {}

    /** @return array<string, mixed> */
    public function listAds(Model $team, array $filters = []): array
    {
        $filters['profileId'] = app(ZernioTenantService::class)->ensureProfile($team);

        return $this->client->listAds((string) ($filters['adAccountId'] ?? 'all'), Arr::except($filters, ['adAccountId']));
    }

    /** @return array<string, mixed> */
    public function campaignAnalytics(Model $team, string $campaignId, array $filters = []): array
    {
        return $this->client->getCampaignAnalytics($campaignId, $filters);
    }

    /** @return array<string, mixed> */
    public function adAnalytics(Model $team, string $adId, array $filters = []): array
    {
        return $this->client->getAdAnalytics($adId, $filters);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function createCampaign(Model $team, array $payload): array
    {
        return $this->client->createCampaign((string) $payload['adAccountId'], (string) $payload['accountId'], Arr::except($payload, ['adAccountId', 'accountId']));
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function updateCampaign(Model $team, string $campaignId, array $payload): array
    {
        return $this->client->updateCampaign($campaignId, Arr::except($payload, ['platform', 'accountId']));
    }
}
