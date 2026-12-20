<?php

namespace Plugins\Search;

use App\Models\User;
use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\Dialect\HiddenFieldSubject;
use App\Support\Database\Dialect\UnsupportedEngineException;
use App\Support\PrincipalDTO;
use App\Support\Query\RecordReadScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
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
     *  - the term (D1), matched against the record's data with the fields hidden from this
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

        $this->whereTermVisibleTo($matches, $term, $app, $principal);

        // ADR 0001 §F7 — an app user's membership of an INHERITING collection is parent-derived, which
        // the plain per-record predicate cannot express (it returns only the member's own / public /
        // granted rows, so parent-granted messages were counted wrong and dropped off the page). For
        // an app user the membership clause is composed per collection: the InheritedReadSql EXISTS
        // predicate for each inheriting collection, the plain scope for the rest. So the count and the
        // page are taken over exactly the readable set -- meta.total exact, no post-count drop.
        // §F8 — a public key is anonymous and gated by the parent on inheriting collections too, so it
        // takes the same composed membership clause (its null app-user id means the parent must be
        // public/unrestricted-readable). A secret/master key keeps the plain scope.
        if (($principal->isAppUser() || $principal->isPublicKey()) && ! $principal->isMasterKey) {
            $this->applyAppUserMembership($matches, $app, $principal, $readable, $collectionId);
        } else {
            $scope->apply($matches);
        }

        $total = (clone $matches)->count();

        $items = (clone $matches)
            ->with('collection:id,name,app_id,access_policy')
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
        // ADR 0001 — a matched child of an INHERITING collection must be judged by its parent's
        // CURRENT ACL (read(P,R) AND narrowing), not the plain per-record rule the scope translates;
        // otherwise a removed member still finds children they authored or that name them. Each row
        // carries its own collection (with access_policy), so the check is per-collection.
        $parents = new \App\Support\Access\ParentAccessCache;
        $visible = $items->filter(function (Record $record) use ($scope, $principal, $app, $parents): bool {
            $collection = $record->collection;
            // §F8 — app users and public keys are both judged by the parent on inheriting collections.
            if ($principal !== null && ($principal->isAppUser() || $principal->isPublicKey()) && $collection !== null) {
                $policy = $collection->accessPolicy();
                if ($policy->isDeny()) {
                    return false;
                }
                if ($policy->hasParent()) {
                    return app(\App\Support\Access\RecordAccess::class)
                        ->canRead($record, $collection, $principal, $app, $parents);
                }
            }

            return $scope->allows($record);
        })->values();

        return ['items' => $visible, 'total' => $total];
    }

    /**
     * D1 on every engine: the term is a literal, case-insensitive substring of a visible
     * top-level key name or of a JSON string under a visible top-level key, where visible
     * means not hidden from this caller ON THIS ROW (SearchSql::visibleTermMatch). The
     * match is decided on the redacted fields and nowhere else, so a hidden value can
     * decide neither membership nor the total.
     *
     * An engine without that SQL refuses the search (UnsupportedEngineException): until
     * 1.2 every non-PostgreSQL driver matched records carrying hidden fields in PHP, over
     * every readable such record, which is no longer allowed.
     *
     * @param  Builder<Record>  $query
     */
    protected function whereTermVisibleTo(Builder $query, string $term, App $app, PrincipalDTO $principal): void
    {
        $dialect = app(DialectResolver::class)->for($query->getConnection());

        if (! $dialect->capabilities()->sqlSearch) {
            throw UnsupportedEngineException::for($dialect->engine(), 'Search');
        }

        $grammar = $query->getQuery()->getGrammar();

        $match = $dialect->search()->visibleTermMatch(
            $grammar->wrap($query->qualifyColumn('data')),
            $grammar->wrap($query->qualifyColumn('acl')),
            $term,
            $this->hiddenFieldSubject($app, $principal),
        );

        $query->whereRaw($match->sql, $match->bindings);
    }

    /**
     * Whom fields are hidden from, as Record::getHiddenFieldsForPrincipal() decides it:
     *
     *   master key, secret key, super admin   nobody: null
     *   public key (N4)                        every name under every entry
     *   dashboard member                       their id, and their role slug in this app
     *   app user                               their id
     */
    protected function hiddenFieldSubject(App $app, PrincipalDTO $principal): ?HiddenFieldSubject
    {
        if ($principal->isMasterKey) {
            return null;
        }

        if ($principal->isPublicKey()) {
            return HiddenFieldSubject::publicKey();
        }

        if ($principal->isKey()) {
            return null;
        }

        if ($principal->dashboardUserId !== null) {
            $user = User::find($principal->dashboardUserId);

            if ($user === null || $user->isSuperAdmin()) {
                return null;
            }

            return HiddenFieldSubject::dashboardUser($user->id, $app->getUserRoleSlug($user));
        }

        if ($principal->appUserId !== null) {
            return HiddenFieldSubject::appUser($principal->appUserId);
        }

        return null;
    }

    /**
     * ADR 0001 §F7 — an app user's read membership across the searched collections, as one WHERE
     * clause: the plain per-record scope for the non-inheriting collections, and the InheritedReadSql
     * EXISTS-on-parent predicate for each inheriting one, ORed and keyed by collection_id. Equal to
     * RecordAccess::canRead per row (InheritedReadDifferentialTest), so the count over it is exact.
     *
     * @param  Builder<Record>  $matches
     * @param  array<int, int>|null  $readable  the readable collection ids ([] / list for an app user)
     */
    protected function applyAppUserMembership(Builder $matches, App $app, PrincipalDTO $principal, ?array $readable, ?int $collectionId): void
    {
        $collections = RecordCollection::query()
            ->where('app_id', $app->id)
            ->when(is_array($readable), fn ($q) => $q->whereIn('id', $readable ?: [0]))
            ->when($collectionId, fn ($q) => $q->where('id', $collectionId))
            ->get(['id', 'name', 'app_id', 'access_policy']);

        $inheriting = $collections->filter(function (RecordCollection $c): bool {
            $policy = $c->accessPolicy();

            return $policy->isActive() && $policy->hasParent();
        });

        $plainIds = $collections->reject(fn (RecordCollection $c): bool => $inheriting->contains('id', $c->id))
            ->pluck('id')->all();

        $dialect = app(DialectResolver::class)->for($matches->getConnection());
        $hasSql = $dialect->capabilities()->sqlRecordAcl;
        $table = $matches->getModel()->getTable();

        $matches->where(function (Builder $outer) use ($plainIds, $inheriting, $app, $principal, $dialect, $hasSql, $table): void {
            if ($plainIds !== []) {
                $outer->orWhere(function (Builder $q) use ($plainIds, $app, $principal): void {
                    $q->whereIn('collection_id', $plainIds);
                    RecordReadScope::resolve(null, $app, $principal)->apply($q);
                });
            }

            foreach ($inheriting as $c) {
                $outer->orWhere(function (Builder $q) use ($c, $app, $principal, $dialect, $hasSql, $table): void {
                    $q->where('collection_id', $c->id);
                    if (! $hasSql) {
                        // Deferred path: the per-row filter (RecordAccess) below still enforces it; the
                        // count may then exceed the visible rows, as the pre-F7 behaviour did.
                        return;
                    }
                    $policy = $c->accessPolicy();
                    $fragment = $dialect->inheritedRead()->childReadableViaParent(
                        "{$table}.data", 'acl', $policy->parentField(), $app->id, $policy->parentCollectionId(), $principal->appUserId,
                    );
                    $q->whereRaw($fragment->sql, $fragment->bindings);
                });
            }

            // An app user with no readable collection at all matches nothing.
            if ($plainIds === [] && $inheriting->isEmpty()) {
                $outer->whereRaw('1 = 0');
            }
        });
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
}
