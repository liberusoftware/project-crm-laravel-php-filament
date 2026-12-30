<?php

declare(strict_types=1);

namespace Liberu\Payment\Core;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Liberu\Payment\Contracts\Contracts\PaymentGatewayRegistryContract;
use Liberu\Payment\Core\Http\Controllers\PaymentWebhookController;
use Liberu\Payment\Core\Services\GatewayAvailability;
use Liberu\Payment\Core\Services\GatewayConfigurationRepository;
use Liberu\Payment\Core\Services\GatewayConnectionTester;
use Liberu\Payment\Core\Services\MerchantAccountResolver;
use Liberu\Payment\Core\Services\PaymentGatewayRegistry;
use Liberu\Payment\Core\Services\PaymentOrchestrator;
use Liberu\Payment\Core\Services\PaymentService;
use Liberu\Payment\Core\Services\WebhookProcessor;

final class PaymentCoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/payment-core.php', 'payment-core');
        $this->app->singleton(PaymentGatewayRegistryContract::class, PaymentGatewayRegistry::class);
        $this->app->singleton(PaymentOrchestrator::class);
        $this->app->singleton(GatewayConfigurationRepository::class);
        $this->app->singleton(GatewayAvailability::class);
        $this->app->singleton(MerchantAccountResolver::class);
        $this->app->singleton(GatewayConnectionTester::class);
        $this->app->singleton(PaymentService::class);
        $this->app->singleton(WebhookProcessor::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->publishes([__DIR__.'/../config/payment-core.php' => config_path('payment-core.php')], 'payment-core-config');

        if (config('payment-core.webhooks.enabled')) {
            // Outside the web middleware group: a provider has no session or CSRF token.
            Route::post(trim((string) config('payment-core.webhooks.path'), '/').'/{provider}', PaymentWebhookController::class)
                ->where('provider', '[a-z0-9_-]+')
                ->name('payment-core.webhooks');
        }
    }
}
