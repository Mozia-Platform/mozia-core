<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Apps\app\Models\Installation;

/**
 * One per-installation delivery attempt record (Push-04/05). `device_token` is the token used for
 * THIS attempt, so an invalid-token cleanup is conditional on it — a delayed failure never removes
 * a token the device has since rotated.
 *
 * @property int $notification_id
 * @property int $app_id
 * @property int|null $installation_id
 */
class NotificationDelivery extends Model
{
    protected $fillable = [
        'notification_id', 'app_id', 'installation_id', 'provider', 'device_token',
        'status', 'attempts', 'last_error_code', 'provider_message_id',
        'next_attempt_at', 'claimed_at', 'claimed_by',
    ];

    protected function casts(): array
    {
        return [
            'next_attempt_at' => 'datetime',
            'claimed_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }

    public function notification(): BelongsTo
    {
        return $this->belongsTo(Notification::class);
    }

    public function installation(): BelongsTo
    {
        return $this->belongsTo(Installation::class);
    }
}
