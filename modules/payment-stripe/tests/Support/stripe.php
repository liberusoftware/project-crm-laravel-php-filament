<?php

declare(strict_types=1);

use Liberu\Payment\Contracts\DTOs\MerchantAccountContextDto;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

/**
 * Fake Stripe HTTP client that records requests and returns queued JSON responses.
 */
function installFakeStripeHttpClient(array $responses): object
{
    $fake = new class($responses) implements ClientInterface
    {
        /** @var list<array{method: string, url: string, headers: array<int, string>, params: array<string, mixed>}> */
        public array $requests = [];

        /** @var list<array{body: array<string, mixed>, status?: int}> */
        private array $queue;

        public function __construct(array $responses)
        {
            $this->queue = $responses;
        }

        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
        {
            $this->requests[] = [
                'method' => strtolower((string) $method),
                'url' => (string) $absUrl,
                'headers' => $headers,
                'params' => $params,
            ];

            $next = array_shift($this->queue) ?? ['body' => [], 'status' => 200];

            return [
                json_encode($next['body'], JSON_THROW_ON_ERROR),
                $next['status'] ?? 200,
                ['Content-Type' => 'application/json'],
            ];
        }
    };

    ApiRequestor::setHttpClient($fake);

    return $fake;
}

function stripeAccount(array $credentials = ['secret_key' => 'sk_test_123'], bool $sandbox = true, ?string $apiVersion = null): MerchantAccountContextDto
{
    return new MerchantAccountContextDto(
        tenantId: 'tenant_1',
        providerKey: 'stripe',
        credentials: $credentials,
        sandbox: $sandbox,
        apiVersion: $apiVersion,
    );
}

function signStripePayload(string $body, string $secret, ?int $timestamp = null): string
{
    $ts = $timestamp ?? time();
    $sig = hash_hmac('sha256', "{$ts}.{$body}", $secret);

    return "t={$ts},v1={$sig}";
}
