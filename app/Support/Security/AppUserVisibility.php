<?php

namespace App\Support\Security;

use App\Enums\Permission;
use App\Models\User;
use App\Support\PrincipalDTO;
use Illuminate\Http\Request;
use Modules\Apps\app\Models\App;

/**
 * May this dashboard viewer see an app's end users?
 *
 * The single answer to that question, because it is asked from a page controller, three
 * API resources and a relation picker, and four copies of a permission check is three
 * chances for one of them to drift.
 *
 * App users are the *customer's* users: real people whose names and email addresses sit
 * in someone else's tenant. Membership of the app does not imply a reason to read them,
 * and neither does `records.read` — which is what RISK-20 was: a role with no
 * permissions at all received the whole roster, addresses included. The grant is
 * explicit and default-deny; no built-in role except admin holds it.
 */
class AppUserVisibility
{
    public static function mayRead(?User $user, ?App $app): bool
    {
        if (! $user instanceof User || ! $app instanceof App) {
            return false;
        }

        // Gate::before covers policies; this is consulted outside them too.
        if ($user->isSuperAdmin()) {
            return true;
        }

        // `userHasPermission()` admits the app owner before consulting a role.
        return $app->userHasPermission($user, Permission::AppUsersRead);
    }

    /**
     * The same question for a resource that only has the request to work from.
     *
     * Key principals are decided here too, and must be decided the same way
     * `RecordRelationResolver::normalizeAppUser()` decides them, or the same key gets
     * two different answers depending on which route it asked. The key middleware never
     * calls `Auth::setUser()`, so `$request->user()` is null for every key -- reading
     * only that would have silently dropped `app_user.email` from the installations and
     * sessions APIs for the master key and every secret key, which is an SDK contract
     * change nobody asked for.
     *
     * A secret or master key is server-side and administrative. A public client key
     * (`javascript_key`, `client_key`, `dotnet_key`) ships inside an application and is
     * not, which is the FIX-02B.1 rule.
     */
    public static function mayReadForRequest(Request $request): bool
    {
        $principal = $request->attributes->get('principal');

        if ($principal instanceof PrincipalDTO && $principal->isKey()) {
            return ! $principal->isPublicKey();
        }

        return self::mayRead($request->user(), self::resolveApp($request));
    }

    /**
     * `{app}` is route-model-bound on these routes, but it can also arrive as a slug
     * (the key middleware resolves apps by slug). `App::find('some-slug')` is an integer
     * comparison, so look up only what can be an id and let anything else resolve to
     * nothing -- which denies.
     */
    protected static function resolveApp(Request $request): ?App
    {
        $app = $request->route('app');

        if ($app instanceof App) {
            return $app;
        }

        if (is_int($app) || (is_string($app) && ctype_digit($app))) {
            return App::find((int) $app);
        }

        return null;
    }
}
