<?php

declare(strict_types=1);

namespace Liberu\Payment\GoCardless;

use Liberu\Payment\Contracts\Contracts\PaymentGatewayAdapterContract;
use Liberu\Payment\Contracts\DTOs\ConnectionHealthDto;
use Liberu\Payment\Contracts\DTOs\MerchantAccountContextDto;
use Liberu\Payment\Contracts\DTOs\PaymentCapabilityDescriptorDto;

/**
 * Registered without any capability until it calls the GoCardless API, so the
 * payment orchestrator refuses every operation and webhook for it.
 */
final readonly class GoCardlessPaymentAdapter implements PaymentGatewayAdapterContract
{
    public const UNAVAILABLE = 'GoCardless is not available: this adapter does not contact GoCardless yet.';

    public function providerKey(): string
    {
        return 'gocardless';
    }

    public function descriptor(): PaymentCapabilityDescriptorDto
    {
        return new PaymentCapabilityDescriptorDto(
            providerKey: 'gocardless',
            displayName: 'GoCardless',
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
            providerKey: 'gocardless',
            healthy: false,
            message: self::UNAVAILABLE,
            details: ['implemented' => false],
        );
    }
}
