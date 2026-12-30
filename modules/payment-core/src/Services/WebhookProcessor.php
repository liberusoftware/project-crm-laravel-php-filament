<?php

declare(strict_types=1);

namespace Liberu\Payment\Core\Services;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Liberu\Payment\Contracts\Contracts\PaymentGatewayRegistryContract;
use Liberu\Payment\Contracts\DTOs\MerchantWebhookEventDto;
use Liberu\Payment\Contracts\DTOs\RawWebhookPayloadDto;
use Liberu\Payment\Core\Events\ProviderWebhookReceived;
use Liberu\Payment\Core\Exceptions\GatewayUnavailableException;
use Liberu\Payment\Core\Exceptions\WebhookNotConfiguredException;
use Liberu\Payment\Core\Exceptions\WebhookVerificationFailedException;
use Liberu\Payment\Core\Models\WebhookEvent;
use Throwable;

/**
 * Verifies a provider webhook against the configured signing secret, records it once and
 * applies it to the ledger. With no secret configured every webhook is refused. An event
 * that failed to process is processed again when the provider redelivers it; one that
 * was processed is acknowledged without being applied twice.
 */
final class WebhookProcessor
{
    public const PROCESSED = 'processed';

    public const DUPLICATE = 'duplicate';

    public function __construct(
        private readonly PaymentGatewayRegistryContract $registry,
        private readonly GatewayConfigurationRepository $configuration,
        private readonly PaymentOrchestrator $orchestrator,
        private readonly PaymentService $payments,
        private readonly Dispatcher $events,
    ) {}

    /** @param array<string, string|list<string>> $headers */
    public function handle(string $providerKey, string $rawBody, array $headers): string
    {
        if (! $this->registry->has($providerKey)) {
            throw GatewayUnavailableException::for($providerKey, 'its module is not installed or not enabled');
        }

        $event = $this->verify(strtolower($providerKey), $rawBody, $headers);
        $inbox = $this->record($event);
        if ($inbox->status === WebhookEvent::PROCESSED) {
            return self::DUPLICATE;
        }

        $inbox->forceFill(['attempts' => $inbox->attempts + 1])->save();

        try {
            DB::transaction(function () use ($event, $inbox): void {
                $payment = $this->payments->applyProviderEvent($event);
                $this->events->dispatch(new ProviderWebhookReceived($event, $payment));
                $inbox->forceFill(['status' => WebhookEvent::PROCESSED, 'processed_at' => now(), 'error' => null])->save();
            });
        } catch (Throwable $e) {
            $inbox->forceFill(['status' => WebhookEvent::FAILED, 'error' => mb_substr($e->getMessage(), 0, 1000)])->save();

            throw $e;
        }

        return self::PROCESSED;
    }

    /** @param array<string, string|list<string>> $headers */
    private function verify(string $providerKey, string $rawBody, array $headers): MerchantWebhookEventDto
    {
        $settings = $this->configuration->settings($providerKey);
        // The current mode's secret first; the other mode's still verifies events sent while switching.
        $secrets = array_values(array_unique(array_filter([
            $settings->credentialsFor()['webhook_secret'] ?? null,
            $settings->credentialsFor($settings->mode->other())['webhook_secret'] ?? null,
        ], 'filled')));

        if ($secrets === []) {
            throw new WebhookNotConfiguredException("No webhook signing secret is configured for [{$providerKey}].");
        }

        foreach ($secrets as $secret) {
            try {
                $event = $this->orchestrator->verifyWebhook(new RawWebhookPayloadDto($providerKey, $rawBody, $headers, $secret));
            } catch (Throwable) {
                continue;
            }

            if ($event->providerEventId !== '' && strtolower($event->providerKey) === $providerKey) {
                return $event;
            }
        }

        throw new WebhookVerificationFailedException("The [{$providerKey}] webhook signature did not verify.");
    }

    private function record(MerchantWebhookEventDto $event): WebhookEvent
    {
        $key = ['provider_key' => strtolower($event->providerKey), 'provider_event_id' => $event->providerEventId];

        // firstOrCreate inserts first and falls back to reading the row a concurrent delivery created.
        return WebhookEvent::query()->firstOrCreate($key, ['event_type' => $event->eventType, 'payload' => $event->payload]);
    }
}
