<?php

namespace App\Support\Query;

use App\Models\User;
use App\Support\PrincipalDTO;
use Illuminate\Database\Eloquent\Builder;
use Modules\Apps\app\Models\App;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Services\RecordAuthorizationService;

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
 *   secret key with records.read + .update  everything (A7, keyReadsEveryRecord)
 *   app user                                Record::canPrincipalRead
 *   any other key, or no principal          ACL absent or `read` absent/null only
 *
 * PostgreSQL gets an exact SQL translation (records.acl is jsonb there). Every other
 * driver gets ids computed by the model methods themselves over the ACL columns of the
 * match set -- exact by construction, and the only path on engines that are not certified.
 *
 * Where the PHP rules THROW on a malformed ACL (a scalar `read`, `app_users` or `roles`),
 * the listing used to answer 500. Here the malformed part grants nothing and the record
 * is excluded unless another clause grants it. That fails closed and is the one deliberate
 * difference from the PHP rules.
 */
class RecordReadScope
{
    public const FULL = 'full';

    public const UNRESTRICTED_ONLY = 'unrestricted_only';

    public const APP_USER = 'app_user';

    public const DASHBOARD_USER = 'dashboard_user';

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
    public static function resolve(?User $user, App $app, ?PrincipalDTO $principal = null): static
    {
        if ($user !== null) {
            return self::forDashboardUser($user, $app);
        }

        if ($principal !== null) {
            if ($principal->isMasterKey) {
                return new static(self::FULL, $app);
            }

            if ($principal->isAppUser()) {
                return new static(self::APP_USER, $app, principal: $principal);
            }

            if ($principal->isKey()) {
                return app(RecordAuthorizationService::class)->keyReadsEveryRecord($principal, $app)
                    ? new static(self::FULL, $app)
                    : new static(self::UNRESTRICTED_ONLY, $app);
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

    public function apply(Builder $builder): void
    {
        if ($this->kind === self::FULL) {
            return;
        }

        if ($this->translatesToSql($builder)) {
            $grantingRoleLists = $this->grantingRoleLists($builder);
            $builder->where(fn (Builder $q) => $this->applyPostgres($q, $grantingRoleLists));

            return;
        }

        // Every other driver: the model decides, over the ACL columns of the match set only.
        // This reads ACL metadata of unreadable rows into memory -- never their data -- and
        // is linear in the match count; it is the price of exactness on engines that are not
        // certified and have no SQL translation yet.
        $ids = (clone $builder)
            ->select(['id', 'acl', 'created_by'])
            ->reorder()
            ->cursor()
            ->filter(fn (Record $record): bool => $this->allows($record))
            ->map(fn (Record $record): int => $record->id)
            ->values()
            ->all();

        $builder->whereIntegerInRaw('id', $ids);
    }

    /**
     * records.acl is jsonb only on PostgreSQL; the translation below is written for it.
     * Overridable so a test can drive the model-evaluated path on the same engine.
     */
    protected function translatesToSql(Builder $builder): bool
    {
        return $builder->getConnection()->getDriverName() === 'pgsql';
    }

    /**
     * The model's own answer for one record -- the non-PostgreSQL path, and the reference
     * the SQL translation is tested against.
     */
    public function allows(Record $record): bool
    {
        try {
            return match ($this->kind) {
                self::FULL => true,
                self::UNRESTRICTED_ONLY => self::unrestricted($record),
                self::APP_USER => $record->canPrincipalRead($this->principal, $this->app),
                self::DASHBOARD_USER => $record->canUserRead($this->user, $this->app),
            };
        } catch (\TypeError) {
            // A malformed ACL the rule cannot read. See the class docblock.
            return false;
        }
    }

    protected static function unrestricted(Record $record): bool
    {
        $acl = $record->acl;

        return empty($acl) || ! isset($acl['read']);
    }

    /*
    |--------------------------------------------------------------------------
    | PostgreSQL translation
    |--------------------------------------------------------------------------
    |
    | Each clause names the PHP condition it reproduces. PHP reads the ACL as
    | json_decode() of jsonb's own text output, so a JSON value's type and rendering
    | here are exactly what the PHP rules see.
    */

    /** @param  array<int, string>|null  $grantingRoleLists  see grantingRoleLists() */
    protected function applyPostgres(Builder $q, ?array $grantingRoleLists): void
    {
        // empty($acl) || ! isset($acl['read']): no ACL, a non-object ACL, no `read` key,
        // or `read` stored as JSON null.
        $q->whereRaw("COALESCE(jsonb_typeof(acl->'read'), 'null') = 'null'");

        if ($this->kind === self::UNRESTRICTED_ONLY) {
            return;
        }

        // $acl['read']['public'] === true -- the JSON boolean, not "true" or 1.
        $q->orWhereRaw("(acl->'read'->'public') = 'true'::jsonb");

        if ($this->kind === self::APP_USER) {
            $appUserId = $this->principal->appUserId;

            if ($appUserId !== null) {
                // $this->created_by === $principal->appUserId
                $q->orWhere('created_by', $appUserId);
                $this->orIntegerIdIn($q, 'app_users', $appUserId);
            }

            return;
        }

        $this->orIntegerIdIn($q, 'dashboard_users', $this->user->id);
        $this->orRoleGrant($q, $grantingRoleLists);
    }

    /**
     * Record::principalIdsIn($acl['read'], $key) contains $id: the key holds a JSON array
     * or object, and one of its values is a JSON integer equal to $id. A string "5" or a
     * float 5.5 is not an int to is_int(), and jsonb renders an integer exactly as PHP's
     * json_decode needs to see it to produce one, so the text comparison is exact.
     */
    protected function orIntegerIdIn(Builder $q, string $key, int $id): void
    {
        $path = "acl->'read'->'{$key}'";

        $q->orWhereRaw(
            "EXISTS (SELECT 1 FROM jsonb_array_elements(CASE WHEN jsonb_typeof({$path}) = 'array' THEN {$path} ELSE '[]'::jsonb END) AS e(v) WHERE jsonb_typeof(e.v) = 'number' AND e.v::text = ?)"
            ." OR EXISTS (SELECT 1 FROM jsonb_each(CASE WHEN jsonb_typeof({$path}) = 'object' THEN {$path} ELSE '{}'::jsonb END) AS e(k, v) WHERE jsonb_typeof(e.v) = 'number' AND e.v::text = ?)",
            [(string) $id, (string) $id],
        );
    }

    /**
     * Record::resolveReadAccess: in_array($userRoleSlug, $acl['read']['roles']), a LOOSE
     * comparison, reached only when the user holds a truthy role slug.
     *
     * For a non-numeric slug, PHP 8's `==` against each JSON value reduces to: a string
     * equal byte for byte, or the boolean true (a non-empty string is truthy). Numbers,
     * null, false and nested arrays never equal a non-numeric string.
     *
     * @param  array<int, string>|null  $grantingRoleLists  see grantingRoleLists()
     */
    protected function orRoleGrant(Builder $q, ?array $grantingRoleLists): void
    {
        $slug = $this->roleSlug;

        if (! $slug) {
            return;
        }

        $path = "acl->'read'->'roles'";

        if ($grantingRoleLists === null) {
            $q->orWhereRaw(
                "EXISTS (SELECT 1 FROM jsonb_array_elements(CASE WHEN jsonb_typeof({$path}) = 'array' THEN {$path} ELSE '[]'::jsonb END) AS e(v) WHERE (jsonb_typeof(e.v) = 'string' AND e.v #>> '{}' = ?) OR e.v = 'true'::jsonb)"
                ." OR EXISTS (SELECT 1 FROM jsonb_each(CASE WHEN jsonb_typeof({$path}) = 'object' THEN {$path} ELSE '{}'::jsonb END) AS e(k, v) WHERE (jsonb_typeof(e.v) = 'string' AND e.v #>> '{}' = ?) OR e.v = 'true'::jsonb)",
                [$slug, $slug],
            );

            return;
        }

        if ($grantingRoleLists !== []) {
            // md5 hex digits only, so the array literal needs no escaping.
            $q->orWhereRaw("md5(({$path})::text) = ANY(?::text[])", ['{'.implode(',', $grantingRoleLists).'}']);
        }
    }

    /**
     * A NUMERIC role slug ("7") compares numerically with numbers and numeric strings under
     * PHP's `==`, which has no faithful SQL spelling. So the distinct role lists among the
     * records this query can match are evaluated with in_array() itself, and the lists that
     * grant are matched by the md5 of their exact jsonb text.
     *
     * Null when the slug is absent or non-numeric: orRoleGrant() then needs no list.
     *
     * @return array<int, string>|null
     */
    protected function grantingRoleLists(Builder $builder): ?array
    {
        if ($this->kind !== self::DASHBOARD_USER || ! $this->roleSlug || ! is_numeric($this->roleSlug)) {
            return null;
        }

        $path = "acl->'read'->'roles'";

        $lists = (clone $builder)
            ->reorder()
            ->whereRaw("jsonb_typeof({$path}) IN ('array', 'object')")
            ->selectRaw("DISTINCT ({$path})::text AS roles")
            ->toBase()
            ->pluck('roles');

        $granting = [];

        foreach ($lists as $text) {
            $roles = json_decode($text, true);

            if (is_array($roles) && in_array($this->roleSlug, $roles)) {
                $granting[] = md5($text);
            }
        }

        return $granting;
    }
}
