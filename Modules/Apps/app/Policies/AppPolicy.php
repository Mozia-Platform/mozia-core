<?php

namespace Modules\Apps\app\Policies;

use App\Enums\Permission;
use App\Models\User;
use Modules\Apps\app\Models\App;

class AppPolicy
{
    /**
     * Determine if the user can view any apps.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * Determine if the user can view the app.
     */
    public function view(User $user, App $app): bool
    {
        return $app->userBelongsToApp($user);
    }

    /**
     * Determine if the user can create apps.
     */
    public function create(User $user): bool
    {
        return true;
    }

    /**
     * Determine if the user can update the app.
     */
    public function update(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::AppUpdate);
    }

    /**
     * Determine if the user can delete the app.
     */
    public function delete(User $user, App $app): bool
    {
        return $app->owner_id === $user->id;
    }

    /**
     * Determine if the user can manage members.
     */
    public function manageMembers(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::MembersManage);
    }

    /**
     * Determine if the user can manage roles.
     */
    public function manageRoles(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::RolesManage);
    }

    /**
     * Determine if the user can manage app keys.
     */
    public function manageKeys(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::KeysManage);
    }

    /**
     * Determine if the user can create, rotate or revoke a master key.
     *
     * A master key bypasses every record ACL and ignores scopes, so it is more than
     * `keys.manage`: a custom role holding only `keys.manage` would otherwise mint the
     * whole app. Allowed: the app owner, and a member whose membership resolves to the
     * system Admin role (`is_system` and slug `admin`, AppRole::isSystemAdmin) that
     * still holds `keys.manage`. Super admins pass in Gate::before. API keys are not
     * decided here (AppKeyCapabilityRegistry::issuanceDenial).
     */
    public function manageMasterKeys(User $user, App $app): bool
    {
        if ($app->owner_id === $user->id) {
            return true;
        }

        return $app->userHasPermission($user, Permission::KeysManage)
            && $app->userHasSystemAdminRole($user);
    }

    /**
     * Determine if the user can view sessions.
     */
    public function viewSessions(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::SessionsRead);
    }

    /**
     * Determine if the user can manage sessions (revoke).
     */
    public function manageSessions(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::SessionsRevoke);
    }

    /**
     * Determine if the user can view installations.
     */
    public function viewInstallations(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::InstallationsRead);
    }

    /**
     * Determine if the user can send push notifications (compose, cancel, retry). Provider
     * configuration is separate -- that is the administrative `update` ability.
     */
    public function sendPush(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::PushSend);
    }

    /**
     * Determine if the user can view push delivery history and status counts.
     */
    public function viewPush(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::PushRead);
    }

    /**
     * Determine if the user can manage webhook subscriptions: create, edit, enable/disable, rotate
     * the signing secret, delete, manually retry a delivery, and send a test delivery.
     */
    public function manageWebhooks(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::WebhooksManage);
    }

    /**
     * Determine if the user can view webhook subscriptions and their delivery history. Reading
     * never exposes the signing secret.
     */
    public function viewWebhooks(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::WebhooksRead);
    }

    /**
     * Determine if the user can manage lifecycle hooks: create, edit, activate/deactivate, rotate
     * the signing secret, delete, and send a synthetic test request. Reveals the signing secret once
     * at creation and rotation.
     */
    public function manageLifecycleHooks(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::LifecycleHooksManage);
    }

    public function viewFunctions(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::FunctionsRead);
    }

    public function manageFunctions(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::FunctionsManage);
    }

    public function invokeFunctions(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::FunctionsInvoke);
    }

    /**
     * Determine if the user can view lifecycle hooks and their execution history. Reading never
     * exposes the signing secret.
     */
    public function viewLifecycleHooks(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::LifecycleHooksRead);
    }

    /**
     * Determine if the user can manage installations (delete).
     */
    public function manageInstallations(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::InstallationsDelete);
    }

    /**
     * Determine if the user can read the app's end users.
     *
     * Its own capability, not a by-product of membership or of reading records: these
     * are the customer's users, and their names and addresses are personal data held on
     * someone else's behalf.
     */
    public function viewAppUsers(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::AppUsersRead);
    }

    /**
     * Determine if the user can read the app's analytics events.
     *
     * MZ-2026-008: the analytics export plugin returned the app's events to anyone the
     * app context admitted, and the module list, summary and Dashboard page admitted any
     * member. Membership alone is not enough to read analytics: the role must carry
     * `analytics.read`, which every system role (admin, editor, viewer) has.
     */
    public function viewAnalytics(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::AnalyticsRead);
    }

    /**
     * Determine if the user can record analytics events for the app.
     *
     * Membership used to be enough. A dashboard member is not a client of the app: an
     * event they post lands in the same table as the app's real events, and nothing
     * marks it as theirs. Writing needs `analytics.write`, the permission keys already
     * need for the same route. The owner and the admin role hold it; the editor and
     * viewer roles do not.
     */
    public function trackAnalytics(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::AnalyticsWrite);
    }

    /**
     * Determine if the user can read the app's records.
     *
     * Used by the DevTools record diagnostics, which return record data: `devtools.read`
     * on its own is not a grant to read records.
     */
    public function readRecords(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::RecordsRead);
    }

    public function readFiles(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::FilesRead);
    }

    public function uploadFiles(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::FilesUpload);
    }

    public function deleteFiles(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::FilesDelete);
    }

    public function manageCloudCode(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::CloudCodeManage);
    }

    public function viewPlugins(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::PluginRead);
    }

    public function managePlugins(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::PluginManage);
    }

    public function viewDevtools(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::DevtoolsRead);
    }

    public function replayDevtools(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::DevtoolsReplay);
    }
}
