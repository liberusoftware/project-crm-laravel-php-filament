<?php

declare(strict_types=1);

namespace Liberu\Payment\Square;

use Liberu\Payment\Contracts\Contracts\PaymentGatewayAdapterContract;
use Liberu\Payment\Contracts\DTOs\ConnectionHealthDto;
use Liberu\Payment\Contracts\DTOs\MerchantAccountContextDto;
use Liberu\Payment\Contracts\DTOs\PaymentCapabilityDescriptorDto;

/**
 * Registered without any capability until it calls the Square API, so the
 * payment orchestrator refuses every operation and webhook for it.
 */
final readonly class SquarePaymentAdapter implements PaymentGatewayAdapterContract
{
    public const UNAVAILABLE = 'Square is not available: this adapter does not contact Square yet.';

    public function providerKey(): string
    {
        return 'square';
    }

    public function descriptor(): PaymentCapabilityDescriptorDto
    {
        return new PaymentCapabilityDescriptorDto(
            providerKey: 'square',
            displayName: 'Square',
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
            isMerchantOfRecord: false,
        );
    }

    public function testConnection(MerchantAccountContextDto $account): ConnectionHealthDto
    {
        return new ConnectionHealthDto(
            providerKey: 'square',
            healthy: false,
            message: self::UNAVAILABLE,
            details: ['implemented' => false],
        );
    }
}
