<?php

namespace Modules\APIKeys\app\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Apps\app\Models\App;

class ApiKey extends Model
{
    use HasFactory;

    protected $table = 'api_keys';

    protected $fillable = [
        'app_id',
        'key',
        'type',
        'scopes',
        'expires_at',
    ];

    /**
     * Get the factory for the model.
     */
    protected static function newFactory(): \Modules\APIKeys\database\factories\ApiKeyFactory
    {
        return \Modules\APIKeys\database\factories\ApiKeyFactory::new();
    }

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'scopes' => 'array',
        ];
    }

    /**
     * Get the app this key belongs to.
     */
    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }

    /**
     * Check if the key is expired.
     */
    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * Check if the key has a specific type.
     */
    public function isType(string $type): bool
    {
        return $this->type === $type;
    }

    /**
     * Check if this key has granular scopes configured.
     */
    public function hasScopes(): bool
    {
        return ! empty($this->scopes);
    }

    /**
     * Check if this key has a specific scope.
     */
    public function hasScope(string $scope): bool
    {
        if (! $this->hasScopes()) {
            return true; // No scopes configured = unrestricted (uses type-based fallback)
        }

        return in_array($scope, $this->scopes);
    }

    /**
     * Check if this key has any of the given scopes.
     *
     * @param  array<string>  $scopes
     */
    public function hasAnyScope(array $scopes): bool
    {
        if (! $this->hasScopes()) {
            return true;
        }

        return ! empty(array_intersect($scopes, $this->scopes));
    }
}
