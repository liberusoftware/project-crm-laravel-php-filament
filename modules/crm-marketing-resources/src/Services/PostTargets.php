<?php

declare(strict_types=1);

namespace Liberu\CRM\MarketingResources\Services;

use Liberu\Foundation\Integrations\Enums\SocialPlatform;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\CRM\ChannelGateway\Services\Zernio\ZernioTenantService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class PostTargets
{
    public function __construct(private readonly ZernioTenantService $tenants, private readonly PlatformConfiguration $configuration) {}

    public function options(Team $team): array
    {
        if ($this->configuration->provider() === 'direct') {
            return array_intersect_key(SocialPlatform::options(), array_flip(DirectPostPublisher::PLATFORMS));
        }
        $options = [];
        try {
            foreach ($this->tenants->accounts($team) as $account) {
                if (isset($account['platform'], $account['id']) && in_array($account['platform'], ZernioTenantService::PLATFORMS, true)) {
                    $options[$account['platform'].'::'.$account['id']] = ucfirst($account['platform']).' — '.($account['displayName'] ?? $account['username'] ?? $account['id']);
                }
            }
        } catch (\Throwable $exception) {
            report($exception);
        }

        return ['Connected accounts' => $options, 'Channels for draft planning' => SocialPlatform::options()];
    }

    public function normalize(Team $team, array $targets, string $provider): array
    {
        $normalized = [];
        $owned = null;
        foreach ($targets as $target) {
            if (is_string($target) && str_contains($target, '::')) {
                [$platform, $id] = explode('::', $target, 2);
                $target = ['platform' => $platform, 'account_id' => $id];
            }
            if ($provider === 'zernio' && is_array($target)) {
                $data = Validator::make($target, ['platform' => ['required', Rule::in(ZernioTenantService::PLATFORMS)], 'account_id' => ['required', 'string', 'max:255']])->validate();
                $owned ??= $this->tenants->accounts($team);
                if (! collect($owned)->contains(fn ($account) => ($account['platform'] ?? null) === $data['platform'] && ($account['id'] ?? null) === $data['account_id'])) {
                    throw ValidationException::withMessages(['platforms' => 'Choose a connected account in this workspace.']);
                }
                $normalized[] = $data;
            } else {
                $data = Validator::make(['platform' => $target], ['platform' => ['required', 'string', Rule::in($provider === 'zernio' ? ZernioTenantService::PLATFORMS : DirectPostPublisher::PLATFORMS)]])->validate();
                $normalized[] = $data['platform'];
            }
        }

        return $normalized;
    }
}
