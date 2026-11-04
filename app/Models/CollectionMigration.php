<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Collections\app\Models\Collection;

class CollectionMigration extends Model
{
    protected $fillable = [
        'collection_id',
        'version',
        'schema_before',
        'schema_after',
        'description',
    ];

    protected function casts(): array
    {
        return [
            'schema_before' => 'array',
            'schema_after' => 'array',
        ];
    }

    public function collection(): BelongsTo
    {
        return $this->belongsTo(Collection::class);
    }
}
