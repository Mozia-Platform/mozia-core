<?php

namespace Modules\Apps\app\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AppUser extends Model
{
    use HasFactory;

    protected $table = 'app_users';

    protected $fillable = [
        'app_id',
        'name',
        'email',
        'password',
        'email_verified_at',
    ];

    protected $hidden = [
        'password',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    protected static function newFactory(): \Modules\Apps\database\factories\AppUserFactory
    {
        return \Modules\Apps\database\factories\AppUserFactory::new();
    }

    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(AppSession::class, 'app_user_id');
    }

    public function installations(): HasMany
    {
        return $this->hasMany(Installation::class, 'app_user_id');
    }
}
