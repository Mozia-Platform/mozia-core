<?php

namespace App\Enums;

/**
 * All available fine-grained permissions in Mozia.
 *
 * Permissions are stored as a JSON map on app_roles.permissions:
 * {"collections.read": true, "records.create": true, ...}
 */
enum Permission: string
{
    // App management
    case AppUpdate = 'app.update';
    case AppDelete = 'app.delete';

    // Member management
    case MembersManage = 'members.manage';

    // Role management
    case RolesManage = 'roles.manage';

    // Collections
    case CollectionsCreate = 'collections.create';
    case CollectionsRead = 'collections.read';
    case CollectionsUpdate = 'collections.update';
    case CollectionsDelete = 'collections.delete';

    // Records
    case RecordsCreate = 'records.create';
    case RecordsRead = 'records.read';
    case RecordsUpdate = 'records.update';
    case RecordsDelete = 'records.delete';

    // App users (the customer's own end users -- personal data)
    case AppUsersRead = 'app_users.read';

    // Files
    case FilesUpload = 'files.upload';
    case FilesRead = 'files.read';
    case FilesDelete = 'files.delete';

    // Analytics
    case AnalyticsRead = 'analytics.read';
    case AnalyticsWrite = 'analytics.write';

    // API Keys
    case ApikeysManage = 'apikeys.manage';

    // App Keys (Parse-style)
    case KeysManage = 'keys.manage';

    // Sessions
    case SessionsRead = 'sessions.read';
    case SessionsRevoke = 'sessions.revoke';

    // Installations
    case InstallationsRead = 'installations.read';
    case InstallationsWrite = 'installations.write';
    case InstallationsDelete = 'installations.delete';

    // Push notifications (Core 1.3.0). Separate from provider configuration (which is an
    // administrative action gated by app.update): these govern sending and reading push history
    // from the Dashboard, so a role can be given one without the keys to the app.
    case PushSend = 'push.send';   // compose/send + cancel + retry own sends
    case PushRead = 'push.read';   // view delivery history and status counts

    // Webhooks (Core 1.4.0). Manage governs subscription CRUD, enable/disable, secret rotation,
    // manual retry and test deliveries; read governs listing subscriptions and delivery history.
    // These are Dashboard role permissions, distinct from the webhooks.manage/webhooks.read API
    // key capabilities a server key carries.
    case WebhooksManage = 'webhooks.manage';
    case WebhooksRead = 'webhooks.read';

    // Lifecycle hooks (Core 1.5.0). Manage governs hook CRUD, activate/deactivate, secret rotation
    // and test deliveries; read governs listing hooks and their execution history. These are Dashboard
    // role permissions, distinct from the lifecycle_hooks.manage/lifecycle_hooks.read API key
    // capabilities a server key carries.
    case LifecycleHooksManage = 'lifecycle_hooks.manage';
    case LifecycleHooksRead = 'lifecycle_hooks.read';

    // Cloud Code definitions (execution remains disabled)
    case CloudCodeManage = 'cloud-code.manage';

    // OSS Functions Runtime (Core 1.6.0). Manage governs function CRUD, revision deploy/activate and
    // secrets; read governs listing functions and invocation history; invoke governs running a
    // function from a Dashboard session. Distinct from the functions.* API-key capabilities.
    case FunctionsManage = 'functions.manage';
    case FunctionsRead = 'functions.read';
    case FunctionsInvoke = 'functions.invoke';

    // Plugins
    case PluginRead = 'plugin.read';
    case PluginManage = 'plugin.manage';

    // DevTools
    case DevtoolsRead = 'devtools.read';
    case DevtoolsReplay = 'devtools.replay';

    /**
     * Get all permissions as an associative array with true values (admin-level).
     *
     * @return array<string, bool>
     */
    public static function all(): array
    {
        $permissions = [];

        foreach (self::cases() as $case) {
            $permissions[$case->value] = true;
        }

        return $permissions;
    }

    /**
     * Get the default permissions for a system admin role.
     *
     * @return array<string, bool>
     */
    public static function adminDefaults(): array
    {
        return self::all();
    }

    /**
     * Get the default permissions for a system editor role.
     *
     * @return array<string, bool>
     */
    public static function editorDefaults(): array
    {
        return [
            self::CollectionsCreate->value => true,
            self::CollectionsRead->value => true,
            self::CollectionsUpdate->value => true,
            self::RecordsCreate->value => true,
            self::RecordsRead->value => true,
            self::RecordsUpdate->value => true,
            self::RecordsDelete->value => true,
            self::FilesUpload->value => true,
            self::FilesRead->value => true,
            self::AnalyticsRead->value => true,
            self::PushSend->value => true,
            self::PushRead->value => true,
            self::WebhooksManage->value => true,
            self::WebhooksRead->value => true,
            self::LifecycleHooksManage->value => true,
            self::LifecycleHooksRead->value => true,
            self::FunctionsManage->value => true,
            self::FunctionsRead->value => true,
            self::FunctionsInvoke->value => true,
        ];
    }

    /**
     * Get the default permissions for a system viewer role.
     *
     * @return array<string, bool>
     */
    public static function viewerDefaults(): array
    {
        return [
            self::CollectionsRead->value => true,
            self::RecordsRead->value => true,
            self::FilesRead->value => true,
            self::AnalyticsRead->value => true,
            self::PushRead->value => true,
            self::WebhooksRead->value => true,
            self::LifecycleHooksRead->value => true,
            self::FunctionsRead->value => true,
        ];
    }

    /**
     * Get all permission values as a flat array.
     *
     * @return array<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Get permissions grouped by category for UI display.
     *
     * @return array<string, array<string, string>>
     */
    public static function grouped(): array
    {
        return [
            'App' => [
                self::AppUpdate->value => 'Update app settings',
                self::AppDelete->value => 'Delete the app',
            ],
            'Members' => [
                self::MembersManage->value => 'Manage app members and their roles',
            ],
            'Roles' => [
                self::RolesManage->value => 'Create, edit, and delete custom roles',
            ],
            'Collections' => [
                self::CollectionsCreate->value => 'Create new collections',
                self::CollectionsRead->value => 'View collections',
                self::CollectionsUpdate->value => 'Edit collection settings and schema',
                self::CollectionsDelete->value => 'Delete collections',
            ],
            'Records' => [
                self::RecordsCreate->value => 'Create new records',
                self::RecordsRead->value => 'Read records',
                self::RecordsUpdate->value => 'Update records',
                self::RecordsDelete->value => 'Delete records',
            ],
            'App Users' => [
                self::AppUsersRead->value => 'View end-user accounts and their email addresses',
            ],
            'Files' => [
                self::FilesUpload->value => 'Upload files',
                self::FilesRead->value => 'Download / view files',
                self::FilesDelete->value => 'Delete files',
            ],
            'Analytics' => [
                self::AnalyticsRead->value => 'View analytics data',
                self::AnalyticsWrite->value => 'Track analytics events',
            ],
            'API Keys' => [
                self::ApikeysManage->value => 'Generate and revoke API keys',
            ],
            'App Keys' => [
                self::KeysManage->value => 'Generate, revoke, and view app keys',
            ],
            'Sessions' => [
                self::SessionsRead->value => 'View active sessions',
                self::SessionsRevoke->value => 'Revoke sessions',
            ],
            'Installations' => [
                self::InstallationsRead->value => 'View SDK installations',
                self::InstallationsWrite->value => 'Register SDK installations',
                self::InstallationsDelete->value => 'Remove installations',
            ],
            'Push notifications' => [
                self::PushSend->value => 'Send, cancel, and retry push notifications',
                self::PushRead->value => 'View push delivery history',
            ],
            'Webhooks' => [
                self::WebhooksManage->value => 'Create, edit, enable, rotate secrets, and retry webhooks',
                self::WebhooksRead->value => 'View webhook subscriptions and delivery history',
            ],
            'Lifecycle hooks' => [
                self::LifecycleHooksManage->value => 'Create, edit, activate, rotate secrets, and test lifecycle hooks',
                self::LifecycleHooksRead->value => 'View lifecycle hooks and execution history',
            ],
            'Functions' => [
                self::FunctionsManage->value => 'Create, edit, deploy revisions, activate, and manage secrets for functions',
                self::FunctionsRead->value => 'View functions and invocation history',
                self::FunctionsInvoke->value => 'Invoke functions from the Dashboard',
            ],
            'Cloud Code' => [
                self::CloudCodeManage->value => 'Manage stored Cloud Function and hook definitions',
            ],
            'Plugins' => [
                self::PluginRead->value => 'View installed plugin configuration metadata',
                self::PluginManage->value => 'Install, configure, and remove plugins',
            ],
            'DevTools' => [
                self::DevtoolsRead->value => 'View sanitized developer diagnostics',
                self::DevtoolsReplay->value => 'Prepare sanitized request replay data',
            ],
        ];
    }
}
