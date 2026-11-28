<?php

namespace Modules\Collections\app\Transformers;

use App\Models\User;
use App\Support\PrincipalDTO;
use App\Support\Security\AppKeyCapabilityRegistry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Apps\app\Models\App;

/**
 * @mixin \Modules\Collections\app\Models\Collection
 */
class CollectionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $manages = $this->callerManagesCollections($request);

        return [
            'id' => $this->id,
            'app_id' => $this->app_id,
            'name' => $this->name,
            'schema' => $this->schemaWithoutOnDelete(),
            // The permission maps say which collections are server-only and exactly what
            // the open ones allow — a target list. They go only to callers who may
            // change them, which is a strictly narrower set than those who may view the
            // collection: viewing an app takes membership, changing its collections
            // takes `app.update`.
            'app_user_permissions' => $this->when($manages, fn () => $this->app_user_permissions),
            'public_key_permissions' => $this->when($manages, fn () => $this->public_key_permissions),
            'records_count' => $this->whenCounted('records'),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }

    /**
     * The stored schema minus any `on_delete` (A2, 1.1.2).
     *
     * Before 1.1.2 a relation could be stored with `on_delete` restrict, nullify or cascade
     * -- the Dashboard wrote `restrict` on every relation it created -- and none of them was
     * ever enforced. Writing one is now refused; a stored one is left untouched in the
     * database but not returned, so no response claims a delete behaviour Core does not
     * have, and a client that sends back the schema it read is not refused for it.
     *
     * @return array<string, mixed>|null
     */
    protected function schemaWithoutOnDelete(): ?array
    {
        $schema = $this->schema;

        if (! is_array($schema) || ! is_array($schema['fields'] ?? null)) {
            return $schema;
        }

        $schema['fields'] = array_map(function (mixed $field): mixed {
            if (is_array($field)) {
                unset($field['on_delete']);
            }

            return $field;
        }, $schema['fields']);

        return $schema;
    }

    /**
     * Whether the caller may change these permissions, and therefore may see them.
     *
     * Fails closed in every branch. The two that did not were the reason this is a
     * finding: a request with no principal attribute — which is every dashboard session,
     * since Sanctum sets none — and any non-key principal both returned true outright.
     * `AppPolicy::view` is satisfied by membership alone, so a read-only member of an
     * app could read back the whole map from the collections listing.
     */
    protected function callerManagesCollections(Request $request): bool
    {
        $principal = $request->attributes->get('principal');

        if (! $principal instanceof PrincipalDTO) {
            return $this->userManagesApp($request, $request->user());
        }

        if ($principal->isAppUser()) {
            return false;
        }

        if ($principal->isDashboardUser()) {
            $user = $request->user() instanceof User
                ? $request->user()
                : User::find($principal->dashboardUserId);

            return $this->userManagesApp($request, $user);
        }

        if (! $principal->isKey()) {
            return false;
        }

        // A key principal is answered here and must never fall through to
        // userManagesApp(): Gate::before short-circuits every policy for a key to the
        // route capability, so `can('update', $app)` would be answering "may this key
        // call GET collections.index" — true for a read-only public key, which is
        // exactly the disclosure this method exists to stop.
        return $principal->appKey !== null
            && app(AppKeyCapabilityRegistry::class)->allowsCapability($principal->appKey, 'collections.update');
    }

    /**
     * The same authorization that guards changing a collection, asked of a dashboard
     * user. Super admins pass through the Gate as they do everywhere else.
     */
    protected function userManagesApp(Request $request, mixed $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        $app = $this->appForCollection($request);

        return $app instanceof App && $user->can('update', $app);
    }

    /**
     * Prefer the route-bound app over the relation: the listing renders up to a hundred
     * collections, and lazy-loading `app` on each would be a query apiece.
     */
    protected function appForCollection(Request $request): ?App
    {
        $routeApp = $request->route('app');

        if ($routeApp instanceof App && (int) $routeApp->id === (int) $this->app_id) {
            return $routeApp;
        }

        return $this->resource->app;
    }
}
