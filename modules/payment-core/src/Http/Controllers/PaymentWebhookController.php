<?php

declare(strict_types=1);

namespace Liberu\Payment\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Liberu\Payment\Core\Exceptions\GatewayUnavailableException;
use Liberu\Payment\Core\Exceptions\WebhookNotConfiguredException;
use Liberu\Payment\Core\Exceptions\WebhookVerificationFailedException;
use Liberu\Payment\Core\Services\WebhookProcessor;

final class PaymentWebhookController
{
    public function __invoke(Request $request, WebhookProcessor $processor, string $provider): JsonResponse
    {
        try {
            $result = $processor->handle($provider, $request->getContent(), $request->headers->all());
        } catch (GatewayUnavailableException) {
            return new JsonResponse(['error' => 'Unknown payment gateway.'], 404);
        } catch (WebhookNotConfiguredException $e) {
            // 503 makes the provider retry, so no event is lost once the secret is set.
            Log::warning($e->getMessage());

            return new JsonResponse(['error' => 'Webhooks are not configured for this gateway.'], 503);
        } catch (WebhookVerificationFailedException) {
            return new JsonResponse(['error' => 'Invalid signature.'], 400);
        }

        return new JsonResponse(['status' => $result]);
    }
}
