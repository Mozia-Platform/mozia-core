<?php

namespace Modules\Records\app\Transformers;

use App\Models\User;
use App\Support\PrincipalDTO;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Apps\app\Models\App;

/**
 * @mixin \Modules\Records\app\Models\Record
 */
class RecordResource extends JsonResource
{
    /**
     * Resolved once: `aclIsVisibleTo()` is consulted for both `acl` and `created_by`,
     * and a bare-id route would otherwise mean an `App::find()` per record per field.
     */
    protected ?App $resolvedApp = null;

    protected bool $appResolved = false;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $principal = $request->attributes->get('principal') instanceof PrincipalDTO
            ? $request->attributes->get('principal')
            : null;
        $app = $this->resolveApp($request);

        // Filter hidden fields from data based on principal (API key, app user, or dashboard user)
        $data = $this->data ?? [];

        if ($app && $principal instanceof PrincipalDTO) {
            $data = $this->resource->getFilteredDataForPrincipal($principal, $app);
        } elseif ($app && $request->user() instanceof User) {
            // The dashboard's Inertia pages are `web` routes, and none of the middleware
            // that sets a principal runs there -- so without this the page rendered the
            // raw record, and `field_access.dashboard_users` was enforced on the API and
            // nowhere else. The field ACL names dashboard members explicitly; it has to
            // mean the same thing on the page that renders them.
            $data = $this->resource->getFilteredDataForUser($request->user(), $app);
        }

        return [
            'id' => $this->id,
            'app_id' => $this->app_id,
            'collection_id' => $this->collection_id,
            'data' => $data,
            'included' => $this->when(
                $this->resource->getAttribute('included_relations') !== null,
                $this->resource->getAttribute('included_relations'),
            ),
            // The ACL names other app users and the fields hidden from them, so it goes
            // only to principals that may act on it: the record's own creator, and the
            // server-side and dashboard principals that manage it.
            'acl' => $this->when($this->aclIsVisibleTo($principal, $request), fn () => $this->acl),
            // A client needs to know whether it owns the record, because only the creator
            // may change an ACL. The owner's app_users id is itself an identifier used
            // throughout acl.*.users, so report the answer rather than the id.
            'is_owner' => $this->when(
                $principal instanceof PrincipalDTO && $principal->isAppUser(),
                fn (): bool => $principal->appUserId !== null && $principal->appUserId === $this->created_by,
            ),
            'created_by' => $this->when($this->aclIsVisibleTo($principal, $request), fn () => $this->created_by),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }

    /**
     * `RecordPolicy::update` is the capability *and* the record's write ACL, which is the
     * right granularity: holding `records.update` across the app says nothing about an
     * owner-scoped record whose write side names only its creator. Asking the capability
     * alone disclosed those records' `field_access` maps to a member who cannot touch
     * them. Super admins pass through `Gate::before`.
     */
    protected function dashboardManagesAcl(Request $request): bool
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return false;
        }

        return $user->can('update', $this->resource);
    }

    /**
     * Resolve the route's App model; route binding may hand back a bare id.
     */
    protected function resolveApp(Request $request): ?App
    {
        if ($this->appResolved) {
            return $this->resolvedApp;
        }

        $this->appResolved = true;
        $app = $request->route('app');

        $this->resolvedApp = $app instanceof App
            ? $app
            : ($app ? App::find($app) : null);

        return $this->resolvedApp;
    }

    /**
     * The ACL and the owner id are management detail: only the record's own creator and
     * the server-side and dashboard principals see them. Another app user reading a
     * shared record gets `is_owner` instead; a public client key gets neither.
     */
    protected function aclIsVisibleTo(mixed $principal, Request $request): bool
    {
        if (! $principal instanceof PrincipalDTO) {
            // No principal means a dashboard `web` route. Membership was the whole
            // test here, so a role with no permissions at all read every
            // `field_access` map -- which names other principals and the fields
            // withheld from them -- plus the owning app user's id. Only a member who
            // may actually change an ACL sees it.
            return $this->dashboardManagesAcl($request);
        }

        if ($principal->isAppUser()) {
            return $principal->appUserId !== null && $principal->appUserId === $this->created_by;
        }

        // A dashboard member reaches the API with the same browser session they reach
        // the page with. Answering `true` here would have handed back, one URL away,
        // exactly the ACL the page withholds.
        if ($principal->isDashboardUser()) {
            return $this->dashboardManagesAcl($request);
        }

        // N1: a public key -- javascript_key, client_key, dotnet_key -- ships inside the
        // client, so it identifies an app, not a caller: anyone holding the bundle presents
        // it. It is not the creator and manages no ACL, yet it fell through to `true` here
        // and read the owner's app-user id and the ACL, whose grants and `field_access` map
        // name other app users and the fields withheld from them. Only master and secret
        // keys, which stay on a server, are administrative. isPublicKey() fails closed on a
        // key principal with no resolved AppKey.
        return ! $principal->isPublicKey();
    }
}
