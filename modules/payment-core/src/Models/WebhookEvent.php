<?php

declare(strict_types=1);

namespace Liberu\Payment\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $provider_key
 * @property string $provider_event_id
 * @property string $event_type
 * @property array<string, mixed> $payload
 * @property string $status
 * @property int $attempts
 * @property string|null $error
 * @property Carbon|null $processed_at
 */
final class WebhookEvent extends Model
{
    public const RECEIVED = 'received';

    public const PROCESSED = 'processed';

    public const FAILED = 'failed';

    protected $table = 'payment_core_webhook_inbox';

    protected $guarded = ['id'];

    protected $attributes = ['status' => self::RECEIVED, 'attempts' => 0];

    protected function casts(): array
    {
        return ['payload' => 'array', 'processed_at' => 'datetime', 'attempts' => 'integer'];
    }
}
