<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Apps\app\Models\App;

/**
 * An immutable function revision (Core 1.6.0). Insert-only; never updated. `digest` is sha256 of the
 * exact artifact bytes run in the sandbox (deploy integrity). Source is hidden from serialization.
 *
 * @property int $id
 * @property int $function_id
 * @property int $revision
 * @property string $digest
 * @property string $entrypoint
 */
class FunctionRevision extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = [
        'function_id', 'app_id', 'revision', 'digest', 'entrypoint', 'source', 'size_bytes',
        'created_by_type', 'created_by_id',
    ];

    protected $hidden = ['source'];

    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'size_bytes' => 'integer',
        ];
    }

    public function function(): BelongsTo
    {
        return $this->belongsTo(MoziaFunction::class, 'function_id');
    }

    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }

    public function safeMetadata(): array
    {
        return [
            'id' => $this->id,
            'revision' => $this->revision,
            'digest' => $this->digest,
            'entrypoint' => $this->entrypoint,
            'size_bytes' => $this->size_bytes,
            'created_at' => $this->created_at,
        ];
    }
}
