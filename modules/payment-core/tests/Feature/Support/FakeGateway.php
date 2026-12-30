<?php

declare(strict_types=1);

namespace Liberu\Payment\Core\Tests\Support;

use Liberu\Payment\Contracts\Contracts\ConfigurableGatewayContract;
use Liberu\Payment\Contracts\Contracts\HostedCheckoutContract;
use Liberu\Payment\Contracts\Contracts\MerchantWebhookVerifierContract;
use Liberu\Payment\Contracts\Contracts\PaymentCaptureAndRefundContract;
use Liberu\Payment\Contracts\Contracts\PaymentGatewayAdapterContract;
use Liberu\Payment\Contracts\Contracts\PaymentIntentServiceContract;
use Liberu\Payment\Contracts\DTOs\CancelPaymentIntentCommand;
use Liberu\Payment\Contracts\DTOs\CapturePaymentCommand;
use Liberu\Payment\Contracts\DTOs\ConfirmPaymentIntentCommand;
use Liberu\Payment\Contracts\DTOs\ConnectionHealthDto;
use Liberu\Payment\Contracts\DTOs\CreateHostedCheckoutCommand;
use Liberu\Payment\Contracts\DTOs\CreatePaymentIntentCommand;
use Liberu\Payment\Contracts\DTOs\GatewayCredentialField;
use Liberu\Payment\Contracts\DTOs\HostedCheckoutSessionDto;
use Liberu\Payment\Contracts\DTOs\MerchantAccountContextDto;
use Liberu\Payment\Contracts\DTOs\MerchantWebhookEventDto;
use Liberu\Payment\Contracts\DTOs\MoneyAmount;
use Liberu\Payment\Contracts\DTOs\PaymentCapabilityDescriptorDto;
use Liberu\Payment\Contracts\DTOs\PaymentCaptureResultDto;
use Liberu\Payment\Contracts\DTOs\PaymentIntentResultDto;
use Liberu\Payment\Contracts\DTOs\PaymentRefundResultDto;
use Liberu\Payment\Contracts\DTOs\PaymentVoidResultDto;
use Liberu\Payment\Contracts\DTOs\RawWebhookPayloadDto;
use Liberu\Payment\Contracts\DTOs\RefundPaymentCommand;
use Liberu\Payment\Contracts\DTOs\VoidPaymentCommand;
use Liberu\Payment\Contracts\Enums\PaymentLifecycleState;
use LogicException;
use RuntimeException;

/** A configurable gateway that records calls and answers as a test tells it to. */
final class FakeGateway implements ConfigurableGatewayContract, HostedCheckoutContract, MerchantWebhookVerifierContract, PaymentCaptureAndRefundContract, PaymentGatewayAdapterContract, PaymentIntentServiceContract
{
    /** @var list<array{string, object}> */
    public array $calls = [];

    public PaymentLifecycleState $intentState = PaymentLifecycleState::Captured;

    public ?int $capturedMinor = null;

    public ?\Throwable $throw = null;

    public PaymentLifecycleState $refundState = PaymentLifecycleState::Refunded;

    public ?HostedCheckoutSessionDto $session = null;

    public bool $healthy = true;

    public function __construct(private readonly string $key = 'fake') {}

    public function providerKey(): string
    {
        return $this->key;
    }

    public function descriptor(): PaymentCapabilityDescriptorDto
    {
        return new PaymentCapabilityDescriptorDto($this->key, 'Fake Pay', ['card', 'bank_transfer'], ['USD', 'GBP']);
    }

    public function credentialFields(): array
    {
        return [
            new GatewayCredentialField('secret_key', 'Secret key'),
            new GatewayCredentialField('webhook_secret', 'Webhook signing secret'),
            new GatewayCredentialField('account_label', 'Account label', secret: false, required: false),
        ];
    }

    public function testConnection(MerchantAccountContextDto $account): ConnectionHealthDto
    {
        $this->calls[] = ['testConnection', $account];
        if ($this->throw !== null) {
            throw $this->throw;
        }

        return new ConnectionHealthDto($this->key, $this->healthy, $this->healthy ? 'Connected.' : 'Rejected key '.($account->credentials['secret_key'] ?? ''));
    }

    public function createIntent(CreatePaymentIntentCommand $command): PaymentIntentResultDto
    {
        $this->calls[] = ['createIntent', $command];
        if ($this->throw !== null) {
            throw $this->throw;
        }

        return new PaymentIntentResultDto(
            providerKey: $this->key,
            providerIntentId: 'pi_'.$command->idempotencyKey,
            state: $this->intentState,
            amount: new MoneyAmount($this->capturedMinor ?? $command->amount->amountMinor, $command->amount->currency),
            rawMetadata: $this->intentState === PaymentLifecycleState::Failed ? ['failure_message' => 'Card declined.'] : [],
        );
    }

    public function confirmIntent(ConfirmPaymentIntentCommand $command): PaymentIntentResultDto
    {
        throw new LogicException('Not used.');
    }

    public function cancelIntent(CancelPaymentIntentCommand $command): PaymentIntentResultDto
    {
        throw new LogicException('Not used.');
    }

    public function capture(CapturePaymentCommand $command): PaymentCaptureResultDto
    {
        throw new LogicException('Not used.');
    }

    public function voidAuthorization(VoidPaymentCommand $command): PaymentVoidResultDto
    {
        throw new LogicException('Not used.');
    }

    public function refund(RefundPaymentCommand $command): PaymentRefundResultDto
    {
        $this->calls[] = ['refund', $command];

        return new PaymentRefundResultDto($this->key, $command->providerReference, 're_'.$command->idempotencyKey, $this->refundState, $command->amount);
    }

    public function createCheckoutSession(CreateHostedCheckoutCommand $command): HostedCheckoutSessionDto
    {
        $this->calls[] = ['createCheckoutSession', $command];
        if ($this->throw !== null) {
            throw $this->throw;
        }

        return new HostedCheckoutSessionDto($this->key, 'cs_'.$command->idempotencyKey, PaymentLifecycleState::RequiresCustomerAction, 'https://pay.test/cs_'.$command->idempotencyKey);
    }

    public function retrieveCheckoutSession(MerchantAccountContextDto $account, string $sessionId): HostedCheckoutSessionDto
    {
        $this->calls[] = ['retrieveCheckoutSession', $account];

        return $this->session ?? new HostedCheckoutSessionDto($this->key, $sessionId, PaymentLifecycleState::RequiresCustomerAction);
    }

    /** Signs with HMAC-SHA256 of the body in an x-fake-signature header. */
    public function verifyAndParse(RawWebhookPayloadDto $payload): MerchantWebhookEventDto
    {
        $signature = $payload->headers['x-fake-signature'] ?? '';
        $signature = is_array($signature) ? (string) ($signature[0] ?? '') : (string) $signature;
        if ($payload->signingSecret === '' || ! hash_equals(hash_hmac('sha256', $payload->rawBody, $payload->signingSecret), $signature)) {
            throw new RuntimeException('Bad signature.');
        }

        $data = json_decode($payload->rawBody, true, flags: JSON_THROW_ON_ERROR);
        $amount = isset($data['amount']) ? new MoneyAmount((int) $data['amount'], (string) ($data['currency'] ?? 'USD')) : null;

        return new MerchantWebhookEventDto(
            providerKey: (string) ($data['provider'] ?? $this->key),
            providerEventId: (string) ($data['id'] ?? ''),
            eventType: (string) ($data['type'] ?? 'unknown'),
            providerReference: $data['reference'] ?? null,
            targetState: isset($data['state']) ? PaymentLifecycleState::from((string) $data['state']) : null,
            amount: $amount,
            payload: $data,
        );
    }

    public static function sign(string $body, string $secret): string
    {
        return hash_hmac('sha256', $body, $secret);
    }
}
