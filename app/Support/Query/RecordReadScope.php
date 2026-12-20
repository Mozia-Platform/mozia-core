<?php

namespace App\Support\Query;

use App\Models\User;
use App\Support\Database\Dialect\Contracts\RecordAclSql;
use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\Dialect\SqlFragment;
use App\Support\Database\Dialect\UnsupportedEngineException;
use App\Support\PrincipalDTO;
use Illuminate\Database\Eloquent\Builder;
use Modules\Apps\app\Models\App;
use Modules\Records\app\Models\Record;

/**
 * REL-03: the record-level read ACL, as a WHERE clause applied before count, offset,
 * limit and cursor selection.
 *
 * The listing used to fetch a window of the UNFILTERED match set and drop unreadable rows
 * from it in PHP. Everything computed from that window described records the caller
 * cannot read: meta.total became the size of the filtered page, pages came back short,
 * and next/prev cursors were encoded from the first and last raw rows -- handing out the
 * id and sort value of a record whose ACL denies the caller.
 *
 * The rules are Record's own, and resolve() picks between them in the same order
 * RecordService::filterByAcl does:
 *
 *   dashboard user (session or principal)  Record::canUserRead
 *   master key, super admin, app owner      everything
 *   app user                                Record::canPrincipalRead
 *   any other key, or no principal          ACL absent or `read` absent/null only
 *
 * Every supported engine gets the rules as SQL from its dialect (RecordAclSql): records.acl
 * is jsonb on PostgreSQL and JSON on MySQL and MariaDB. An engine without that SQL refuses
 * the read with UnsupportedEngineException; until 1.2 every non-PostgreSQL driver had ids
 * computed by the model over the ACL columns of the whole match set instead, which read
 * ACL metadata of records the caller cannot read and is no longer allowed.
 *
 * D2: a malformed ACL part (a scalar `read`, `app_users` or `roles`) grants nothing, and
 * the record is excluded unless another clause grants it. The model rules agree since 1.2
 * (they no longer throw on those shapes), and role grants are strict on both sides: only a
 * JSON string equal to the slug byte for byte.
 */
class RecordReadScope
{
    public const FULL = 'full';

    public const UNRESTRICTED_ONLY = 'unrestricted_only';

    public const APP_USER = 'app_user';

    public const DASHBOARD_USER = 'dashboard_user';

    /**
     * ADR 0001 — an app user reading an INHERITING collection. The per-record ACL predicate would
     * wrongly return only the member's own children (they store the {"parent": true} marker), so SQL
     * applies NO per-record predicate here: the full candidate set flows to RecordService::filterByAcl,
     * which decides read(P,R) AND narrowing(P,C) with a request-local ParentAccessCache. Because a
     * scope object is still present, the result is acl_scoped, so meta.total and cursors are safely
     * withheld whenever any child is dropped. (The indexed EXISTS-on-parent SQL predicate is the
     * performance optimization deferred to a follow-up; this path is correct on every engine.)
     */
    public const APP_USER_INHERITED = 'app_user_inherited';

    protected function __construct(
        public readonly string $kind,
        protected readonly App $app,
        protected readonly ?PrincipalDTO $principal = null,
        protected readonly ?User $user = null,
        protected readonly ?string $roleSlug = null,
    ) {}

    /**
     * The scope for one caller, chosen exactly as RecordService::filterByAcl chooses its rule.
     */
    public static function resolve(?User $user, App $app, ?PrincipalDTO $principal = null, ?\Modules\Collections\app\Models\Collection $collection = null): static
    {
        if ($user !== null) {
            return self::forDashboardUser($user, $app);
        }

        if ($principal !== null) {
            if ($principal->isMasterKey) {
                return new static(self::FULL, $app);
            }

            if ($principal->isAppUser()) {
                $policy = $collection?->accessPolicy();
                if ($policy !== null && $policy->isActive() && $policy->hasParent()) {
                    return new static(self::APP_USER_INHERITED, $app, principal: $principal);
                }

                return new static(self::APP_USER, $app, principal: $principal);
            }

            if ($principal->isKey()) {
                return new static(self::UNRESTRICTED_ONLY, $app);
            }

            if ($principal->isDashboardUser()) {
                $dashboardUser = User::find($principal->dashboardUserId);

                if ($dashboardUser) {
                    return self::forDashboardUser($dashboardUser, $app);
                }
            }
        }

        return new static(self::UNRESTRICTED_ONLY, $app);
    }

    protected static function forDashboardUser(User $user, App $app): static
    {
        // Record::canUserRead admits a super admin before reading the ACL, and
        // resolveReadAccess admits the app owner whatever the ACL says.
        if ($user->isSuperAdmin() || $app->owner_id === $user->id) {
            return new static(self::FULL, $app, user: $user);
        }

        return new static(self::DASHBOARD_USER, $app, user: $user, roleSlug: $app->getUserRoleSlug($user));
    }

    /**
     * Only a scope that reads every record may share a cached result. Every other scope's
     * answer depends on record ACLs and role memberships, and not every write to those
     * fires the events that flush the query cache.
     */
    public function isCacheable(): bool
    {
        return $this->kind === self::FULL;
    }

    public function fingerprint(): string
    {
        return $this->kind;
    }

    /**
     * The ACL as a WHERE clause, composed from the engine's own clauses. An engine without
     * them refuses the read: there is no in-memory fallback that would read the ACLs of
     * records the caller cannot read and decide membership in PHP (contract rule 2).
     */
    public function apply(Builder $builder): void
    {
        // FULL reads every row; APP_USER_INHERITED applies no per-record predicate and defers the
        // whole decision to the policy-aware RecordService::filterByAcl (ADR 0001).
        if ($this->kind === self::FULL || $this->kind === self::APP_USER_INHERITED) {
            return;
        }

        $dialect = app(DialectResolver::class)->for($builder->getConnection());

        if (! $dialect->capabilities()->sqlRecordAcl) {
            throw UnsupportedEngineException::for($dialect->engine(), 'The record read ACL');
        }

        $sql = $dialect->recordAcl();

        $builder->where(fn (Builder $q) => $this->applyClauses($q, $sql));
    }

    /**
     * The model's own answer for one record: the reference the SQL is tested against
     * (RecordAclDifferentialTest), never a filter of the match set.
     */
    public function allows(Record $record): bool
    {
        return match ($this->kind) {
            self::FULL => true,
            self::UNRESTRICTED_ONLY => self::unrestricted($record),
            self::APP_USER => $record->canPrincipalRead($this->principal, $this->app),
            // Inherited reads are decided by RecordService::filterByAcl, not by allows(); the plain
            // own-rule here is a harmless lower bound used only by the differential test.
            self::APP_USER_INHERITED => $record->canPrincipalRead($this->principal, $this->app),
            self::DASHBOARD_USER => $record->canUserRead($this->user, $this->app),
        };
    }

    protected static function unrestricted(Record $record): bool
    {
        $acl = $record->acl;

        return empty($acl) || ! isset($acl['read']);
    }

    /**
     * The clauses of one rule, ORed. `acl` and `created_by` stay bare column names, as they
     * always were in this query (records is its only table), so the PostgreSQL text is
     * unchanged.
     */
    protected function applyClauses(Builder $q, RecordAclSql $sql): void
    {
        $this->orWhereFragment($q, $sql->unrestrictedRead('acl'), first: true);

        if ($this->kind === self::UNRESTRICTED_ONLY) {
            return;
        }

        $this->orWhereFragment($q, $sql->publicRead('acl'));

        if ($this->kind === self::APP_USER) {
            $appUserId = $this->principal->appUserId;

            if ($appUserId !== null) {
                // $this->created_by === $principal->appUserId
                $q->orWhere('created_by', $appUserId);
                $this->orWhereFragment($q, $sql->principalIdGrant('acl', 'app_users', $appUserId));
            }

            return;
        }

        $this->orWhereFragment($q, $sql->principalIdGrant('acl', 'dashboard_users', $this->user->id));

        // Record::resolveReadAccess asks for a truthy slug, so "" and "0" grant nothing.
        if ($this->roleSlug) {
            $this->orWhereFragment($q, $sql->roleGrant('acl', $this->roleSlug));
        }
    }

    protected function orWhereFragment(Builder $q, SqlFragment $fragment, bool $first = false): void
    {
        $first
            ? $q->whereRaw($fragment->sql, $fragment->bindings)
            : $q->orWhereRaw($fragment->sql, $fragment->bindings);
    }
}
