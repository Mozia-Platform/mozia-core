<?php

namespace App\Support\Access;

use Modules\Records\app\Models\Record;

/**
 * ADR 0001 §3.1 — loads parent rows by (app_id, parent_collection_id, id), batch-prefetched for a
 * page. Scoped to ONE request or ONE queue job and NEVER shared across them: a cached access answer
 * must not outlive a revocation (the REL-04 lesson). Create a fresh instance per request/job.
 *
 * Only the columns authorization needs are loaded; rows are hydrated as lightweight Record models so
 * the parent's OWN read rule (Record::canPrincipalRead) can be applied unchanged.
 */
final class ParentAccessCache
{
    /** @var array<string, Record|null> keyed by "appId:collId:id" */
    private array $rows = [];

    /**
     * Prefetch a set of parent ids for one parent collection in a single query.
     *
     * @param  array<int, int>  $ids
     */
    public function prefetch(int $appId, int $parentCollectionId, array $ids): void
    {
        $missing = [];
        foreach (array_unique($ids) as $id) {
            if ($id > 0 && ! array_key_exists($this->key($appId, $parentCollectionId, $id), $this->rows)) {
                $missing[] = $id;
            }
        }
        if ($missing === []) {
            return;
        }

        $found = Record::query()
            ->select(['id', 'app_id', 'collection_id', 'acl', 'created_by', 'deleted_at'])
            ->where('app_id', $appId)
            ->where('collection_id', $parentCollectionId)
            ->whereIn('id', $missing)
            ->get()
            ->keyBy('id');

        foreach ($missing as $id) {
            $this->rows[$this->key($appId, $parentCollectionId, $id)] = $found->get($id);
        }
    }

    /**
     * Return the parent row (or null if missing / another app / another collection).
     * A soft-deleted parent is returned so the caller can treat it as "no access" explicitly.
     */
    public function get(int $appId, int $parentCollectionId, int $id): ?Record
    {
        $k = $this->key($appId, $parentCollectionId, $id);
        if (! array_key_exists($k, $this->rows)) {
            $this->prefetch($appId, $parentCollectionId, [$id]);
        }

        return $this->rows[$k] ?? null;
    }

    private function key(int $appId, int $parentCollectionId, int $id): string
    {
        return $appId.':'.$parentCollectionId.':'.$id;
    }
}
