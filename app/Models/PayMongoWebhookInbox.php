<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property array<string, mixed> $verified_data
 * @property CarbonImmutable $received_at
 * @property string|null $dispatch_token
 */
class PayMongoWebhookInbox extends Model
{
    protected $table = 'paymongo_webhook_inbox';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['verified_data' => 'array', 'received_at' => 'immutable_datetime'];
    }
}
