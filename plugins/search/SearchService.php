<?php

namespace Plugins\Search;

use App\Support\PrincipalDTO;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection as RecordCollection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Services\RecordAuthorizationService;

class SearchService
{
    /**
     * Search records across the collections the caller is allowed to read.
     *
     * Search spans every collection in an app, which made it the shortest path around
     * both gates: it returned records from server-only collections and ignored the
     * record ACL entirely, to app users and public keys alike. The collection gate is
     * applied in SQL so paging is honest; the record ACL is then applied to the page,
     * the same way the records listing route does it.
     *
     * @return array{items: Collection, total: int}
     */
    public function search(
        App $app,
        string $term,
        int $limit = 20,
        int $skip = 0,
        ?int $collectionId = null,
        ?PrincipalDTO $principal = null,
    ): array {
        $query = Record::query()
            ->where('app_id', $app->id);

        if ($collectionId) {
            $query->where('collection_id', $collectionId);
        }

        $readable = $this->readableCollectionIds($app, $principal);

        if ($readable !== null) {
            if ($readable === []) {
                return ['items' => new Collection, 'total' => 0];
            }

            $query->whereIn('collection_id', $readable);
        }

        $driver = $query->getConnection()->getDriverName();

        if ($driver === 'pgsql') {
            $query->whereRaw('data::text ILIKE ?', ["%{$term}%"]);
        } else {
            $query->where('data', 'LIKE', "%{$term}%");
        }

        $matched = $query->count();

        $items = (clone $query)
            ->with('collection:id,name')
            ->latest()
            ->skip($skip)
            ->take($limit)
            ->get();

        $visible = $items->filter(
            fn (Record $record): bool => $this->canRead($record, $app, $principal)
                && $this->termIsVisibleIn($record, $term, $app, $principal),
        )->values();

        return [
            'items' => $visible,
            'total' => $this->visibleTotal($query, $app, $principal, $matched, $term),
        ];
    }

    /**
     * The collections this caller may search, or null when the caller may search all of
     * them (a master key, a secret key, or a dashboard user).
     *
     * Search spans every collection in the app, so it has to apply the same gates the
     * per-collection routes do -- for app-user sessions and, since FIX-02B.1, for public
     * key types, which ship inside clients and must not reach server-only collections.
     *
     * @return array<int, int>|null
     */
    protected function readableCollectionIds(App $app, ?PrincipalDTO $principal): ?array
    {
        if ($principal === null || $principal->isMasterKey) {
            return $principal === null ? [] : null;
        }

        if (! $principal->isAppUser() && ! $principal->isPublicKey()) {
            return null;
        }

        return RecordCollection::query()
            ->where('app_id', $app->id)
            ->get(['id', 'app_user_permissions', 'public_key_permissions'])
            ->filter(static fn (RecordCollection $collection): bool => $principal->isAppUser()
                ? $collection->appUserCan('read')
                : $collection->publicKeyCan('read'))
            ->pluck('id')
            ->all();
    }

    /**
     * How many matches the caller may actually see.
     *
     * The SQL count runs before the per-record ACL, so reporting it would count records
     * the caller cannot read -- and deriving it from the current page is worse: it gives
     * one number on page one and the raw pre-ACL count on a page past the end, which is
     * both incoherent paging and a count oracle. So count the visible rows honestly, and
     * where the match set is too large to do that without scanning it all, report null
     * ("unknown") rather than a number that is not true.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Record>  $query
     */
    protected function visibleTotal(
        $query,
        App $app,
        ?PrincipalDTO $principal,
        int $matched,
        string $term = '',
    ): ?int {
        if ($principal?->isMasterKey === true || $matched === 0) {
            return $matched;
        }

        $maxExact = (int) config('mozia.search.max_exact_total', 1000);

        if ($matched > $maxExact) {
            return null;
        }

        return (clone $query)
            ->get()
            ->filter(fn (Record $record): bool => $this->canRead($record, $app, $principal)
                && $this->termIsVisibleIn($record, $term, $app, $principal))
            ->count();
    }

    /**
     * Does the term actually appear in what this caller may see of the record?
     *
     * The SQL prefilter matches the serialised `data` column, hidden fields included,
     * so a record whose only match is in a redacted field comes back as a hit. The body
     * is correctly stripped, but membership of the result set is itself the disclosure:
     * searching a guessed value confirms it. Re-check the match against the filtered
     * data so such a record is not a match at all, rather than a match with the
     * evidence removed.
     */
    protected function termIsVisibleIn(Record $record, string $term, App $app, ?PrincipalDTO $principal): bool
    {
        if ($term === '' || $principal === null || $principal->isMasterKey) {
            return true;
        }

        // N4: no bypass for keys. A public client key is redacted like any caller who may
        // be one of the principals the field ACL names, so matching it against the raw
        // `data` let it confirm a guessed hidden value by the hit alone. A secret key gets
        // its data back unchanged and takes the fast path below.
        $data = $record->getFilteredDataForPrincipal($principal, $app);

        if ($data === ($record->data ?? [])) {
            return true;
        }

        // Scan the values rather than re-serialising them. The SQL prefilter matched
        // Postgres' `data::text`, and PHP's json_encode escapes slashes and non-ASCII
        // where Postgres does not -- comparing against it would silently drop any term
        // containing `/` or an accent, but only for callers who have field redaction.
        foreach (Arr::dot($data) as $key => $value) {
            if (mb_stripos((string) $key, $term) !== false) {
                return true;
            }

            if (is_scalar($value) && mb_stripos((string) $value, $term) !== false) {
                return true;
            }
        }

        return false;
    }

    protected function canRead(Record $record, App $app, ?PrincipalDTO $principal): bool
    {
        if ($principal === null) {
            return false;
        }

        if ($principal->isMasterKey) {
            return true;
        }

        if ($principal->isAppUser()) {
            return $record->canPrincipalRead($principal, $app);
        }

        if ($principal->isDashboardUser()) {
            $user = \App\Models\User::find($principal->dashboardUserId);

            return $user !== null && $record->canUserRead($user, $app);
        }

        // Key principals see only records carrying no read ACL -- the rule
        // RecordService::filterByAcl already applies on the records listing route --
        // unless the key reads every record of its app there too (A7).
        if ($principal->isKey() && app(RecordAuthorizationService::class)->keyReadsEveryRecord($principal, $app)) {
            return true;
        }

        $acl = $record->acl;

        return empty($acl) || ! isset($acl['read']);
    }
}
