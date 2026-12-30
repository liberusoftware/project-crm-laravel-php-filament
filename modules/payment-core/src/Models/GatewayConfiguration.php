<?php

declare(strict_types=1);

namespace Liberu\Payment\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $provider_key
 * @property bool $enabled
 * @property string $mode
 * @property array<string, array<string, string>>|null $credentials
 * @property list<string>|null $payment_methods
 * @property Carbon|null $last_tested_at
 * @property bool|null $last_test_healthy
 * @property string|null $last_test_message
 */
final class GatewayConfiguration extends Model
{
    protected $table = 'payment_core_gateway_configurations';

    protected $guarded = ['id'];

    // Never serialise credentials, even encrypted.
    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'credentials' => 'encrypted:array',
            'payment_methods' => 'array',
            'last_tested_at' => 'datetime',
            'last_test_healthy' => 'boolean',
        ];
    }
}
