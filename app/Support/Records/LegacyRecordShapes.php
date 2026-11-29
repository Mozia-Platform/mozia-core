<?php

namespace App\Support\Records;

use App\Casts\RecordData;
use App\Support\Database\Dialect\DialectResolver;
use Illuminate\Database\Eloquent\Builder;
use Modules\Records\app\Models\Record;

/**
 * Records whose stored top-level `data` is a JSON array (Stage 2, G1 in storage).
 *
 * Since 1.2.0 new writes store top-level `data` as a JSON object. A record written before
 * that with list-shaped data is still served as an object (G1 holds on the wire), but its
 * stored document has no named fields, so search and field filters do not match it until
 * it is updated or canonicalised. Nothing converts these rows automatically: installation
 * data is only changed when the operator runs `mozia:records:canonicalize-shapes --apply`.
 * Soft-deleted rows count too; they come back as they are if restored.
 */
class LegacyRecordShapes
{
    public function __construct(protected DialectResolver $dialects) {}

    /**
     * @return Builder<Record>
     */
    public function query(?int $appId = null): Builder
    {
        $query = Record::withTrashed();
        $predicate = $this->dialects->for($query->getConnection())
            ->recordShapes()
            ->topLevelIsList($query->getQuery()->getGrammar()->wrap($query->qualifyColumn('data')));

        return $query
            ->whereRaw($predicate)
            ->when($appId !== null, fn (Builder $q) => $q->where('app_id', $appId));
    }

    public function count(?int $appId = null): int
    {
        return $this->query($appId)->count();
    }

    /**
     * Rewrite one batch, oldest ids first, into the document the RecordData cast writes for
     * the same data: an index-keyed object at the top, the record JSON shape rules below.
     * The served value does not change, so neither does updated_at, the version history or
     * realtime: no event fires. Each row is re-checked in its UPDATE, so a row updated in
     * the meantime (and therefore already an object) is left alone.
     *
     * @return array{converted: int, last_id: int|null}
     */
    public function canonicalizeBatch(int $afterId, int $limit, ?int $appId = null): array
    {
        $rows = $this->query($appId)
            ->where('id', '>', $afterId)
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'data']);

        $cast = new RecordData;
        $converted = 0;

        foreach ($rows as $record) {
            $document = $cast->set($record, 'data', $record->data, []);

            $converted += $this->query($appId)->whereKey($record->id)->toBase()->update(['data' => $document]);
        }

        return ['converted' => $converted, 'last_id' => $rows->last()?->id];
    }
}
