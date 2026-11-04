<?php

namespace Modules\Collections\app\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Apps\app\Models\App;
use Modules\Records\app\Models\Record;

class Collection extends Model
{
    use HasFactory;

    protected $fillable = [
        'app_id',
        'name',
        'schema',
        'app_user_permissions',
        'public_key_permissions',
    ];

    /**
     * Get the factory for the model.
     */
    protected static function newFactory(): \Modules\Collections\database\factories\CollectionFactory
    {
        return \Modules\Collections\database\factories\CollectionFactory::new();
    }

    /**
     * A backstop, not the control: CollectionResource decides who sees the permission
     * maps and reads the attributes directly, so this changes nothing today. It means a
     * future `response()->json($collection)` cannot leak them by accident.
     *
     * @var list<string>
     */
    protected $hidden = [
        'app_user_permissions',
        'public_key_permissions',
    ];

    protected function casts(): array
    {
        return [
            'schema' => 'array',
            'app_user_permissions' => 'array',
            'public_key_permissions' => 'array',
        ];
    }

    /**
     * Whether app users may perform $action on this collection's records.
     *
     * Default-deny: a collection with no permissions, or with the action absent, is
     * server-only. Anything other than boolean true denies, so a half-written or
     * hand-edited column cannot accidentally open a collection up.
     */
    public function appUserCan(string $action): bool
    {
        $permissions = $this->app_user_permissions;

        if (! is_array($permissions)) {
            return false;
        }

        return ($permissions[$action] ?? null) === true;
    }

    /**
     * Whether a public app key may read this collection's records.
     *
     * Same default-deny shape as appUserCan, and deliberately independent of it: a
     * collection open to signed-in users is not thereby open to anyone holding the key
     * out of the shipped bundle.
     */
    public function publicKeyCan(string $action): bool
    {
        $permissions = $this->public_key_permissions;

        if (! is_array($permissions)) {
            return false;
        }

        return ($permissions[$action] ?? null) === true;
    }

    /**
     * Get the app that owns this collection.
     */
    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }

    /**
     * Get all records in this collection.
     */
    public function records(): HasMany
    {
        return $this->hasMany(Record::class);
    }

    /**
     * Get schema migration history for this collection.
     */
    public function schemaMigrations(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\CollectionMigration::class);
    }
}
