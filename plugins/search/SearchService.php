<?php

namespace Plugins\Search;

use App\Support\PrincipalDTO;
use App\Support\Query\RecordReadScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection as RecordCollection;
use Modules\Records\app\Models\Record;

class SearchService
{
    /**
     * Search records across the collections the caller is allowed to read.
     *
     * Search spans every collection in an app, which made it the shortest path around
     * both gates: it returned records from server-only collections and ignored the
     * record ACL entirely, to app users and public keys alike.
     *
     * A1: both gates, and the hidden-field re-check, now decide the match set BEFORE it is
     * counted and paged. The page used to be cut from the raw match set and filtered
     * afterwards, so it came back short by the unreadable rows inside the window: an app
     * user holding one older matching record could ask for `limit=1` and read an empty
     * page as "a newer record I cannot read contains my guess" -- other users' data, and
     * hidden fields, extracted one guess at a time. Every row now counts towards the page
     * and the total only if the caller may see it AND sees the term in it.
     *
     * @return array{items: Collection, total: int|null}
     */
    public function search(
        App $app,
        string $term,
        int $limit = 20,
        int $skip = 0,
        ?int $collectionId = null,
        ?PrincipalDTO $principal = null,
    ): array {
        $readable = $this->readableCollectionIds($app, $principal);

        if ($principal === null || $readable === []) {
            return ['items' => new Collection, 'total' => 0];
        }

        $base = Record::query()->where('app_id', $app->id);

        if ($collectionId) {
            $base->where('collection_id', $collectionId);
        }

        if ($readable !== null) {
            $base->whereIn('collection_id', $readable);
        }

        // REL-03: the record ACL as a WHERE clause, exactly as the records listing applies
        // it. Search authenticates through the principal alone, which is also what the
        // per-record check below has always read, so no session user is passed.
        $scope = RecordReadScope::resolve(null, $app, $principal);

        $matches = clone $base;
        $this->whereTermMatches($matches, $term);
        $scope->apply($matches);

        $total = $this->excludeHiddenOnlyMatches($matches, $base, $scope, $app, $term, $principal);

        $items = (clone $matches)
            ->with('collection:id,name')
            ->latest()
            // A tiebreaker, so records created in the same second keep their place
            // from one page to the next.
            ->orderByDesc('id')
            ->skip($skip)
            ->take($limit)
            ->get();

        // Defence in depth over rows the query has already authorized, as the records
        // listing keeps filterByAcl: neither check is expected to drop anything here.
        $visible = $items->filter(
            fn (Record $record): bool => $this->canRead($record, $app, $principal)
                && $this->termIsVisibleIn($record, $term, $app, $principal),
        )->values();

        return ['items' => $visible, 'total' => $total];
    }

    /**
     * Remove from $matches every record whose only match is in a field hidden from this
     * caller, and return the number of matches left -- or null when that is not known.
     *
     * Field-level hiding is per record and per principal (and, for a public key, the union
     * of every entry: N4), so it cannot be written into the ACL scope. It also only exists
     * where a record carries `acl.field_access.hidden_fields`. Every other ACL-readable
     * match is already exact in SQL: its filtered data is its raw data. So only the
     * readable records carrying a `hidden_fields` map are re-checked in PHP, and the ones
     * whose match the caller cannot see are excluded by id before the count and the page.
     *
     * That re-check is bounded by `mozia.search.max_exact_total`, and the bound is decided
     * on the readable records carrying `hidden_fields` in the searched collections --
     * deliberately WITHOUT the term. A bound counted over the term's matches would itself
     * answer "does something hidden contain my guess" to a caller who first fills the
     * window with matches of their own. Above the bound every record carrying
     * `hidden_fields` is left out of the search for this caller, the page and the count
     * cover the remaining matches only, and the total is reported as unknown (null):
     * incomplete, but never a function of a value the caller cannot see.
     *
     * Master and secret keys see every field (Record::getHiddenFieldsForPrincipal), so
     * they skip this and keep a single SQL count.
     *
     * @param  Builder<Record>  $matches  term-matched and ACL-scoped; narrowed in place
     * @param  Builder<Record>  $base  the same app and collection scope, without the term
     */
    protected function excludeHiddenOnlyMatches(
        Builder $matches,
        Builder $base,
        RecordReadScope $scope,
        App $app,
        string $term,
        PrincipalDTO $principal,
    ): ?int {
        if ($principal->isMasterKey || ($principal->isKey() && ! $principal->isPublicKey())) {
            return $matches->count();
        }

        $bound = max(0, (int) config('mozia.search.max_exact_total', 1000));

        $redactable = clone $base;
        $this->whereCarriesHiddenFields($redactable);
        $scope->apply($redactable);

        if ((clone $redactable)->skip($bound)->take(1)->exists()) {
            $this->whereCarriesHiddenFields($matches, carries: false);

            return null;
        }

        // At most $bound rows: the term-matched subset of $redactable.
        $candidates = clone $matches;
        $this->whereCarriesHiddenFields($candidates);

        $hiddenOnly = $candidates
            ->select(['id', 'data', 'acl'])
            ->cursor()
            ->reject(fn (Record $record): bool => $this->termIsVisibleIn($record, $term, $app, $principal))
            ->map(fn (Record $record): int => $record->id)
            ->values()
            ->all();

        if ($hiddenOnly !== []) {
            $matches->whereIntegerNotInRaw('id', $hiddenOnly);
        }

        return $matches->count();
    }

    /**
     * The term as a literal, case-insensitive substring of the serialised `data`.
     *
     * The term used to go into the pattern as typed, so `%` and `_` were wildcards: `_`
     * matched any one character and a lone `%` matched every record, which made the search
     * a pattern probe rather than the substring match it is documented as. The escape
     * character is `!` rather than a backslash because a backslash in an ESCAPE literal is
     * itself an escape on MySQL, and SQLite has no default escape character at all.
     *
     * @param  Builder<Record>  $query
     */
    protected function whereTermMatches(Builder $query, string $term): void
    {
        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';

        if ($query->getConnection()->getDriverName() === 'pgsql') {
            $query->whereRaw("data::text ILIKE ? ESCAPE '!'", [$pattern]);
        } else {
            $query->whereRaw("data LIKE ? ESCAPE '!'", [$pattern]);
        }
    }

    /**
     * Records whose ACL holds a `field_access.hidden_fields` entry (or, with $carries
     * false, records whose ACL does not).
     *
     * A superset of the records Record::getHiddenFieldsForPrincipal() can redact for any
     * principal: it reads hidden fields from that entry and from nowhere else. Off
     * PostgreSQL the ACL is matched as text, which can only over-include, and the records
     * it over-includes are re-checked in PHP like the rest.
     *
     * @param  Builder<Record>  $query
     */
    protected function whereCarriesHiddenFields(Builder $query, bool $carries = true): void
    {
        $condition = $query->getConnection()->getDriverName() === 'pgsql'
            ? "(acl->'field_access'->'hidden_fields') IS NOT NULL"
            : "COALESCE(acl, '') LIKE '%\"hidden!_fields\"%' ESCAPE '!'";

        $query->whereRaw($carries ? $condition : "NOT ({$condition})");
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
        // RecordService::filterByAcl already applies on the records listing route.
        $acl = $record->acl;

        return empty($acl) || ! isset($acl['read']);
    }
}
