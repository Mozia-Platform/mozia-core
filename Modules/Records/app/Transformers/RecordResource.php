<?php

namespace Modules\Records\app\Transformers;

use App\Models\User;
use App\Support\PrincipalDTO;
use App\Support\Records\RecordJsonShape;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use JsonSerializable;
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
            // Filtered first, then shielded: the wrapper only fixes how the redacted map
            // is encoded, never which fields it holds. Stage 2 G1: always a JSON object,
            // also when what is left has keys 0..n-1 or nothing at all.
            'data' => is_array($data) ? RecordJsonShape::object($data) : $data,
            // G2: an object keyed by relation field name, whatever the names; each
            // included entry's `data` is an object (G1).
            'included' => $this->when(
                $this->resource->getAttribute('included_relations') !== null,
                fn () => $this->includedAsObject(),
            ),
            // The ACL names other app users and the fields hidden from them, so it goes
            // only to principals that may act on it: the record's own creator, and the
            // server-side and dashboard principals that manage it.
            'acl' => $this->when($this->aclIsVisibleTo($principal, $request), fn () => $this->aclAsStored()),
            // A client needs to know whether it owns the record, because only the creator
            // may change an ACL. The owner's app_users id is itself an identifier used
            // throughout acl.*.users, so report the answer rather than the id.
            'is_owner' => $this->when(
                $principal instanceof PrincipalDTO && $principal->isAppUser(),
                fn (): bool => $principal->appUserId !== null && $principal->appUserId === $this->created_by,
            ),
            'created_by' => $this->when($this->aclIsVisibleTo($principal, $request), fn () => $this->created_by),
            // ADR 0001 §4 — the server-assigned, reader-visible author, only when the collection's
            // access_policy opts in. This is the identity readers should trust (F2): a client-written
            // identity field such as `sender_id` is not authoritative.
            'author' => $this->when($this->exposesAuthor(), fn () => $this->authorPayload()),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }

    /** ADR 0001 §4.1 — whether this record's collection exposes a server author. */
    protected function exposesAuthor(): bool
    {
        $collection = \Modules\Collections\app\Models\Collection::find($this->collection_id);

        return $collection !== null && $collection->accessPolicy()->authorExposed();
    }

    /**
     * {id, name} of the record's author (created_by), or null for key/dashboard-written records
     * and records whose author account was deleted. (A batched per-response name lookup is the
     * documented performance follow-up; correctness is per-row here.)
     *
     * @return array{id: int|null, name: string|null}|null
     */
    protected function authorPayload(): ?array
    {
        if ($this->created_by === null) {
            return null;
        }

        $author = \Modules\Apps\app\Models\AppUser::find($this->created_by);

        return ['id' => $this->created_by, 'name' => $author?->name];
    }

    protected function includedAsObject(): mixed
    {
        $included = $this->resource->getAttribute('included_relations');

        return is_array($included) ? RecordJsonShape::included($included) : $included;
    }

    /**
     * The ACL exactly as the `array` cast stored it, out of reach of the resource filter.
     *
     * The `field_access` maps are keyed by principal id -- `{"<app user id>": ["salary"]}`
     * -- so every principal allowed to see the ACL (the creator, the server keys, a
     * managing dashboard member) received `[["salary"]]`: the id naming whom the field is
     * withheld from was gone. Written back as read, each restriction would land on a list
     * position instead of the user it named. See asStored().
     */
    protected function aclAsStored(): mixed
    {
        return $this->asStored($this->acl);
    }

    /**
     * A stored JSON value, handed to the encoder exactly as the `array` cast decoded it.
     *
     * resolve() runs ConditionallyLoadsAttributes::filter() over the whole payload: it
     * recurses into every nested array and passes any array whose keys are all numeric
     * through array_values(), and an AnonymousResourceCollection repeats that over each
     * item. Record `data` is the caller's own JSON, so a map keyed by ids or years --
     * `{"10": "a", "20": "b"}`, at the top level or nested -- reached REST clients as
     * `["a", "b"]`, the keys gone, while realtime delivered the same record intact. The
     * filter only descends into arrays, so the value goes to the JSON encoder as an object
     * that serialises to the stored array, and json_encode() emits the keys exactly as it
     * did on the write. Lists stay lists and an empty array stays `[]`, as before.
     */
    protected function asStored(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        return new class($value) implements JsonSerializable
        {
            /**
             * @param  array<array-key, mixed>  $value
             */
            public function __construct(private readonly array $value) {}

            /**
             * @return array<array-key, mixed>
             */
            public function jsonSerialize(): array
            {
                return $this->value;
            }
        };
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
