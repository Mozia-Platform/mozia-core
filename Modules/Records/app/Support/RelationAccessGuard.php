<?php

namespace Modules\Records\app\Support;

use App\Support\PrincipalDTO;
use App\Support\Schema\RecordSchemaValidator;
use Illuminate\Validation\ValidationException;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Services\RecordAuthorizationService;

/**
 * F6: a relation target an app user cannot read answers exactly like a missing one.
 *
 * RecordSchemaValidator checks that a relation's target ids exist and nothing more, so an
 * app user could ask about any record id: 422 "references missing records in X" when it
 * does not exist, 201 when it does -- readable or not. That is an existence oracle, and
 * it let an outsider attach a record to a parent they cannot see (F3).
 *
 * For an app-user principal, a target the caller could not GET (the target collection's
 * app-user `read` gate, then the record ACL -- RecordAuthorizationService::canRead) is
 * reported as missing. The answer is not rebuilt here: the unreadable ids are swapped for
 * an id that cannot exist and the schema validator is asked about that payload, so the
 * status, the error keys, their order, the other fields' errors and the message text are
 * exactly what the same request with a deleted target gets -- whatever the validator says
 * now or later.
 *
 * R4 (SEC-ORACLE-03): relations to `app_users` had the same oracle -- 201 for an existing
 * app user, 422 "references missing app users" for a missing one -- and there is no
 * "readable app user" to test against. For an app-user principal the rule is instead who
 * the caller may name: themselves, the app users the record's own ACL grants (`read` or
 * `write`, `app_users`), and ids already stored in the record's `app_users` relations
 * when the caller can read that record (nameableAppUserIds()). Those ids are accepted
 * without an existence check, as ACL grants always were. Every other id is refused the
 * F6 way -- swapped for an id that cannot exist -- whether it exists or not. Nothing an
 * app user sends can make the answer depend on another app user's existence.
 *
 * Keys and dashboard principals are untouched: they reference any existing record or app
 * user, and a missing one is refused (docs/operations/IDENTIFIER_DISCLOSURE.md).
 * `mozia.records.relation_require_readable = false` restores the existence-only check,
 * and with it both oracles and the F3 attach-to-an-unreadable-parent path: a
 * compatibility override that reopens the vulnerability, global by design. Per-relation
 * policies are Core 1.2.0 (ADR 0001).
 */
class RelationAccessGuard
{
    /**
     * Stands in for an unreadable target. records.id is a bigint sequence, which cannot
     * reach this value in practice; if it ever did, failClosed() still refuses.
     */
    public const UNREACHABLE_ID = PHP_INT_MAX;

    public function __construct(
        protected RecordSchemaValidator $schemaValidator,
        protected RecordAuthorizationService $recordAuthorization,
    ) {}

    /**
     * Run before RecordService::create(), which validates the same payload first thing.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, int>  $nameableAppUserIds  from nameableAppUserIds()
     *
     * @throws ValidationException
     */
    public function guardCreate(array $data, App $app, Collection $collection, ?PrincipalDTO $principal, array $nameableAppUserIds = []): void
    {
        $unreadable = $this->unreadableTargets($data, $app, $collection, $principal, $nameableAppUserIds);

        if ($unreadable === []) {
            return;
        }

        $this->schemaValidator->validateForCreate($this->withMissingTargets($data, $unreadable), $collection, $nameableAppUserIds);

        $this->failClosed($unreadable);
    }

    /**
     * Run before RecordService::update(), which validates the same payload first thing.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, int>  $nameableAppUserIds  from nameableAppUserIds()
     *
     * @throws ValidationException
     */
    public function guardUpdate(array $data, App $app, Collection $collection, ?PrincipalDTO $principal, array $nameableAppUserIds = []): void
    {
        $unreadable = $this->unreadableTargets($data, $app, $collection, $principal, $nameableAppUserIds);

        if ($unreadable === []) {
            return;
        }

        $this->schemaValidator->validateForUpdate($this->withMissingTargets($data, $unreadable), $collection, $nameableAppUserIds);

        $this->failClosed($unreadable);
    }

    public static function enabled(): bool
    {
        return config('mozia.records.relation_require_readable', true) !== false;
    }

    /**
     * Whether a write by this principal has its relation targets checked for readability.
     */
    public function appliesTo(?PrincipalDTO $principal): bool
    {
        return self::enabled() && $principal !== null && $principal->isAppUser();
    }

    /**
     * Refuse a write whose relation targets were found unreadable or gone once locked
     * inside its transaction (A.6, RelationWriteLocks), with the answer guardCreate() and
     * guardUpdate() give: the unreadable ids are swapped for one that cannot exist and the
     * validator answers for that payload, so the response is byte-identical to the same
     * request naming a missing target. Fields in $vanished are left as sent; the validator
     * finds them missing on its own. Should it pass all the same, the write is refused in
     * its words.
     *
     * $nameableAppUserIds are the R4 ids the write may name, as RelationWriteLocks holds
     * them on the locked row, and the validator gets them exactly as guardCreate() and
     * guardUpdate() pass them: without them it would look up a nameable app user that
     * does not exist and add a "missing app users" error the same request answered
     * outside the race does not carry -- an answer that depends on whether that app user
     * exists.
     *
     * @param  array<string, mixed>  $data  the request's data, as the validator first saw it
     * @param  array<string, array{target: string, ids: array<int, int>}>  $unreadable
     * @param  array<string, string>  $vanished  field => target collection name
     * @param  array<int, int>  $nameableAppUserIds  from nameableAppUserIds()
     *
     * @throws ValidationException
     */
    public function refuseAsMissing(array $data, Collection $collection, array $unreadable, array $vanished, bool $update, array $nameableAppUserIds = []): never
    {
        $payload = $this->withMissingTargets($data, $unreadable);

        if ($update) {
            $this->schemaValidator->validateForUpdate($payload, $collection, $nameableAppUserIds);
        } else {
            $this->schemaValidator->validateForCreate($payload, $collection, $nameableAppUserIds);
        }

        foreach ($vanished as $name => $target) {
            $unreadable[$name] ??= ['target' => $target, 'ids' => []];
        }

        $this->failClosed($unreadable);
    }

    /**
     * R4: the app-user ids this app user may name in a relation to `app_users`, accepted
     * without an existence check. Empty for keys, dashboard principals and with the guard
     * off, which means "check every id" to the schema validator. For an app user it always
     * holds at least the caller.
     *
     * - the caller
     * - app users the record's ACL grants under `read.app_users` or `write.app_users`:
     *   $acl is the ACL the record will carry after the write (the one sent, or on an
     *   update that sends none, the stored one). The ACL accepts any id without an
     *   existence check, so a relation to a grantee reveals nothing the ACL does not.
     * - on an update, ids already stored in the record's `app_users` relation fields, when
     *   the caller may read the record: re-sending a whole record keeps working, and they
     *   learn nothing they could not GET.
     *
     * @param  array<string, mixed>|null  $acl
     * @return array<int, int>
     */
    public function nameableAppUserIds(App $app, Collection $collection, ?PrincipalDTO $principal, ?array $acl, ?Record $record = null): array
    {
        if (! self::enabled() || $principal === null || ! $principal->isAppUser() || $principal->appUserId === null) {
            return [];
        }

        $ids = [$principal->appUserId];

        foreach (['read', 'write'] as $side) {
            $granted = is_array($acl) && is_array($acl[$side] ?? null) ? ($acl[$side]['app_users'] ?? null) : null;

            if (is_array($granted)) {
                $ids = array_merge($ids, array_filter($granted, static fn (mixed $id): bool => is_int($id) && $id > 0));
            }
        }

        if ($record !== null && $this->recordAuthorization->canRead($principal, $app, $collection, $record)) {
            foreach ($collection->schema['fields'] ?? [] as $field) {
                if (! is_array($field) || ($field['type'] ?? null) !== 'relation'
                    || ($field['target_collection'] ?? null) !== 'app_users' || ! isset($field['name'])) {
                    continue;
                }

                $ids = array_merge($ids, $this->relationIds($record->data[(string) $field['name']] ?? null, $field['mode'] ?? 'one'));
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * The ids $data names in each relation field to `app_users`, read as the validator
     * reads them. RelationWriteLocks checks them against nameableAppUserIds() on the row
     * it locked (A.6).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, array<int, int>> field => ids
     */
    public function appUserRelationIds(array $data, Collection $collection): array
    {
        $named = [];

        foreach ($collection->schema['fields'] ?? [] as $field) {
            if (! is_array($field) || ($field['type'] ?? null) !== 'relation'
                || ($field['target_collection'] ?? null) !== 'app_users' || ! isset($field['name'])
                || ! array_key_exists((string) $field['name'], $data)) {
                continue;
            }

            $ids = $this->relationIds($data[(string) $field['name']], $field['mode'] ?? 'one');

            if ($ids !== []) {
                $named[(string) $field['name']] = $ids;
            }
        }

        return $named;
    }

    /**
     * Relation fields in $data whose value names a record that exists in the target
     * collection but that this app user may not read, or (R4) an app user they may not
     * name -- whether or not that app user exists. The app-user check is a list lookup,
     * not a query, so it costs the same for an existing and a missing id.
     *
     * Ids are read the way RecordSchemaValidator reads them (`mode`, numeric and > 0), so
     * a value it refuses on type or shape is left for it to refuse.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, int>  $nameableAppUserIds
     * @return array<string, array{target: string, ids: array<int, int>}>
     */
    protected function unreadableTargets(array $data, App $app, Collection $collection, ?PrincipalDTO $principal, array $nameableAppUserIds = []): array
    {
        if (! self::enabled() || $principal === null || ! $principal->isAppUser()) {
            return [];
        }

        $unreadable = [];

        foreach ($collection->schema['fields'] ?? [] as $field) {
            if (! is_array($field) || ($field['type'] ?? null) !== 'relation' || ! isset($field['name'])) {
                continue;
            }

            $name = (string) $field['name'];
            $targetName = $field['target_collection'] ?? null;

            if (! array_key_exists($name, $data) || ! is_string($targetName) || $targetName === '') {
                continue;
            }

            $ids = $this->relationIds($data[$name], $field['mode'] ?? 'one');

            if ($ids === []) {
                continue;
            }

            if ($targetName === 'app_users') {
                // nameableAppUserIds() always holds the caller, so an empty list means it
                // was not computed for this request: leave the ids to the validator, as
                // before R4.
                if ($nameableAppUserIds === []) {
                    continue;
                }

                $unnamed = array_values(array_diff($ids, $nameableAppUserIds));

                if ($unnamed !== []) {
                    $unreadable[$name] = ['target' => $targetName, 'ids' => $unnamed];
                }

                continue;
            }

            $target = Collection::query()
                ->where('app_id', $collection->app_id)
                ->where('name', $targetName)
                ->first();

            if (! $target) {
                continue;
            }

            $hidden = Record::query()
                ->where('app_id', $collection->app_id)
                ->where('collection_id', $target->id)
                ->whereIn('id', $ids)
                ->get()
                ->reject(fn (Record $record): bool => $this->recordAuthorization->canRead($principal, $app, $target, $record))
                ->map(fn (Record $record): int => (int) $record->id)
                ->values()
                ->all();

            if ($hidden !== []) {
                $unreadable[$name] = ['target' => $targetName, 'ids' => $hidden];
            }
        }

        return $unreadable;
    }

    /**
     * @return array<int, int>
     */
    protected function relationIds(mixed $value, string $mode): array
    {
        $values = $mode === 'many' ? (is_array($value) ? $value : []) : [$value];

        return collect($values)
            ->filter(fn (mixed $id): bool => is_numeric($id) && (int) $id > 0)
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * The payload with every unreadable id replaced by one that cannot exist. Values keep
     * their shape, and the replacement is a valid id, so every other check in the
     * validator takes the path it takes for the original payload.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, array{target: string, ids: array<int, int>}>  $unreadable
     * @return array<string, mixed>
     */
    protected function withMissingTargets(array $data, array $unreadable): array
    {
        $swap = fn (mixed $id, array $hidden): mixed => is_numeric($id) && in_array((int) $id, $hidden, true)
            ? self::UNREACHABLE_ID
            : $id;

        foreach ($unreadable as $name => ['ids' => $hidden]) {
            $data[$name] = is_array($data[$name])
                ? array_map(fn (mixed $id): mixed => $swap($id, $hidden), $data[$name])
                : $swap($data[$name], $hidden);
        }

        return $data;
    }

    /**
     * The validator accepted a payload naming an id that should not exist. Refuse anyway,
     * in its words.
     *
     * @param  array<string, array{target: string, ids: array<int, int>}>  $unreadable
     *
     * @throws ValidationException
     */
    protected function failClosed(array $unreadable): never
    {
        $errors = [];

        foreach ($unreadable as $name => ['target' => $target]) {
            $errors["data.{$name}"][] = $target === 'app_users'
                ? "The {$name} relation references missing app users."
                : "The {$name} relation references missing records in {$target}.";
        }

        throw ValidationException::withMessages($errors);
    }
}
