<?php

namespace Plugins\Search;

use App\Models\User;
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
     * A1: which records match is decided by the database, over exactly what the caller may
     * see, BEFORE anything is counted or paged. The page used to be cut from the raw match
     * set and filtered afterwards, so it came back short by the unreadable rows inside the
     * window: an app user holding one older matching record could ask for `limit=1` and
     * read an empty page as "a newer record I cannot read contains my guess" -- other
     * users' data, and hidden fields, extracted one guess at a time.
     *
     * Now three conditions are SQL, and the count and the page are taken over their
     * conjunction only:
     *
     *  - the collection gate and the app (unchanged);
     *  - the record ACL, through the REL-03 scope the records listing uses;
     *  - the term, matched against the record's data with the fields hidden from this
     *    caller removed, decided per row (whereTermVisibleTo()).
     *
     * Nothing is bounded and nothing is dropped after the count, so `total` is exact for
     * every caller, and no record the caller cannot read, and no value the caller cannot
     * see, decides membership, position, the total or a page gap.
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
        $readable = $this->readableCollectionIds($app, $principal);

        if ($principal === null || $readable === []) {
            return ['items' => new Collection, 'total' => 0];
        }

        $matches = Record::query()->where('app_id', $app->id);

        if ($collectionId) {
            $matches->where('collection_id', $collectionId);
        }

        if ($readable !== null) {
            $matches->whereIn('collection_id', $readable);
        }

        // REL-03: the record ACL as a WHERE clause, exactly as the records listing applies
        // it. Search has always authorized by the principal alone, so no session user is
        // passed.
        $scope = RecordReadScope::resolve(null, $app, $principal);

        if ($this->translatesToSql($matches)) {
            $this->whereTermVisibleTo($matches, $term, $app, $principal);
            $scope->apply($matches);
        } else {
            $this->whereTermVisibleToByModel($matches, $term, $app, $principal, $scope);
        }

        $total = (clone $matches)->count();

        $items = (clone $matches)
            ->with('collection:id,name')
            ->latest()
            // A tiebreaker, so records created in the same second keep their place
            // from one page to the next.
            ->orderByDesc('id')
            ->skip($skip)
            ->take($limit)
            ->get();

        // Defence in depth, as the records listing keeps filterByAcl: the model's own read
        // rule -- the very predicate the scope above translates (RecordReadScope::allows) --
        // over rows the query has already admitted under it. It cannot drop a row unless
        // the translation is wrong, and then it withholds a body the caller may not read.
        // The term is deliberately NOT re-checked here: the SQL match is the authority on
        // membership, and a second opinion that could disagree would only reopen page gaps.
        $visible = $items->filter(fn (Record $record): bool => $scope->allows($record))->values();

        return ['items' => $visible, 'total' => $total];
    }

    /**
     * records.data and records.acl are jsonb only on PostgreSQL, the certified engine; the
     * per-row SQL below is written for it. Overridable so a test can drive the
     * model-evaluated path on the same engine, as RecordReadScope::translatesToSql() is.
     *
     * @param  Builder<Record>  $query
     */
    protected function translatesToSql(Builder $query): bool
    {
        return $query->getConnection()->getDriverName() === 'pgsql';
    }

    /**
     * PostgreSQL: the term is a literal, case-insensitive substring of `data::text`, where
     * `data` has first had removed every top-level key that hides a field from this caller
     * ON THIS ROW.
     *
     * The match is computed on the redacted document and nowhere else -- there is no
     * prefilter on the raw `data`. A raw prefilter would make membership depend on hidden
     * values (a term matching a visible boolean or a dotted key in PHP, but present in the
     * raw text only because a hidden field holds it), and a junction such as `1, "c` that
     * exists only once a field between `a` and `c` is removed would tell a hidden field
     * from an absent one. jsonb renders a document canonically, so the redacted text is
     * exactly the text of a record that never had the removed keys.
     *
     * Rows whose ACL carries no `hidden_fields`, and callers from whom nothing is ever
     * hidden (master and secret keys), keep the plain `data::text` match; the per-row jsonb
     * work is done only where `hidden_fields` exists.
     *
     * Which names are hidden from whom is Record::getHiddenFieldsForPrincipal(), translated
     * in hiddenEntrySources(). Where the translation cannot be exact it hides MORE:
     *
     *  - a dotted name (`profile.ssn`) removes its whole top-level key (`profile`), and the
     *    literal top-level key `profile.ssn` as well, because the model removes one or the
     *    other (Arr::forget). Values elsewhere under `profile` are then not searchable by
     *    that caller on that row, though the body still shows them;
     *  - an entry the model would render differently from jsonb (a non-integer or very
     *    large number), or a role entry holding anything but strings and integers (on
     *    which the model's redaction is undefined), makes the row match nothing;
     *  - a record whose `data` is not a JSON object matches nothing for a caller with a
     *    name hidden on it.
     *
     * Every operation on stored values is total over jsonb: `->` on the wrong type yields
     * NULL, jsonb_path_query runs silent, nothing casts a stored value, and the key removal
     * runs only once `data` is known to be an object -- so no stored ACL or data shape can
     * raise. A shape the translation does not recognise hides more, never less.
     *
     * @param  Builder<Record>  $query
     */
    protected function whereTermVisibleTo(Builder $query, string $term, App $app, PrincipalDTO $principal): void
    {
        $pattern = $this->likePattern($term);
        $data = $query->qualifyColumn('data');
        $plain = "{$data}::text ILIKE ? ESCAPE '!'";

        $sources = $this->hiddenEntrySources($query->qualifyColumn('acl'), $app, $principal);

        if ($sources === null) {
            $query->whereRaw($plain, [$pattern]);

            return;
        }

        [$entries, $bindings] = $sources;
        $hidden = $this->hiddenFieldsMap($query->qualifyColumn('acl'));

        // i.e: one JSON value naming a hidden field. PHP casts strings and integers to the
        // name; anything else is either ignored by the model (filtered out in the typed
        // sources) or poisons the row.
        $nameable = "(jsonb_typeof(i.e) = 'string' OR (jsonb_typeof(i.e) = 'number' AND (i.e #>> '{}') ~ '^-{0,1}[0-9]{1,18}$'))";

        $redacted = 'COALESCE((SELECT CASE'
            ." WHEN count(*) = 0 THEN {$plain}"
            ." WHEN bool_or(NOT {$nameable}) THEN false"
            ." WHEN jsonb_typeof({$data}) <> 'object' THEN false"
            ." ELSE ({$data} - (array_agg(i.e #>> '{}') || array_agg(split_part(i.e #>> '{}', '.', 1))))::text ILIKE ? ESCAPE '!'"
            ." END FROM ({$entries}) AS i(e)), false)";

        $query->whereRaw(
            "(CASE WHEN {$hidden} IS NULL THEN {$plain} ELSE {$redacted} END)",
            [$pattern, $pattern, $pattern, ...$bindings],
        );
    }

    /**
     * The JSON values that name a field hidden from this caller on one row, as one SQL
     * SELECT of a single jsonb column, with its bindings -- or null when the model never
     * hides anything from this caller.
     *
     * Mirrors Record::getHiddenFieldsForPrincipal() branch for branch:
     *
     *   master key                       nothing
     *   public key (N4)                  every name under every entry: everyRestrictedFieldIn()
     *   secret key                       nothing
     *   dashboard member                 `dashboard_users` and legacy `users` entries for the
     *                                    user's id, and `roles` for the user's role slug,
     *                                    resolved here once (getHiddenFieldsForUser())
     *   super admin                      nothing
     *   app user                         `app_users` and legacy `users` entries for its id
     *                                    (restrictedFieldsIn())
     *
     * An entry is read as PHP reads it: `$map[$space]["5"]` finds the key "5" of an object
     * AND element 5 of a list, so both spellings are taken. `.**{1}` yields the direct
     * children of an object or an array alike -- the values `array_merge` and `foreach`
     * see -- and nothing for a scalar, as is_array() rejects it.
     *
     * @return array{0: string, 1: array<int, int|string>}|null
     */
    protected function hiddenEntrySources(string $acl, App $app, PrincipalDTO $principal): ?array
    {
        $map = $this->hiddenFieldsMap($acl);

        if ($principal->isMasterKey) {
            return null;
        }

        if ($principal->isPublicKey()) {
            // Level 3 under the map: map -> space -> subject -> name, over objects and
            // lists alike, which is everyRestrictedFieldIn()'s three foreach loops.
            return [
                "SELECT e FROM jsonb_path_query(COALESCE({$map}, 'null'::jsonb), 'strict \$.**{3}', '{}', true) AS t(e)"
                ." WHERE jsonb_typeof(e) IN ('string', 'number')",
                [],
            ];
        }

        if ($principal->isKey()) {
            return null;
        }

        if ($principal->dashboardUserId !== null) {
            $user = User::find($principal->dashboardUserId);

            if ($user === null || $user->isSuperAdmin()) {
                return null;
            }

            [$sql, $bindings] = $this->restrictedEntries($map, 'dashboard_users', $user->id);

            // getHiddenFieldsForUser() merges the role's entry raw -- no type filter -- so
            // every child is kept, and anything that is not a name poisons the row.
            $slug = $app->getUserRoleSlug($user);

            if ($slug) {
                $sql .= ' UNION ALL '.$this->children("{$map}->'roles'->(?::text)", typed: false);
                $bindings[] = $slug;

                if (preg_match('/^(0|[1-9][0-9]{0,8})$/', $slug) === 1) {
                    $sql .= ' UNION ALL '.$this->children("{$map}->'roles'->(?::int)", typed: false);
                    $bindings[] = (int) $slug;
                }
            }

            return [$sql, $bindings];
        }

        if ($principal->appUserId !== null) {
            return $this->restrictedEntries($map, 'app_users', $principal->appUserId);
        }

        return null;
    }

    /**
     * Record::restrictedFieldsIn($map, $typedKey, $id): the typed space and the ambiguous
     * legacy `users` one, each as an object key and as a list index; only string and
     * number children, as the model filters them.
     *
     * @return array{0: string, 1: array<int, int|string>}
     */
    protected function restrictedEntries(string $map, string $typedKey, int $id): array
    {
        $sql = [];
        $bindings = [];

        foreach ([$typedKey, 'users'] as $space) {
            $sql[] = $this->children("{$map}->'{$space}'->(?::text)", typed: true);
            $bindings[] = (string) $id;

            // No JSON list is that long, and the cast would overflow.
            if ($id <= 2147483647) {
                $sql[] = $this->children("{$map}->'{$space}'->(?::int)", typed: true);
                $bindings[] = $id;
            }
        }

        return [implode(' UNION ALL ', $sql), $bindings];
    }

    protected function children(string $entry, bool $typed): string
    {
        return "SELECT e FROM jsonb_path_query(COALESCE({$entry}, 'null'::jsonb), 'strict \$.**{1}', '{}', true) AS t(e)"
            .($typed ? " WHERE jsonb_typeof(e) IN ('string', 'number')" : '');
    }

    protected function hiddenFieldsMap(string $acl): string
    {
        return "{$acl}->'field_access'->'hidden_fields'";
    }

    /**
     * Every other driver (not certified): the model decides, as RecordReadScope does there.
     *
     *  - Records from which the model hides nothing from this caller keep the raw
     *    `data LIKE` match: their visible data is their data.
     *  - Records that hide something from this caller are matched in PHP against
     *    getFilteredDataForPrincipal() -- its keys and scalar values -- over EVERY readable
     *    record carrying `hidden_fields`, not only those whose raw text matched, so whether
     *    a hidden value contains the term cannot decide which of them are examined.
     *
     * The resulting id set is exact and unbounded; count and page are then SQL over it.
     * Linear in the readable records carrying `hidden_fields`, which is the price of
     * exactness on an engine with no per-row translation.
     *
     * @param  Builder<Record>  $query
     */
    protected function whereTermVisibleToByModel(
        Builder $query,
        string $term,
        App $app,
        PrincipalDTO $principal,
        RecordReadScope $scope,
    ): void {
        $redacted = [];
        $visible = [];

        $carriers = clone $query;
        $this->whereCarriesHiddenFields($carriers);
        $scope->apply($carriers);

        foreach ($carriers->select(['id', 'data', 'acl', 'created_by'])->reorder()->cursor() as $record) {
            try {
                if ($record->getHiddenFieldsForPrincipal($principal, $app) === []) {
                    continue;
                }

                $redacted[] = $record->id;

                if ($this->termIsVisibleIn($record->getFilteredDataForPrincipal($principal, $app), $term)) {
                    $visible[] = $record->id;
                }
            } catch (\TypeError|\ErrorException) {
                // A field map the model cannot apply: redacted, and matching nothing.
                $redacted[] = $record->id;
            }
        }

        $plain = clone $query;
        $this->whereRawTermMatches($plain, $term);

        if ($redacted !== []) {
            $plain->whereIntegerNotInRaw('id', $redacted);
        }

        $scope->apply($plain);

        $ids = array_merge($plain->reorder()->pluck('id')->all(), $visible);

        $query->whereIntegerInRaw('id', $ids);
    }

    /**
     * The term as a literal, case-insensitive substring of the stored `data`.
     *
     * @param  Builder<Record>  $query
     */
    protected function whereRawTermMatches(Builder $query, string $term): void
    {
        if ($query->getConnection()->getDriverName() === 'pgsql') {
            $query->whereRaw("data::text ILIKE ? ESCAPE '!'", [$this->likePattern($term)]);
        } else {
            $query->whereRaw("data LIKE ? ESCAPE '!'", [$this->likePattern($term)]);
        }
    }

    /**
     * The term as a literal LIKE pattern.
     *
     * The term used to go into the pattern as typed, so `%` and `_` were wildcards: `_`
     * matched any one character and a lone `%` matched every record, which made the search
     * a pattern probe rather than the substring match it is documented as. The escape
     * character is `!` rather than a backslash because a backslash in an ESCAPE literal is
     * itself an escape on MySQL, and SQLite has no default escape character at all.
     */
    protected function likePattern(string $term): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
    }

    /**
     * Records whose ACL may hold a `field_access.hidden_fields` entry: a superset of the
     * records Record::getHiddenFieldsForPrincipal() can redact for any principal, which
     * reads hidden fields from that entry and from nowhere else. Off PostgreSQL the ACL
     * is matched as text, which can only over-include; the model re-decides each row.
     *
     * @param  Builder<Record>  $query
     */
    protected function whereCarriesHiddenFields(Builder $query): void
    {
        $query->whereRaw($query->getConnection()->getDriverName() === 'pgsql'
            ? "(acl->'field_access'->'hidden_fields') IS NOT NULL"
            : "COALESCE(acl, '') LIKE '%\"hidden!_fields\"%' ESCAPE '!'");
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
     * Does the term appear in this already-redacted data -- in a key or a scalar value?
     *
     * The model-evaluated path only. The values are scanned rather than re-serialised:
     * PHP's json_encode escapes slashes and non-ASCII where the stored text may not, and
     * comparing against it would silently drop any term containing `/` or an accent.
     *
     * @param  array<array-key, mixed>  $data
     */
    protected function termIsVisibleIn(array $data, string $term): bool
    {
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
}
