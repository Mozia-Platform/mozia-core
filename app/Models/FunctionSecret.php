<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A per-function secret (Core 1.6.0), encrypted at rest and write-only. The plaintext `value` is never
 * serialized and never returned by a read; it is decrypted only in the worker and injected into the
 * sandbox as an env var.
 *
 * @property int $id
 * @property int $function_id
 * @property string $name
 * @property int $secret_version
 */
class FunctionSecret extends Model
{
    use HasFactory;

    protected $fillable = [
        'function_id', 'app_id', 'name', 'value', 'secret_version', 'created_by_type', 'created_by_id',
    ];

    protected $hidden = ['value'];

    protected function casts(): array
    {
        return [
            'secret_version' => 'integer',
            'value' => 'encrypted', // scalar secret, encrypted at rest with APP_KEY; write-only via API
        ];
    }

    public function function(): BelongsTo
    {
        return $this->belongsTo(MoziaFunction::class, 'function_id');
    }
}
