<?php

namespace App\Services;

use App\Enums\Permission;
use App\Models\User;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;

/**
 * Centralized ACL enforcement service.
 *
 * Provides a single entry point for checking:
 * - User + App permission checks (role-based)
 * - App Key scope checks
 * - Master key bypass
 * - Super admin bypass
 * - Owner bypass
 * - Field-level ACL helpers
 */
class ACLService
{
    /**
     * Check if a user has a specific permission on an app.
     * Considers: super admin, owner, role-based permissions.
     */
    public function userCan(User $user, App $app, Permission|string $permission): bool
    {
        // Super admins bypass all ACL
        if ($this->isSuperAdmin($user)) {
            return true;
        }

        return $app->userHasPermission($user, $permission);
    }

    /**
     * Check if a user has any of the given permissions.
     *
     * @param  array<Permission|string>  $permissions
     */
    public function userCanAny(User $user, App $app, array $permissions): bool
    {
        if ($this->isSuperAdmin($user)) {
            return true;
        }

        return $app->userHasAnyPermission($user, $permissions);
    }

    /**
     * Check if an App Key has access to a given scope.
     *
     * Master keys bypass all scope checks.
     */
    public function appKeyCan(AppKey $appKey, string $scope): bool
    {
        if ($appKey->isMasterKey()) {
            return true;
        }

        if ($appKey->scopes === null) {
            return true; // No scopes defined → allow all (type-based restriction handled by middleware)
        }

        return in_array($scope, $appKey->scopes, true);
    }

    /**
     * Check if a user is the owner of an app.
     */
    public function isAppOwner(User $user, App $app): bool
    {
        return $app->owner_id === $user->id;
    }

    /**
     * Check if a user is a super admin (global admin).
     */
    public function isSuperAdmin(User $user): bool
    {
        return (bool) ($user->is_super_admin ?? false);
    }

    /**
     * Get the role slug for a user on an app.
     */
    public function getUserRole(User $user, App $app): ?string
    {
        return $app->getUserRoleSlug($user);
    }

    /**
     * Check if a user belongs to an app (any role or owner).
     */
    public function userBelongsToApp(User $user, App $app): bool
    {
        if ($this->isSuperAdmin($user)) {
            return true;
        }

        return $app->userBelongsToApp($user);
    }

    /**
     * Filter record data based on field-level ACL.
     *
     * Removes hidden fields and marks readonly fields.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $acl
     * @return array{data: array<string, mixed>, readonly_fields: array<string>}
     */
    public function filterRecordFields(array $data, ?array $acl, User $user, App $app): array
    {
        if ($acl === null || $this->isAppOwner($user, $app) || $this->isSuperAdmin($user)) {
            return ['data' => $data, 'readonly_fields' => []];
        }

        $roleSlug = $this->getUserRole($user, $app);
        $userId = (string) $user->id;
        $filteredData = $data;
        $readonlyFields = [];

        // Remove hidden fields
        $hiddenFieldsByRole = $acl['field_access']['hidden_fields']['roles'][$roleSlug] ?? [];
        $hiddenFields = array_unique(array_merge(
            is_array($hiddenFieldsByRole) ? $hiddenFieldsByRole : [],
            $this->restrictedFields($acl['field_access']['hidden_fields'] ?? null, $userId),
        ));

        foreach ($hiddenFields as $field) {
            unset($filteredData[$field]);
        }

        // Identify readonly fields
        $readonlyByRole = $acl['field_access']['readonly_fields']['roles'][$roleSlug] ?? [];
        $readonlyFields = array_unique(array_merge(
            is_array($readonlyByRole) ? $readonlyByRole : [],
            $this->restrictedFields($acl['field_access']['readonly_fields'] ?? null, $userId),
        ));

        return [
            'data' => $filteredData,
            'readonly_fields' => $readonlyFields,
        ];
    }

    /**
     * Field names one dashboard user is restricted on by a `field_access` map.
     *
     * `dashboard_users` is the explicit key. A legacy `users` entry is ambiguous between
     * the two id spaces and still applies: unlike a grant, dropping a restriction would
     * expose a field that was being redacted. Mirrors Record::restrictedFieldsIn().
     *
     * $map is `mixed` for the same reason as Record's: `field_access` is validated only
     * as an array, so a scalar where a map belongs must yield nothing rather than throw.
     *
     * @return array<int, string>
     */
    protected function restrictedFields(mixed $map, string $userId): array
    {
        if (! is_array($map)) {
            return [];
        }

        $fields = [];

        foreach (['dashboard_users', 'users'] as $space) {
            if (isset($map[$space][$userId]) && is_array($map[$space][$userId])) {
                $fields = array_merge($fields, $map[$space][$userId]);
            }
        }

        return array_values(array_map(
            static fn (mixed $f): string => (string) $f,
            array_filter($fields, static fn (mixed $f): bool => is_string($f) || is_int($f) || is_float($f)),
        ));
    }
}
