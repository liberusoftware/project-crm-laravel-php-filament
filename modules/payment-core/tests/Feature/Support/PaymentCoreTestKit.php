<?php

declare(strict_types=1);

namespace Liberu\Payment\Core\Tests\Support;

use Liberu\Payment\Contracts\Contracts\PaymentGatewayRegistryContract;
use Liberu\Payment\Core\Enums\GatewayMode;
use Liberu\Payment\Core\Services\GatewayConfigurationRepository;

require_once __DIR__.'/FakeGateway.php';

final class PaymentCoreTestKit
{
    public static function gateway(string $key = 'fake'): FakeGateway
    {
        $gateway = new FakeGateway($key);
        app(PaymentGatewayRegistryContract::class)->register($gateway);

        return $gateway;
    }

    public static function configure(string $key = 'fake', bool $enabled = true, GatewayMode $mode = GatewayMode::Test): void
    {
        app(GatewayConfigurationRepository::class)->save($key, $enabled, $mode, [
            $mode->value => ['secret_key' => 'sk_'.$mode->value.'_1234567890', 'webhook_secret' => 'whsec_'.$mode->value],
        ]);
    }

    /** A configured, enabled fake gateway. */
    public static function ready(string $key = 'fake'): FakeGateway
    {
        $gateway = self::gateway($key);
        self::configure($key);

        return $gateway;
    }
}
