<?php

namespace App\Models;

use App\Services\Webhooks\WebhookDeliveryStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Apps\app\Models\App;

/**
 * One delivery of one event to one subscription. Leased by a worker with the portable
 * affected-rows claim/fence pattern (claimed_at/claimed_by). response_summary is already bounded
 * and redacted by the delivery job; no secret, signature or full body is ever stored here.
 *
 * @property int $id
 * @property int $app_id
 * @property int $subscription_id
 * @property string $event_id
 * @property WebhookDeliveryStatus $status
 * @property int $attempts
 */
class WebhookDelivery extends Model
{
    use HasFactory;

    protected $fillable = [
        'webhook_event_id', 'subscription_id', 'app_id', 'event_id', 'target_url', 'status', 'attempts',
        'next_attempt_at', 'claimed_at', 'claimed_by', 'last_attempt_at', 'last_status_code',
        'last_error_code', 'response_summary', 'delivered_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => WebhookDeliveryStatus::class,
            'attempts' => 'integer',
            'last_status_code' => 'integer',
            'next_attempt_at' => 'datetime',
            'claimed_at' => 'datetime',
            'last_attempt_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(WebhookEvent::class, 'webhook_event_id');
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(WebhookSubscription::class, 'subscription_id');
    }

    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }

    /**
     * Safe projection for delivery history. No secrets; the response summary is already bounded.
     *
     * @return array<string,mixed>
     */
    public function safeFields(): array
    {
        return [
            'id' => $this->id,
            'event_id' => $this->event_id,
            'subscription_id' => $this->subscription_id,
            'status' => $this->status instanceof WebhookDeliveryStatus ? $this->status->value : (string) $this->status,
            'attempts' => (int) $this->attempts,
            'last_status_code' => $this->last_status_code,
            'last_error_code' => $this->last_error_code,
            'response_summary' => $this->response_summary,
            'next_attempt_at' => optional($this->next_attempt_at)->toISOString(),
            'last_attempt_at' => optional($this->last_attempt_at)->toISOString(),
            'delivered_at' => optional($this->delivered_at)->toISOString(),
            'created_at' => optional($this->created_at)->toISOString(),
        ];
    }
}
