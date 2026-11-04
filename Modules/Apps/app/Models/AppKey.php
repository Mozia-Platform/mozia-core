<?php

namespace Modules\Apps\app\Models;

use App\Enums\AppKeyType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class AppKey extends Model
{
    use HasFactory;

    protected $fillable = [
        'app_id',
        'name',
        'key_type',
        'key_value',
        'key_hash',
        'scopes',
        'expires_at',
        'is_revoked',
        'revoked_at',
        'last_used_at',
    ];

    protected $hidden = [
        'key_value',
        'key_hash',
    ];

    protected static function newFactory(): \Modules\Apps\database\factories\AppKeyFactory
    {
        return \Modules\Apps\database\factories\AppKeyFactory::new();
    }

    protected function casts(): array
    {
        return [
            'key_type' => AppKeyType::class,
            'scopes' => 'array',
            'expires_at' => 'datetime',
            'is_revoked' => 'boolean',
            'revoked_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isActive(): bool
    {
        return ! $this->is_revoked && ! $this->isExpired();
    }

    public function isSecret(): bool
    {
        return $this->key_type->isSecret();
    }

    public function isMasterKey(): bool
    {
        return $this->key_type === AppKeyType::MasterKey;
    }

    public function getMaskedValueAttribute(): string
    {
        $value = $this->key_value ?? '';

        if (strlen($value) <= 12) {
            return str_repeat('•', max(strlen($value), 8));
        }

        return substr($value, 0, 8).str_repeat('•', strlen($value) - 12).substr($value, -4);
    }

    public function revoke(): bool
    {
        return $this->update([
            'is_revoked' => true,
            'revoked_at' => now(),
        ]);
    }

    public function touchLastUsed(): bool
    {
        return $this->update(['last_used_at' => now()]);
    }

    /**
     * Hash a raw key value.
     */
    public static function hashKeyValue(string $rawKey): string
    {
        return hash('sha256', $rawKey);
    }

    /**
     * Verify a raw key against a stored hash.
     */
    public function verifyKeyValue(string $rawKey): bool
    {
        if ($this->key_hash) {
            return hash_equals($this->key_hash, self::hashKeyValue($rawKey));
        }

        // Fallback for keys that still have plaintext key_value (pre-migration)
        return $this->key_value !== null && hash_equals($this->key_value, $rawKey);
    }

    /**
     * Generate a random key value based on key type.
     */
    public static function generateKeyValue(AppKeyType $type): string
    {
        return match ($type) {
            AppKeyType::ApplicationId => 'mz_app_'.Str::random(32),
            AppKeyType::ClientKey => 'mz_client_'.Str::random(40),
            AppKeyType::JavascriptKey => 'mz_js_'.Str::random(40),
            AppKeyType::DotnetKey => 'mz_net_'.Str::random(40),
            AppKeyType::RestApiKey => 'mz_rest_'.Str::random(48),
            AppKeyType::WebhookKey => 'mz_wh_'.Str::random(48),
            AppKeyType::FileKey => 'mz_file_'.Str::random(48),
            AppKeyType::MasterKey => 'mz_master_'.Str::random(56),
            AppKeyType::Admin => 'mz_admin_'.Str::random(48),
            AppKeyType::Read => 'mz_read_'.Str::random(48),
            AppKeyType::Write => 'mz_write_'.Str::random(48),
        };
    }

    /**
     * Seed all default SDK keys for an app.
     *
     * @return array<AppKey>
     */
    public static function seedDefaults(App $app): array
    {
        $keys = [];

        foreach (AppKeyType::sdkTypes() as $type) {
            $rawValue = self::generateKeyValue($type);
            $keys[] = self::query()->create([
                'app_id' => $app->id,
                'key_type' => $type,
                'key_value' => $rawValue,
                'key_hash' => self::hashKeyValue($rawValue),
            ]);
        }

        return $keys;
    }
}
