<?php

namespace Modules\Apps\app\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AppSession extends Model
{
    use HasFactory;

    protected $table = 'app_sessions';

    protected $fillable = [
        'app_id',
        'app_user_id',
        'token',
        'token_hash',
        'device_info',
        'ip_address',
        'last_active_at',
        'expires_at',
    ];

    protected $hidden = [
        'token',
        'token_hash',
    ];

    protected static function newFactory(): \Modules\Apps\database\factories\AppSessionFactory
    {
        return \Modules\Apps\database\factories\AppSessionFactory::new();
    }

    protected function casts(): array
    {
        return [
            'device_info' => 'array',
            'last_active_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }

    public function appUser(): BelongsTo
    {
        return $this->belongsTo(AppUser::class, 'app_user_id');
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isActive(): bool
    {
        return ! $this->isExpired();
    }

    public function touchLastActive(): bool
    {
        return $this->update(['last_active_at' => now()]);
    }

    /**
     * Hash a raw token for storage.
     */
    public static function hashToken(string $rawToken): string
    {
        return hash('sha256', $rawToken);
    }
}
