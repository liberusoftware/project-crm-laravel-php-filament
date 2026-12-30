<?php

declare(strict_types=1);

namespace Liberu\Payment\PayPal;

use Liberu\Payment\Contracts\Contracts\PaymentGatewayAdapterContract;
use Liberu\Payment\Contracts\DTOs\ConnectionHealthDto;
use Liberu\Payment\Contracts\DTOs\MerchantAccountContextDto;
use Liberu\Payment\Contracts\DTOs\PaymentCapabilityDescriptorDto;

/**
 * Registered without any capability until it calls the PayPal API, so the
 * payment orchestrator refuses every operation and webhook for it.
 */
final readonly class PayPalPaymentAdapter implements PaymentGatewayAdapterContract
{
    public const UNAVAILABLE = 'PayPal is not available: this adapter does not contact PayPal yet.';

    public function providerKey(): string
    {
        return 'paypal';
    }

    public function descriptor(): PaymentCapabilityDescriptorDto
    {
        return new PaymentCapabilityDescriptorDto(
            providerKey: 'paypal',
            displayName: 'PayPal',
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
            providerKey: 'paypal',
            healthy: false,
            message: self::UNAVAILABLE,
            details: ['implemented' => false],
        );
    }
}
