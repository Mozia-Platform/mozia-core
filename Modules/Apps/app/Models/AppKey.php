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
        'key_hint',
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

    /**
     * The raw value of a key issued in this request, kept in memory only so it can be
     * returned to the caller once. Never persisted: new keys are stored as a hash.
     */
    public ?string $rawKey = null;

    /** How often last_used_at may be written for one key. */
    public const LAST_USED_RESOLUTION_SECONDS = 300;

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

    /**
     * The application id identifies an app; it is not a credential.
     */
    public function isIdentifier(): bool
    {
        return $this->key_type === AppKeyType::ApplicationId;
    }

    /**
     * Whether only the hash of this key is stored (keys issued before P0 also keep a
     * plaintext copy until the owner runs mozia:keys:purge-plaintext).
     */
    public function isHashOnly(): bool
    {
        return $this->key_value === null;
    }

    /**
     * A non-secret fingerprint for telling keys apart: the type prefix and the last four
     * characters, e.g. `mz_rest_…9c1e`.
     */
    public static function hintFor(string $rawKey): string
    {
        $prefix = preg_match('/^(mz_[a-z]+_)/', $rawKey, $matches) === 1 ? $matches[1] : '';

        return $prefix.'…'.substr($rawKey, -4);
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
     * Record that the key authenticated a request, writing at most once per
     * LAST_USED_RESOLUTION_SECONDS per key so authentication does not add a write to
     * every request. Uses the value already loaded with the key, so a fresh enough
     * timestamp costs no query at all.
     */
    public function markUsed(): void
    {
        $now = now();

        if ($this->last_used_at !== null
            && $this->last_used_at->diffInSeconds($now, true) < self::LAST_USED_RESOLUTION_SECONDS) {
            return;
        }

        static::query()->whereKey($this->getKey())->toBase()->update(['last_used_at' => $now]);
        $this->last_used_at = $now;
        $this->syncOriginalAttribute('last_used_at');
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
     * Issue a new key: generate a value, store only its hash and hint, and keep the raw
     * value on the returned model ($rawKey) so the caller can hand it out once.
     *
     * @param  array{name?: string|null, scopes?: array<int, string>|null, expires_at?: mixed}  $attributes
     */
    public static function issue(App $app, AppKeyType $type, array $attributes = []): self
    {
        $rawKey = self::generateKeyValue($type);

        $key = self::query()->create([
            'app_id' => $app->id,
            'name' => $attributes['name'] ?? $type->label(),
            'key_type' => $type,
            'key_value' => null,
            'key_hash' => self::hashKeyValue($rawKey),
            'key_hint' => self::hintFor($rawKey),
            'scopes' => $attributes['scopes'] ?? null,
            'expires_at' => $attributes['expires_at'] ?? null,
        ]);

        $key->rawKey = $rawKey;

        return $key;
    }
}
