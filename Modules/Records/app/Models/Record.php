<?php

namespace Modules\Records\app\Models;

use App\Casts\RecordData;
use App\Models\User;
use App\Support\PrincipalDTO;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Arr;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;

class Record extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $fillable = [
        'app_id',
        'collection_id',
        'data',
        'acl',
        'created_by',
    ];

    /**
     * Get the factory for the model.
     */
    protected static function newFactory(): \Modules\Records\database\factories\RecordFactory
    {
        return \Modules\Records\database\factories\RecordFactory::new();
    }

    protected function casts(): array
    {
        return [
            // Stage 2 G1/G3/G5: stored by the record JSON shape rules (RecordJsonShape).
            'data' => RecordData::class,
            'acl' => 'array',
        ];
    }

    /**
     * Get the app that owns this record.
     */
    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }

    /**
     * Get the collection this record belongs to.
     */
    public function collection(): BelongsTo
    {
        return $this->belongsTo(Collection::class);
    }

    /**
     * Get the app user who created this record.
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(AppUser::class, 'created_by');
    }

    /**
     * Check if a principal (API key, app user) can read this record.
     * Mirrors RealtimeEventBroadcaster::checkAcl for consistency.
     */
    public function canPrincipalRead(PrincipalDTO $principal, App $app): bool
    {
        if ($principal->isMasterKey) {
            return true;
        }

        $acl = $this->acl;

        if (empty($acl) || ! isset($acl['read'])) {
            return true;
        }

        if (isset($acl['read']['public']) && $acl['read']['public'] === true) {
            return true;
        }

        if ($principal->appUserId !== null) {
            if ($this->created_by === $principal->appUserId) {
                return true;
            }

            if (in_array($principal->appUserId, self::appUserIdsIn($acl['read'] ?? null), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if a principal (app user) can write this record.
     *
     * Deliberately stricter than canPrincipalRead: an absent ACL grants read to
     * everyone but write to nobody except the record's creator. An app user who only
     * holds a public key reaches this method with no appUserId and is denied.
     */
    public function canPrincipalWrite(PrincipalDTO $principal, App $app): bool
    {
        if ($principal->isMasterKey) {
            return true;
        }

        if ($this->app_id !== $app->id || $principal->appId !== $app->id) {
            return false;
        }

        if ($principal->appUserId === null) {
            return false;
        }

        if ($this->created_by === $principal->appUserId) {
            return true;
        }

        return in_array($principal->appUserId, self::appUserIdsIn($this->acl['write'] ?? null), true);
    }

    /**
     * ADR 0001 §2.4 — the NARROWING term for an inheriting child, evaluated for an app-user
     * principal. The parent term (read of the parent record) is mandatory and is applied by
     * RecordAccess; this only decides whether the child's OWN acl.read further restricts the
     * reader. The creator shortcut counts ONLY here, where it can never outlive the parent term.
     *
     *  - no grant list on read (absent / null / {} / {"parent": true}) → true (parent decides);
     *  - a grant list present → the app user must be in `app_users` OR be the child's creator;
     *  - a malformed (non-object) read → the creator only.
     *
     * Every grant key is counted (not only app_users), so a legacy child readable only by
     * dashboard_users does not silently become readable to every parent member.
     */
    public function narrowsToAppUser(PrincipalDTO $principal): bool
    {
        $read = $this->acl['read'] ?? null;

        if ($read === null) {
            return true;
        }

        if (is_array($read)) {
            $hasGrantList = false;
            foreach (['app_users', 'dashboard_users', 'users', 'roles'] as $grantKey) {
                if (array_key_exists($grantKey, $read)) {
                    $hasGrantList = true;
                    break;
                }
            }
            if (! $hasGrantList) {
                return true;
            }

            if ($principal->appUserId === null) {
                return false;
            }

            return $this->created_by === $principal->appUserId
                || in_array($principal->appUserId, self::appUserIdsIn($read), true);
        }

        // Malformed (scalar) read: the child's creator only.
        return $principal->appUserId !== null && $this->created_by === $principal->appUserId;
    }

    /**
     * App-user ids named by one half of an ACL.
     *
     * Only the explicit `app_users` key counts. The legacy bare `users` key grants
     * nobody — see the note on dashboardUserIdsIn() for why it cannot be read as
     * either principal type.
     *
     * @return array<int, int>
     */
    protected static function appUserIdsIn(mixed $side): array
    {
        return self::principalIdsIn($side, 'app_users');
    }

    /** Public accessor for the app-user ids named by one ACL side (ADR 0001, RecordAccess). */
    public static function appUserIdsInAcl(mixed $side): array
    {
        return self::appUserIdsIn($side);
    }

    /**
     * Integer ids under one explicit key of one half of an ACL.
     *
     * $side is whatever was stored under `read` or `write`. A scalar there names nobody
     * (D2: a malformed grant fails closed) instead of raising a TypeError that answered
     * 500 to every read or write of the record.
     *
     * @return array<int, int>
     */
    protected static function principalIdsIn(mixed $side, string $key): array
    {
        if (! is_array($side) || ! is_array($side[$key] ?? null)) {
            return [];
        }

        return array_values(array_filter(
            $side[$key],
            static fn (mixed $id): bool => is_int($id),
        ));
    }

    /**
     * Field names restricted for one principal by one `field_access` map.
     *
     * Restriction keys fail closed in the opposite direction to the grant keys, because
     * their polarity is opposite. For a grant, an ambiguous `users` entry must name
     * nobody — resolving it would hand access to a stranger sharing the number. For a
     * restriction, ignoring it would *expose* a field that was being redacted, so an
     * ambiguous entry applies to **both** id spaces: whoever it meant is still covered.
     * Over-redaction is the safe error here, and it never grants anything.
     *
     * `field_access` is validated as nothing more than an array, so every level below it
     * is whatever was stored. $map is therefore `mixed`: a scalar where a map belongs
     * must yield no restrictions, not a TypeError that 500s every read of the record.
     *
     * Field names are cast rather than dropped. A JSON array may hold numbers, and
     * `{"3": [100]}` is a legitimate way to name the field `100` — dropping it would
     * expose that field, which is the very failure this method exists to prevent.
     *
     * @param  mixed  $map  one of hidden_fields / readonly_fields
     * @return array<int, string>
     */
    protected static function restrictedFieldsIn(mixed $map, string $typedKey, int $id): array
    {
        if (! is_array($map)) {
            return [];
        }

        $key = (string) $id;
        $fields = [];

        foreach ([$typedKey, 'users'] as $space) {
            if (isset($map[$space][$key]) && is_array($map[$space][$key])) {
                $fields = array_merge($fields, $map[$space][$key]);
            }
        }

        return array_values(array_map(
            static fn (mixed $f): string => (string) $f,
            array_filter($fields, static fn (mixed $f): bool => is_string($f) || is_int($f) || is_float($f)),
        ));
    }

    /**
     * Every field name one `field_access` map restricts for anyone, in any id space.
     *
     * The union of what restrictedFieldsIn() would return across every entry: the
     * `app_users`, `dashboard_users`, legacy `users` and `roles` spaces, and any other
     * space a writer stored, since an unknown space is still a restriction somebody
     * meant. It answers for a caller who cannot be told apart from any of the principals
     * the map names -- a public client key (N4). Over-redaction is the safe error, and
     * it never grants anything. Shapes restrictedFieldsIn() ignores are ignored here too,
     * so this never withholds a field that no principal has withheld.
     *
     * @param  mixed  $map  one of hidden_fields / readonly_fields
     * @return array<int, string>
     */
    public static function everyRestrictedFieldIn(mixed $map): array
    {
        if (! is_array($map)) {
            return [];
        }

        $fields = [];

        foreach ($map as $subjects) {
            if (! is_array($subjects)) {
                continue;
            }

            foreach ($subjects as $entry) {
                if (! is_array($entry)) {
                    continue;
                }

                foreach ($entry as $field) {
                    if (is_string($field) || is_int($field) || is_float($field)) {
                        $fields[] = (string) $field;
                    }
                }
            }
        }

        return array_values(array_unique($fields));
    }

    /**
     * Dashboard-user ids named by one half of an ACL.
     *
     * Only the explicit `dashboard_users` key counts.
     *
     * The legacy bare `users` key is deliberately read by neither this method nor
     * appUserIdsIn(). Two writers filled it with two different id spaces: the record
     * API accepts an `acl` from a dashboard session (which naturally means users.id)
     * and from a server integration naming an app user (app_users.id). `users.id` and
     * `app_users.id` are separate sequences and overlap, so a bare number cannot say
     * which person it meant. Matching it against both spaces is the RISK-13 collision;
     * picking one space silently re-points every grant written by the other writer at
     * a stranger who happens to share the number. So an ambiguous entry grants nobody
     * and has to be rewritten to an explicit key. Record ownership is unaffected:
     * canPrincipalRead()/canPrincipalWrite() admit the creator via `created_by`, not
     * via the ACL, so owner-scoped records keep working untouched.
     *
     * @return array<int, int>
     */
    protected static function dashboardUserIdsIn(mixed $side): array
    {
        return self::principalIdsIn($side, 'dashboard_users');
    }

    /**
     * Get the list of read-only fields for a principal (app user) based on ACL.
     * Master key and API key bypass field_access; app users respect readonly_fields.
     *
     * @return array<string>
     */
    public function getReadonlyFieldsForPrincipal(PrincipalDTO $principal, App $app): array
    {
        if ($principal->isMasterKey || $principal->isKey()) {
            return [];
        }

        if ($principal->dashboardUserId !== null) {
            $user = User::find($principal->dashboardUserId);

            return $user ? $this->getReadonlyFieldsForUser($user, $app) : [];
        }

        $acl = $this->acl;

        if (empty($acl) || ! isset($acl['field_access']['readonly_fields'])) {
            return [];
        }

        $readonlyFields = $acl['field_access']['readonly_fields'];
        $fields = [];

        if ($principal->appUserId !== null) {
            $fields = self::restrictedFieldsIn($readonlyFields, 'app_users', $principal->appUserId);
        }

        return array_unique($fields);
    }

    /**
     * Check if a user can read this record based on ACL.
     *
     * Not cached (REL-04). The answer used to be kept in Cache::memo() for 60 seconds
     * under a key naming neither the app nor the user's role; memo() writes through to
     * the shared store and nothing ever invalidated the key, so a revoked user kept
     * reading for up to a minute and an answer given under one app was reused under
     * another. A decision now reads the record's current ACL and the user's current role
     * on every call.
     *
     * ACL format. A principal is named by the key for its own id space —
     * `app_users` is app_users.id, `dashboard_users` is users.id. The two sequences
     * overlap, so the legacy bare `users` key is ambiguous and grants nobody; see
     * dashboardUserIdsIn().
     * {
     *   "read": {"app_users": [1, 2], "dashboard_users": [4], "roles": ["admin"]},
     *   "write": {"app_users": [1], "roles": ["admin"]},
     *   "field_access": {
     *     "hidden_fields": {"roles": {"viewer": ["internal_notes"]}, "app_users": {"5": ["secret"]}},
     *     "readonly_fields": {"roles": {"editor": ["status"]}, "dashboard_users": {"3": ["status"]}}
     *   }
     * }
     */
    public function canUserRead(User $user, ?App $app = null): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        return $this->resolveReadAccess($user, $app);
    }

    /**
     * Check if a user can write this record based on ACL. Not cached; see canUserRead().
     */
    public function canUserWrite(User $user, ?App $app = null): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        return $this->resolveWriteAccess($user, $app);
    }

    /**
     * Get the list of fields hidden from a user based on ACL.
     *
     * @return array<string>
     */
    public function getHiddenFieldsForUser(User $user, ?App $app = null): array
    {
        if ($user->isSuperAdmin()) {
            return [];
        }

        $acl = $this->acl;

        if (empty($acl) || ! isset($acl['field_access']['hidden_fields'])) {
            return [];
        }

        $hiddenFields = $acl['field_access']['hidden_fields'];
        $fields = [];

        // Check user-specific hidden fields
        // Restrictions are not grants: an ambiguous `users` entry still applies here,
        // because dropping it would expose a redacted field. See restrictedFieldsIn().
        $fields = self::restrictedFieldsIn($hiddenFields, 'dashboard_users', $user->id);

        // Check role-specific hidden fields
        if ($app && isset($hiddenFields['roles'])) {
            $roleSlug = $app->getUserRoleSlug($user);

            if ($roleSlug && isset($hiddenFields['roles'][$roleSlug])
                && is_array($hiddenFields['roles'][$roleSlug])) {
                $fields = array_merge($fields, $hiddenFields['roles'][$roleSlug]);
            }
        }

        return array_unique($fields);
    }

    /**
     * Get the list of read-only fields for a user based on ACL.
     *
     * @return array<string>
     */
    public function getReadonlyFieldsForUser(User $user, ?App $app = null): array
    {
        if ($user->isSuperAdmin()) {
            return [];
        }

        $acl = $this->acl;

        if (empty($acl) || ! isset($acl['field_access']['readonly_fields'])) {
            return [];
        }

        $readonlyFields = $acl['field_access']['readonly_fields'];
        $fields = [];

        // Check user-specific readonly fields
        // Restrictions are not grants: an ambiguous `users` entry still applies here,
        // because dropping it would expose a redacted field. See restrictedFieldsIn().
        $fields = self::restrictedFieldsIn($readonlyFields, 'dashboard_users', $user->id);

        // Check role-specific readonly fields
        if ($app && isset($readonlyFields['roles'])) {
            $roleSlug = $app->getUserRoleSlug($user);

            if ($roleSlug && isset($readonlyFields['roles'][$roleSlug])
                && is_array($readonlyFields['roles'][$roleSlug])) {
                $fields = array_merge($fields, $readonlyFields['roles'][$roleSlug]);
            }
        }

        return array_unique($fields);
    }

    /**
     * Get the list of fields hidden from a principal based on ACL.
     * Master and secret keys see all fields; app users respect field_access.hidden_fields;
     * a public client key sees no field that any entry hides from anyone (N4).
     *
     * @return array<string>
     */
    public function getHiddenFieldsForPrincipal(PrincipalDTO $principal, App $app): array
    {
        if ($principal->isMasterKey) {
            return [];
        }

        // N4: a public key -- javascript_key, client_key, dotnet_key -- ships inside the
        // client, so it identifies an app, not a caller. Every app user named by
        // `hidden_fields` holds it and can drop their session token to present it alone,
        // and so can a dashboard member whose role hides a field. Bypassing field_access
        // here, as the server keys do, handed each of them back the very field withheld
        // from them. The caller behind a public key could be any of those principals, so
        // it sees what the most restricted of them sees: every field named anywhere in the
        // map is withheld. isPublicKey() fails closed on a key with no resolved AppKey.
        if ($principal->isPublicKey()) {
            $acl = $this->acl;

            return is_array($acl)
                ? self::everyRestrictedFieldIn($acl['field_access']['hidden_fields'] ?? null)
                : [];
        }

        if ($principal->isKey()) {
            return [];
        }

        if ($principal->dashboardUserId !== null) {
            $user = User::find($principal->dashboardUserId);

            return $user ? $this->getHiddenFieldsForUser($user, $app) : [];
        }

        $acl = $this->acl;

        if (empty($acl) || ! isset($acl['field_access']['hidden_fields'])) {
            return [];
        }

        $hiddenFields = $acl['field_access']['hidden_fields'];
        $fields = [];

        if ($principal->appUserId !== null) {
            $fields = self::restrictedFieldsIn($hiddenFields, 'app_users', $principal->appUserId);
        }

        return array_unique($fields);
    }

    /**
     * Filter the record's data removing hidden fields for a user.
     *
     * @return array<string, mixed>
     */
    public function getFilteredDataForUser(User $user, ?App $app = null): array
    {
        return self::withoutFields($this->data ?? [], $this->getHiddenFieldsForUser($user, $app));
    }

    /**
     * Filter the record's data removing hidden fields for a principal.
     *
     * @return array<string, mixed>
     */
    public function getFilteredDataForPrincipal(PrincipalDTO $principal, App $app): array
    {
        return self::withoutFields($this->data ?? [], $this->getHiddenFieldsForPrincipal($principal, $app));
    }

    /**
     * Record data with the named fields removed.
     *
     * A dotted name reaches into nested data. Without that, storing
     * `hidden_fields: {"7": ["profile.ssn"]}` redacted nothing at all -- `field_access`
     * is validated as no more than an array, so such a name is accepted -- while the
     * query gate treats it as hidden. The operator would read a confident refusal and
     * still find the value in every response body.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $fields
     * @return array<string, mixed>
     */
    protected static function withoutFields(array $data, array $fields): array
    {
        if ($fields === []) {
            return $data;
        }

        foreach ($fields as $field) {
            if (str_contains($field, '.')) {
                Arr::forget($data, $field);

                continue;
            }

            unset($data[$field]);
        }

        return $data;
    }

    /**
     * Resolve read access.
     */
    protected function resolveReadAccess(User $user, ?App $app): bool
    {
        $acl = $this->acl;

        // No ACL means public read
        if (empty($acl) || ! isset($acl['read'])) {
            return true;
        }

        // Check user-level read permission
        if (in_array($user->id, self::dashboardUserIdsIn($acl['read'] ?? null), true)) {
            return true;
        }

        // Role-level read permission (custom roles too). D2: strict, so only the slug
        // itself as a string grants -- never `true`, and never a number for a numeric
        // slug -- and a `roles` that is not a list or object grants nothing.
        if (isset($acl['read']['roles']) && $app) {
            $userRoleSlug = $app->getUserRoleSlug($user);
            $roles = $acl['read']['roles'];

            if ($userRoleSlug && is_array($roles) && in_array($userRoleSlug, $roles, true)) {
                return true;
            }
        }

        // Check public access flag
        if (isset($acl['read']['public']) && $acl['read']['public'] === true) {
            return true;
        }

        // Owner always can read
        if ($app && $app->owner_id === $user->id) {
            return true;
        }

        return false;
    }

    /**
     * Resolve write access.
     */
    protected function resolveWriteAccess(User $user, ?App $app): bool
    {
        $acl = $this->acl;

        // No ACL means public write
        if (empty($acl) || ! isset($acl['write'])) {
            return true;
        }

        // Check user-level write permission
        if (in_array($user->id, self::dashboardUserIdsIn($acl['write'] ?? null), true)) {
            return true;
        }

        // Role-level write permission, as strict as read (D2): a malformed `roles`
        // denies instead of raising a TypeError (a 500 on every write of the record).
        if (isset($acl['write']['roles']) && $app) {
            $userRoleSlug = $app->getUserRoleSlug($user);
            $roles = $acl['write']['roles'];

            if ($userRoleSlug && is_array($roles) && in_array($userRoleSlug, $roles, true)) {
                return true;
            }
        }

        // Owner always can write
        if ($app && $app->owner_id === $user->id) {
            return true;
        }

        return false;
    }
}
