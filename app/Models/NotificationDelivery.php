<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One delivery attempt record per event, recipient, channel and target
 * (inbox, device token or email address).
 */
class NotificationDelivery extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SKIPPED = 'skipped';

    protected $guarded = ['id'];

    protected $casts = [
        'payload' => 'array',
        'sent_at' => 'datetime',
    ];
}
