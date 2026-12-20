<?php

namespace App\Support\Schema;

use App\Support\PrincipalDTO;
use App\Support\Security\AppUserVisibility;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Services\RecordAuthorizationService;

class RecordRelationResolver
{
    /**
     * @param  array<int, string>  $includes
     * @return array<int, array<string, mixed>>
     */
    public function resolveForRecords(
        Collection $collection,
        EloquentCollection $records,
        array $includes,
        ?\App\Models\User $user,
        App $app,
        ?PrincipalDTO $principal = null,
    ): array {
        if ($records->isEmpty() || $includes === []) {
            return [];
        }

        $relationFields = collect($collection->schema['fields'] ?? [])
            ->filter(fn (mixed $field): bool => is_array($field) && ($field['type'] ?? null) === 'relation')
            ->keyBy(fn (array $field): string => (string) $field['name']);

        $requestedFields = collect($includes)
            ->map(fn (string $include): string => trim($include))
            // Not filter(): a relation field may be named "0", which is falsy.
            ->filter(fn (string $include): bool => $include !== '' && $relationFields->has($include));

        if ($requestedFields->isEmpty()) {
            return [];
        }

        $resolved = [];

        foreach ($requestedFields as $fieldName) {
            /** @var array{name: string, target_collection?: string, mode?: string} $field */
            $field = $relationFields->get($fieldName);
            $mode = $field['mode'] ?? 'one';
            $recordIds = $this->extractRelationIds($records, $fieldName, $mode);

            if ($recordIds === []) {
                continue;
            }

            if (($field['target_collection'] ?? null) === 'app_users') {
                // R4: an app user or a public key is told who an app user is only when it
                // is the caller. Any other id comes back as withheldAppUser(), whether or
                // not it exists, and is not looked up at all, so neither the body nor the
                // query reveals another app user's name, signup time or existence.
                $withheld = $this->appUserIdentityWithheld($user, $principal);
                $self = $principal?->isAppUser() ? $principal->appUserId : null;
                $lookup = $withheld
                    ? array_values(array_filter($recordIds, fn (int $id): bool => $id === $self))
                    : $recordIds;

                $relatedAppUsers = $lookup === []
                    ? new EloquentCollection
                    : AppUser::query()
                        ->where('app_id', $app->id)
                        ->whereIn('id', $lookup)
                        ->get()
                        ->keyBy('id');

                $present = fn (int $relationId): ?array => match (true) {
                    $withheld && $relationId !== $self => $this->withheldAppUser($relationId, $app),
                    $relatedAppUsers->has($relationId) => $this->normalizeAppUser($relatedAppUsers->get($relationId), $user, $principal, $app),
                    default => null,
                };

                foreach ($records as $record) {
                    if ($this->fieldHiddenFor($record, $fieldName, $app, $user, $principal)) {
                        continue;
                    }

                    $rawValue = $record->data[$fieldName] ?? null;

                    if ($mode === 'many') {
                        $relationIds = collect(is_array($rawValue) ? $rawValue : [])
                            ->map(fn (mixed $value): int => (int) $value)
                            ->filter(fn (int $value): bool => $value > 0)
                            ->values();

                        $resolved[$record->id][$fieldName] = $relationIds
                            ->map($present)
                            ->filter()
                            ->values()
                            ->all();

                        continue;
                    }

                    $relationId = is_numeric($rawValue) ? (int) $rawValue : null;
                    $resolved[$record->id][$fieldName] = $relationId !== null && $relationId > 0
                        ? $present($relationId)
                        : null;
                }

                continue;
            }

            $targetCollection = Collection::query()
                ->where('app_id', $app->id)
                ->where('name', $field['target_collection'])
                ->first();

            if (! $targetCollection) {
                continue;
            }

            // The collection gate applies to relation includes too: without it, an
            // `?include=` naming a field that points at a server-only collection would
            // pull its records in through the back door.
            if ($principal?->isAppUser() && ! $targetCollection->appUserCan('read')) {
                continue;
            }

            if ($principal?->isKey() && ! app(RecordAuthorizationService::class)
                ->keyMayReadCollection($principal, $app, $targetCollection)) {
                continue;
            }

            $relatedRecords = Record::query()
                ->where('app_id', $app->id)
                ->where('collection_id', $targetCollection->id)
                ->whereIn('id', $recordIds)
                ->get()
                ->filter(fn (Record $record): bool => $this->canReadRecord($record, $user, $app, $principal))
                ->keyBy('id');

            foreach ($records as $record) {
                if ($this->fieldHiddenFor($record, $fieldName, $app, $user, $principal)) {
                    continue;
                }

                $rawValue = $record->data[$fieldName] ?? null;

                if ($mode === 'many') {
                    $relationIds = collect(is_array($rawValue) ? $rawValue : [])
                        ->map(fn (mixed $value): int => (int) $value)
                        ->filter(fn (int $value): bool => $value > 0)
                        ->values();

                    $resolved[$record->id][$fieldName] = $relationIds
                        ->map(fn (int $relationId): ?array => $relatedRecords->has($relationId)
                            ? $this->normalizeRecord($relatedRecords->get($relationId), $app, $user, $principal)
                            : null)
                        ->filter()
                        ->values()
                        ->all();

                    continue;
                }

                $relationId = is_numeric($rawValue) ? (int) $rawValue : null;
                $resolved[$record->id][$fieldName] = $relationId !== null && $relatedRecords->has($relationId)
                    ? $this->normalizeRecord($relatedRecords->get($relationId), $app, $user, $principal)
                    : null;
            }
        }

        return $resolved;
    }

    /**
     * @param  EloquentCollection<int, Record>  $records
     * @return array<int, int>
     */
    protected function extractRelationIds(EloquentCollection $records, string $fieldName, string $mode): array
    {
        if ($mode === 'many') {
            return $records
                ->flatMap(function (Record $record) use ($fieldName): array {
                    $value = $record->data[$fieldName] ?? [];

                    return is_array($value) ? $value : [];
                })
                ->filter(fn (mixed $value): bool => is_numeric($value) && (int) $value > 0)
                ->map(fn (mixed $value): int => (int) $value)
                ->unique()
                ->values()
                ->all();
        }

        return $records
            ->map(fn (Record $record): mixed => $record->data[$fieldName] ?? null)
            ->filter(fn (mixed $value): bool => is_numeric($value) && (int) $value > 0)
            ->map(fn (mixed $value): int => (int) $value)
            ->unique()
            ->values()
            ->all();
    }

    protected function canReadRecord(
        Record $record,
        ?\App\Models\User $user,
        App $app,
        ?PrincipalDTO $principal,
    ): bool {
        if ($user !== null) {
            return $record->canUserRead($user, $app);
        }

        if ($principal !== null) {
            if ($principal->isMasterKey) {
                return true;
            }

            if ($principal->isAppUser() || $principal->isPublicKey()) {
                // ADR 0001 — an included child of an INHERITING collection is judged by its parent's
                // CURRENT ACL (read(P,R) AND narrowing), not its own ACL; otherwise a removed member
                // reaches a child again through ?include=. §F8 — a public key is gated by the parent
                // here too (anonymous → the mandatory parent term denies a non-public-parent child). A
                // malformed policy fails closed.
                $collection = \Modules\Collections\app\Models\Collection::find($record->collection_id);
                if ($collection !== null) {
                    $policy = $collection->accessPolicy();
                    if ($policy->isDeny()) {
                        return false;
                    }
                    if ($policy->hasParent()) {
                        return app(\App\Support\Access\RecordAccess::class)
                            ->canRead($record, $collection, $principal, $app, new \App\Support\Access\ParentAccessCache);
                    }
                }

                // Non-inheriting: an app user reads by the record's own ACL; a public key falls through
                // to the key path below (unrestricted-only), its existing behaviour.
                if ($principal->isAppUser()) {
                    return $record->canPrincipalRead($principal, $app);
                }
            }

            if ($principal->isDashboardUser()) {
                $dashboardUser = \App\Models\User::find($principal->dashboardUserId);

                return $dashboardUser ? $record->canUserRead($dashboardUser, $app) : false;
            }

            if ($principal->isKey()) {
                $acl = $record->acl;

                return empty($acl) || ! isset($acl['read']);
            }
        }

        $acl = $record->acl;

        return empty($acl) || ! isset($acl['read']);
    }

    /**
     * Is this relation field redacted from the caller on this record?
     *
     * A hidden relation field must not come back under `included` either. The field ACL
     * removes `author` from `data`; resolving it anyway would hand back the same value
     * -- and the related record's body with it -- under a different key.
     */
    protected function fieldHiddenFor(
        Record $record,
        string $fieldName,
        App $app,
        ?\App\Models\User $user,
        ?PrincipalDTO $principal,
    ): bool {
        $hidden = match (true) {
            $principal instanceof PrincipalDTO => $record->getHiddenFieldsForPrincipal($principal, $app),
            $user !== null => $record->getHiddenFieldsForUser($user, $app),
            default => [],
        };

        return in_array($fieldName, $hidden, true);
    }

    /**
     * @return array<string, mixed>
     */
    protected function normalizeRecord(
        Record $record,
        App $app,
        ?\App\Models\User $user,
        ?PrincipalDTO $principal,
    ): array {
        // An included record is a record. Reaching it through `?include=` must not
        // return fields its own field ACL redacts on a direct read -- canReadRecord()
        // above decides whether the row may be seen at all, not which of its fields.
        $data = match (true) {
            $principal instanceof PrincipalDTO => $record->getFilteredDataForPrincipal($principal, $app),
            $user !== null => $record->getFilteredDataForUser($user, $app),
            default => $record->data,
        };

        return [
            'id' => $record->id,
            'app_id' => $record->app_id,
            'collection_id' => $record->collection_id,
            'data' => $data,
            'created_at' => $record->created_at?->toISOString(),
            'updated_at' => $record->updated_at?->toISOString(),
        ];
    }

    /**
     * R4: whether this caller is shown only the id of an included app user other than
     * themselves. App users and public keys (javascript_key, client_key, dotnet_key, which
     * ship inside the client) are; dashboard viewers and secret or master keys are not --
     * what they see is decided in normalizeAppUser(), unchanged.
     *
     * Before R4 every caller got the display name and signup time of any app user a
     * stored relation named, and an app user could store a relation to any existing id:
     * together a roster harvest. Names are no longer shared between app users through
     * Core; an app that wants them shown publishes them itself, for example in a
     * `profiles` collection each user writes their own entry in.
     */
    protected function appUserIdentityWithheld(?\App\Models\User $user, ?PrincipalDTO $principal): bool
    {
        if ($user !== null) {
            return false;
        }

        if (! $principal instanceof PrincipalDTO) {
            return true;
        }

        if ($principal->isAppUser()) {
            return true;
        }

        if ($principal->isKey()) {
            return $principal->isPublicKey();
        }

        return ! $principal->isDashboardUser();
    }

    /**
     * What a withheld caller gets for an app user: the id the relation already holds, and
     * nothing else. The shape is the shape of normalizeAppUser(), so a client that reads
     * `id` keeps working. It is the same for an id with no app user behind it.
     *
     * @return array<string, mixed>
     */
    protected function withheldAppUser(int $appUserId, App $app): array
    {
        return [
            'id' => $appUserId,
            'app_id' => $app->id,
            'data' => new \stdClass,
            'created_at' => null,
            'updated_at' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function normalizeAppUser(
        AppUser $appUser,
        ?\App\Models\User $user,
        ?PrincipalDTO $principal,
        App $app,
    ): array {
        // An app user is not a record and carries no ACL, so there is nothing to
        // consult per row -- the decision has to be made by principal. One app user
        // resolving a relation to another gets the display name the relation exists to
        // show, and not their contact details or verification state.
        //
        // isKey() is true for javascript_key / client_key / dotnet_key, which ship
        // inside the client -- the very keys FIX-02B.1 exists to contain. Only a secret
        // or master key is administrative here.
        //
        // A dashboard viewer used to qualify on the grounds that they "already read
        // these elsewhere". AUTH-04 removed elsewhere, and left this as the way around
        // it: `?include=` on a relation to app_users would have handed the address to a
        // member holding only `records.read`. They now need the same explicit grant the
        // roster page requires.
        $dashboardViewer = $user ?? ($principal instanceof PrincipalDTO && $principal->isDashboardUser()
            ? \App\Models\User::find($principal->dashboardUserId)
            : null);

        $administrative = $dashboardViewer !== null
            ? AppUserVisibility::mayRead($dashboardViewer, $app)
            : ($principal instanceof PrincipalDTO && $principal->isKey() && ! $principal->isPublicKey());

        $data = ['name' => $appUser->name];

        if ($administrative) {
            $data['email'] = $appUser->email;
            $data['email_verified_at'] = $appUser->email_verified_at?->toISOString();
        }

        return [
            'id' => $appUser->id,
            'app_id' => $appUser->app_id,
            'data' => $data,
            'created_at' => $appUser->created_at?->toISOString(),
            'updated_at' => $appUser->updated_at?->toISOString(),
        ];
    }
}
