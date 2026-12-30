<?php

declare(strict_types=1);

namespace Liberu\Payment\Paddle;

use Liberu\Payment\Contracts\Contracts\PaymentGatewayAdapterContract;
use Liberu\Payment\Contracts\DTOs\ConnectionHealthDto;
use Liberu\Payment\Contracts\DTOs\MerchantAccountContextDto;
use Liberu\Payment\Contracts\DTOs\PaymentCapabilityDescriptorDto;

/**
 * Registered without any capability until it calls the Paddle API, so the
 * payment orchestrator refuses every operation and webhook for it.
 */
final readonly class PaddlePaymentAdapter implements PaymentGatewayAdapterContract
{
    public const UNAVAILABLE = 'Paddle is not available: this adapter does not contact Paddle yet.';

    public function providerKey(): string
    {
        return 'paddle';
    }

    public function descriptor(): PaymentCapabilityDescriptorDto
    {
        return new PaymentCapabilityDescriptorDto(
            providerKey: 'paddle',
            displayName: 'Paddle Billing',
            supportedMethods: [],
            supportedCurrencies: [],
            supportsAuthorizeOnly: false,
            supportsPartialCapture: false,
            supportsPartialRefund: false,
            supportsVaulting: false,
            supportsMandates: false,
            supportsDisputes: false,
            supportsSettlementReconciliation: false,
            supportsPosTerminal: false,
            isMerchantOfRecord: true,
        );
    }

    public function testConnection(MerchantAccountContextDto $account): ConnectionHealthDto
    {
        return new ConnectionHealthDto(
            providerKey: 'paddle',
            healthy: false,
            message: self::UNAVAILABLE,
            details: ['implemented' => false],
        );
    }
}
