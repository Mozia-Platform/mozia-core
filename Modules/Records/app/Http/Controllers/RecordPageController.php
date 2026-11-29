<?php

namespace Modules\Records\app\Http\Controllers;

use App\Models\User;
use App\Support\Query\RecordReadScope;
use App\Support\Security\AppUserVisibility;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Collection as SupportCollection;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppUser;
use Modules\Apps\app\Transformers\AppResource;
use Modules\Collections\app\Models\Collection;
use Modules\Collections\app\Transformers\CollectionResource;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Services\RecordService;
use Modules\Records\app\Transformers\RecordResource;

class RecordPageController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected RecordService $recordService,
    ) {}

    /**
     * Display records for a collection (Inertia page).
     */
    public function index(Request $request, App $app, Collection $collection): InertiaResponse
    {
        $this->authorize('viewAny', [Record::class, $app]);

        // REL-03: authorized in the query, so the 25 rows are 25 readable rows, not 25 rows
        // thinned afterwards.
        $result = $this->recordService->listForCollection(
            $collection,
            limit: 25,
            scope: RecordReadScope::resolve($request->user(), $app),
        );
        $result = $this->recordService->filterByAcl($result, $request->user(), $app);

        return Inertia::render('apps/collections/records/index', [
            'app' => new AppResource($app),
            'collection' => new CollectionResource($collection),
            'records' => RecordResource::collection($result['items']),
            'relationFieldOptions' => $this->buildRelationFieldOptions($app, $collection, $request->user()),
        ]);
    }

    /**
     * @return array<string, array{target_collection: string, mode: string, options: array<int, array{id: int, label: string}>}>
     */
    protected function buildRelationFieldOptions(App $app, Collection $collection, User $user): array
    {
        $relationFields = collect($collection->schema['fields'] ?? [])
            ->filter(fn (mixed $field): bool => is_array($field) && ($field['type'] ?? null) === 'relation')
            ->values();

        $options = [];

        foreach ($relationFields as $field) {
            $fieldName = (string) ($field['name'] ?? '');
            $targetCollection = (string) ($field['target_collection'] ?? '');

            if ($fieldName === '' || $targetCollection === '') {
                continue;
            }

            $options[$fieldName] = [
                'target_collection' => $targetCollection,
                'mode' => (string) ($field['mode'] ?? 'one'),
                'options' => $targetCollection === 'app_users'
                    ? $this->appUserOptions($app, $user)
                    : $this->collectionRecordOptions($app, $targetCollection, $user),
            ];
        }

        return $options;
    }

    /**
     * @return array<int, array{id: int, label: string}>
     */
    protected function appUserOptions(App $app, User $user): array
    {
        // DATA-02 removed the email from the label. A name is personal data as well, and
        // `records.read` is not a reason to read the customer's address book -- so an
        // operator without `app_users.read` picks by id and sees no one named.
        // The id is what the control submits either way, so the picker still works.
        $mayName = AppUserVisibility::mayRead($user, $app);

        return AppUser::query()
            ->where('app_id', $app->id)
            ->select(['id', 'name'])
            ->orderBy('name')
            ->limit(100)
            ->get()
            ->map(function (AppUser $appUser) use ($mayName): array {
                $name = trim((string) $appUser->name);

                return [
                    'id' => $appUser->id,
                    'label' => $mayName && $name !== ''
                        ? "{$name} (#{$appUser->id})"
                        : "App user #{$appUser->id}",
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array<int, array{id: int, label: string}>
     */
    protected function collectionRecordOptions(App $app, string $targetCollectionName, User $user): array
    {
        $targetCollection = Collection::query()
            ->where('app_id', $app->id)
            ->where('name', $targetCollectionName)
            ->first();

        if (! $targetCollection) {
            return [];
        }

        // A picker is a read of the target collection. It was neither ACL-checked nor
        // field-filtered, so the label -- built from name/title/email/slug -- published
        // records the viewer cannot open, and redacted fields of ones they can.
        //
        // The read ACL is part of the query (RecordReadScope, as on the records page), so
        // the 100 options are the 100 newest READABLE records. Up to 1.1 the 100 newest
        // records were fetched and the unreadable ones dropped in PHP, which left the
        // picker short -- or empty -- whenever newer records were hidden from the viewer.
        $query = Record::query()
            ->where('app_id', $app->id)
            ->where('collection_id', $targetCollection->id);

        RecordReadScope::resolve($user, $app)->apply($query);

        return $query
            ->latest('id')
            ->limit(100)
            ->get()
            // Defence in depth over the returned rows only (contract rule 2): the query
            // already admitted exactly these, so this drops nothing unless the two disagree.
            ->filter(fn (Record $record): bool => $record->canUserRead($user, $app))
            ->map(fn (Record $record): array => [
                'id' => $record->id,
                'label' => $this->recordOptionLabel(
                    $targetCollectionName,
                    $record->id,
                    collect($record->getFilteredDataForUser($user, $app)),
                ),
            ])
            ->values()
            ->all();
    }

    protected function recordOptionLabel(string $collectionName, int $recordId, SupportCollection $data): string
    {
        $primaryValue = $data->get('name')
            ?? $data->get('title')
            ?? $data->get('email')
            ?? $data->get('slug');

        if (is_scalar($primaryValue) && $primaryValue !== '') {
            return "{$primaryValue} (#{$recordId})";
        }

        return "{$collectionName} #{$recordId}";
    }
}
