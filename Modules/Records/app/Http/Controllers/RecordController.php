<?php

namespace Modules\Records\app\Http\Controllers;

use App\Http\Traits\ApiResponse;
use App\Support\PrincipalDTO;
use App\Support\Query\RecordQueryParser;
use App\Support\Query\RecordReadScope;
use App\Support\Security\FieldVisibility;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Controller;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Http\Requests\StoreRecordRequest;
use Modules\Records\app\Http\Requests\UpdateRecordRequest;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Services\RecordAuthorizationService;
use Modules\Records\app\Services\RecordService;
use Modules\Records\app\Support\RecordWriteAuthorizer;
use Modules\Records\app\Support\RelationAccessGuard;
use Modules\Records\app\Transformers\RecordResource;
use Modules\Records\app\Transformers\RecordWriteReceiptResource;

class RecordController extends Controller
{
    use ApiResponse;
    use AuthorizesRequests;

    public function __construct(
        protected RecordService $recordService,
        protected RecordQueryParser $queryParser,
        protected RecordAuthorizationService $recordAuthorization,
        protected FieldVisibility $fieldVisibility,
        protected RecordWriteAuthorizer $writeAuthorizer,
        protected RelationAccessGuard $relationGuard,
    ) {}

    /**
     * Refuse a query that reads a field redacted from this caller.
     *
     * @throws AuthorizationException
     */
    protected function rejectHiddenFieldQuery(
        Request $request,
        App $app,
        Collection $collection,
        \App\Support\Query\QueryDTO $queryDTO,
    ): void {
        $referenced = $queryDTO->referencedDataFields();

        if ($referenced === []) {
            return;
        }

        $principal = $request->attributes->get('principal') instanceof PrincipalDTO
            ? $request->attributes->get('principal')
            : null;

        $hidden = $this->fieldVisibility->hiddenInCollection(
            $collection->id,
            $request->user(),
            $principal,
            $app,
        );

        $offending = $this->fieldVisibility->firstHiddenFieldIn($referenced, $hidden);

        if ($offending === null) {
            return;
        }

        // 422, not 403: the field exists and the caller may read the collection -- what
        // is refused is querying by it. Naming the field tells the caller nothing they
        // did not already know (they asked for it, and the body comes back redacted),
        // and without it an SDK consumer cannot tell which term to drop. No value and
        // no record id appears.
        abort(422, "Cannot filter or order by '{$offending}': it is not readable for you.");
    }

    protected function principal(): PrincipalDTO
    {
        $principal = request()->attributes->get('principal');
        abort_unless($principal instanceof PrincipalDTO, 401);

        return $principal;
    }

    /**
     * The record policies are typed on the dashboard User, so the Gate denies every
     * app-user principal — it has no User to pass. Route those through
     * RecordAuthorizationService and leave key and dashboard principals on the policies.
     *
     * $denialStatus is 404 on routes that name a record: a 403 there confirms an id the
     * listing route deliberately hides, which is the same reason the file routes answer
     * 404. Returns the app-user principal, or null for key and dashboard principals.
     *
     * @throws AuthorizationException
     */
    protected function authorizeRecordAction(
        callable $appUserCheck,
        string $ability,
        mixed $arguments,
        int $denialStatus = 403,
    ): ?PrincipalDTO {
        $principal = $this->principal();

        if ($principal->isAppUser()) {
            if (! $appUserCheck($principal)) {
                abort($denialStatus);
            }

            return $principal;
        }

        $this->authorize($ability, $arguments);

        return null;
    }

    /**
     * List records for a collection.
     *
     * GET /api/apps/{app}/collections/{collection}/records
     * Query: ?where={"price":{"$gt":100}}&order=-createdAt&limit=20&skip=10
     * Legacy: ?filter[field]=value&sort=created_at:desc&limit=20&offset=0
     */
    public function index(Request $request, App $app, Collection $collection): JsonResponse
    {
        // `view` on the App resolves to AppPolicy::view, which is bare membership -- so a
        // dashboard role holding no permissions listed every ACL-readable record here,
        // ACL map included, while `show` (which passes a Record) refused the same person.
        // The browser session reaches this route through Sanctum's web guard, so gating
        // only the Inertia page would have left the identical payload one URL away.
        $this->authorizeRecordAction(
            fn (PrincipalDTO $principal): bool => $this->recordAuthorization->canList($principal, $app, $collection),
            'viewAny',
            [Record::class, $app],
            404,
        );

        // Gate::before authorizes a key by route capability alone, so a public key would
        // otherwise list any collection in the app, server-only ones included.
        $viewer = $this->principal();

        if ($viewer->isKey()) {
            abort_unless($this->recordAuthorization->keyMayReadCollection($viewer, $app, $collection), 404);
        }

        $queryDTO = $this->queryParser->fromRequest($request);

        // A query is answered against raw `data` before anything is serialised, so
        // filtering or ordering on a field the caller cannot see turns the result set
        // -- its membership, its total and its cursor -- into a readout of that field.
        // Refusing the query is the only answer that leaks nothing: dropping the rows
        // would skew totals and still signal which records matched.
        $this->rejectHiddenFieldQuery($request, $app, $collection, $queryDTO);

        $principal = $request->attributes->get('principal') instanceof PrincipalDTO
            ? $request->attributes->get('principal')
            : null;

        // REL-03: the record ACL goes into the query, before the count, the window and the
        // cursor. filterByAcl stays as defence in depth over rows already authorized.
        $result = $this->recordService->query(
            $collection,
            $queryDTO,
            RecordReadScope::resolve($request->user(), $app, $principal, $collection),
        );
        $result = $this->recordService->filterByAcl($result, $request->user(), $app, $principal, $collection);
        $includes = $this->parseIncludes($request);
        $result['items'] = $this->recordService->attachIncludedRelations(
            $result['items'],
            $collection,
            $includes,
            $request->user(),
            $app,
            $principal,
        );

        $cursorMeta = [];
        if ($queryDTO->usesKeyset()) {
            $cursorMeta = [
                'next_cursor' => $result['next_cursor'] ?? null,
                'prev_cursor' => $result['prev_cursor'] ?? null,
            ];
        }

        return $this->paginatedResponse(
            RecordResource::collection($result['items']),
            $result['total'] ?? null,
            $queryDTO->limit,
            $queryDTO->skip,
            $cursorMeta,
        );
    }

    /**
     * Create a new record.
     *
     * POST /api/apps/{app}/collections/{collection}/records
     */
    public function store(StoreRecordRequest $request, App $app, Collection $collection): JsonResponse
    {
        $appUser = $this->writeAuthorizer->authorizeCreate($app, $collection);
        $input = $request->validated();

        // F6: a relation to a record this app user cannot read is refused as missing.
        // R4: so is a relation to an app user they may not name, existing or not.
        $nameable = $this->relationGuard->nameableAppUserIds($app, $collection, $appUser, $input['acl'] ?? null);
        $this->relationGuard->guardCreate($input['data'], $app, $collection, $appUser, $nameable);

        // 5.7: the same decision runs again inside the write's transaction, on the
        // collection as locked there, so a `create` gate closed in between refuses the
        // write exactly as it refuses it here.
        $record = $this->recordService->create(
            $app,
            $collection,
            $input,
            principal: $appUser,
            nameableAppUserIds: $nameable,
            authorize: fn (Collection $locked): ?PrincipalDTO => $this->writeAuthorizer->authorizeCreate($app, $locked),
        );

        return $this->createdResponse($this->writeResponseResource($app, $collection, $record));
    }

    /**
     * Show a single record.
     *
     * GET /api/apps/{app}/collections/{collection}/records/{record}
     */
    public function show(App $app, Collection $collection, Record $record): JsonResponse
    {
        $this->authorizeRecordAction(
            fn (PrincipalDTO $principal): bool => $this->recordAuthorization->canRead($principal, $app, $collection, $record),
            'view',
            $record,
            404,
        );

        $principal = $this->principal();

        // Gate::before authorizes a key principal by route capability alone, so without
        // this the public key shipped in a client could read any single record by id,
        // including the owner-scoped ones, while the listing route correctly hid them.
        if ($principal->isKey()) {
            abort_unless($this->recordAuthorization->canKeyRead($principal, $app, $collection, $record), 404);
        }

        $records = $this->recordService->attachIncludedRelations(
            new EloquentCollection([$record]),
            $collection,
            $this->parseIncludes(request()),
            request()->user(),
            $app,
            $principal,
        );

        return $this->resourceResponse(new RecordResource($records->first()));
    }

    /**
     * Update a record.
     *
     * PUT /api/apps/{app}/collections/{collection}/records/{record}
     */
    public function update(UpdateRecordRequest $request, App $app, Collection $collection, Record $record): JsonResponse
    {
        // UpdateRecordRequest::authorize() already asked this, before the body was
        // validated (F6). Asked again here for the principal it returns, and so that this
        // action never depends on which request class resolved it.
        $input = $request->validated();
        $appUser = $this->authorizeUpdateWrite($app, $collection, $record, $input);

        // F6: a relation to a record this app user cannot read is refused as missing.
        // R4: so is a relation to an app user they may not name, existing or not. The ACL
        // that counts is the one the record will carry after this write.
        $nameable = $this->relationGuard->nameableAppUserIds(
            $app,
            $collection,
            $appUser,
            array_key_exists('acl', $input) ? $input['acl'] : $record->acl,
            $record,
        );

        if (isset($input['data']) && is_array($input['data'])) {
            $this->relationGuard->guardUpdate($input['data'], $app, $collection, $appUser, $nameable);
        }

        // 5.7: the same decision runs again inside the write's transaction, on the record
        // locked FOR UPDATE (and its collection, for an app user), so a write grant or an
        // `update` gate revoked in between refuses the write exactly as it refuses it here.
        $record = $this->recordService->update(
            $record,
            $input,
            $request->user(),
            $app,
            $collection,
            principal: $appUser,
            nameableAppUserIds: $nameable,
            authorize: fn (Collection $locked, ?Record $current): ?PrincipalDTO => $this->authorizeUpdateWrite($app, $locked, $current ?? $record, $input),
        );

        return $this->resourceResponse($this->writeResponseResource($app, $collection, $record));
    }

    /**
     * Whether the caller may make this update: the record write decision, then, for an app
     * user sending an ACL, the creator-only ACL rule. Asked before the write and again,
     * on the locked rows, inside it (5.7), so both answer the same way.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws AuthorizationException
     */
    protected function authorizeUpdateWrite(App $app, Collection $collection, Record $record, array $input): ?PrincipalDTO
    {
        $appUser = $this->writeAuthorizer->authorizeUpdate($app, $collection, $record);

        if ($appUser && array_key_exists('acl', $input)
            && ! $this->recordAuthorization->canChangeAcl($appUser, $app, $collection, $record)) {
            throw new AuthorizationException('Only the record owner can change its ACL.');
        }

        return $appUser;
    }

    /**
     * Delete a record.
     *
     * DELETE /api/apps/{app}/collections/{collection}/records/{record}
     */
    public function destroy(App $app, Collection $collection, Record $record): JsonResponse
    {
        $appUser = $this->writeAuthorizer->authorizeDelete($app, $collection, $record);

        // 5.7: asked again inside the delete's transaction, on the record locked FOR UPDATE
        // (and its collection, for an app user).
        $this->recordService->delete(
            $record,
            principal: $appUser,
            authorize: fn (Collection $locked, ?Record $current): ?PrincipalDTO => $this->writeAuthorizer->authorizeDelete($app, $locked, $current ?? $record),
        );

        // Carries no record content, so there is nothing for A3 to withhold here.
        return $this->deletedResponse('Record deleted successfully.');
    }

    /**
     * A3: the body of a successful create or update.
     *
     * Write permission does not imply read permission, so the record a write produced is
     * returned only to a principal that may GET it -- the same decision show() makes, on
     * the record as it now stands -- and then exactly as show() renders it, through
     * RecordResource with its N1 metadata and field_access/N4 redaction. Anyone else gets
     * a receipt with no data, ACL or owner. The write itself is unaffected: it has already
     * been authorized and committed by the time this runs.
     */
    protected function writeResponseResource(App $app, Collection $collection, Record $record): JsonResource
    {
        return $this->recordAuthorization->mayReadWrittenRecord($this->principal(), $app, $collection, $record)
            ? new RecordResource($record)
            : new RecordWriteReceiptResource($record);
    }

    /**
     * @return array<int, string>
     */
    protected function parseIncludes(Request $request): array
    {
        $include = $request->query('include');

        if (! is_string($include) || trim($include) === '') {
            return [];
        }

        return collect(explode(',', $include))
            ->map(fn (string $field): string => trim($field))
            // Not filter(): a relation field may be named "0", which is falsy.
            ->filter(fn (string $field): bool => $field !== '')
            ->unique()
            ->values()
            ->all();
    }
}
