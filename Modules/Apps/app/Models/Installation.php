<?php

namespace Modules\Apps\app\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Installation extends Model
{
    use HasFactory;

    protected $fillable = [
        'app_id',
        'device_token',
        'device_type',
        'app_user_id',
        'app_session_id',
        'app_version',
        'locale',
        'push_type',
    ];

    protected static function newFactory(): \Modules\Apps\database\factories\InstallationFactory
    {
        return \Modules\Apps\database\factories\InstallationFactory::new();
    }

    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }

    public function appUser(): BelongsTo
    {
        return $this->belongsTo(AppUser::class, 'app_user_id');
    }

    public function appSession(): BelongsTo
    {
        return $this->belongsTo(AppSession::class, 'app_session_id');
    }
}
