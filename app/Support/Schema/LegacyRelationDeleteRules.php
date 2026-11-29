<?php

namespace App\Support\Schema;

use App\Exceptions\RelationDeleteRestrictedException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/**
 * Relation `on_delete` rules stored before 1.1.2, enforced fail-closed as restrict (A2).
 *
 * Up to 1.1.1 a relation field could be stored with `on_delete` restrict, nullify or
 * cascade -- the Dashboard wrote `restrict` on every relation it created -- and none was
 * enforced. 1.1.2 refuses new rules (CollectionSchemaValidator) but keeps the stored ones
 * visible and makes deletion honour them the only way it can without a cascade engine:
 * every stored rule, whatever its value, refuses the delete while a live record still
 * references the target. Nullify and cascade are never performed.
 *
 * What counts as a reference is what RecordRelationResolver reads as one: a field value,
 * or an element of an array value, that is numeric and names the target's id once cast
 * to an integer (5, "5", 5.0, "05"). The check reads scalars and arrays whatever the
 * field's `mode`, so a value left over from a mode change still protects its target:
 * over-inclusion only refuses a delete, never lets one through.
 *
 * Concurrency. A delete locks the target row FOR UPDATE before it looks for references;
 * a write that adds a reference through a ruled field locks the target rows FOR SHARE,
 * in id order, and re-checks that they are still live before it inserts or updates. The
 * two lock modes conflict, so one of them waits for the other to commit:
 * - the delete first: the writer's FOR SHARE re-reads the row after the delete commits,
 *   finds it soft-deleted, and the write is refused as a missing target;
 * - the writer first: the delete's FOR UPDATE waits, and its reference query (a new
 *   statement, so a new snapshot under READ COMMITTED) sees the committed reference.
 *
 * Relations to `app_users` are not covered: Core has no API that deletes an app user.
 */
class LegacyRelationDeleteRules
{
    /**
     * A string that PHP's is_numeric() accepts and that can cast to a positive integer:
     * optional surrounding whitespace and `+`, digits with an optional fraction (or a
     * fraction alone), an optional exponent. Exponents are capped at four significant
     * digits so the numeric cast that follows can never overflow; a larger one does not
     * name a valid record id under PHP's (int) cast either.
     */
    public const NUMERIC_STRING_PATTERN = '^\s*\+?([0-9]+(\.[0-9]*)?|\.[0-9]+)([eE][+-]?0*[0-9]{1,4})?\s*$';

    /**
     * The relation fields of $collection that carry a stored delete rule.
     *
     * Any non-null `on_delete` on a relation field counts, so an unexpected stored value
     * fails closed as restrict rather than being ignored.
     *
     * @return array<string, array{target: string, mode: string, rule: string}>
     */
    public function ruleFields(?Collection $collection): array
    {
        $fields = $collection?->schema['fields'] ?? null;

        if (! is_array($fields)) {
            return [];
        }

        $rules = [];

        foreach ($fields as $field) {
            if (! is_array($field) || ($field['type'] ?? null) !== 'relation' || ($field['on_delete'] ?? null) === null) {
                continue;
            }

            $name = $field['name'] ?? null;
            $target = $field['target_collection'] ?? null;

            if (! is_string($name) || $name === '' || ! is_string($target) || trim($target) === '') {
                continue;
            }

            $rule = $field['on_delete'];

            $rules[$name] = [
                'target' => trim($target),
                'mode' => is_string($field['mode'] ?? null) ? $field['mode'] : 'one',
                'rule' => is_string($rule) ? $rule : (string) json_encode($rule),
            ];
        }

        return $rules;
    }

    /**
     * Every stored rule in the app whose relation targets $target, ordered by collection.
     *
     * @return array<int, array{collection: Collection, field: string, rule: string}>
     */
    public function rulesTargeting(Collection $target): array
    {
        $rules = [];

        $collections = Collection::query()
            ->where('app_id', $target->app_id)
            ->orderBy('id')
            ->get(['id', 'app_id', 'name', 'schema']);

        foreach ($collections as $collection) {
            foreach ($this->ruleFields($collection) as $name => $field) {
                if ($field['target'] === $target->name) {
                    $rules[] = ['collection' => $collection, 'field' => $name, 'rule' => $field['rule']];
                }
            }
        }

        return $rules;
    }

    /**
     * Refuse to delete $record while a live record references it through a field with a
     * stored rule. Call inside the delete's transaction, before the delete.
     *
     * The record's own references to itself do not count: they go with it.
     *
     * @throws RelationDeleteRestrictedException
     */
    public function guardRecordDelete(Record $record, Collection $collection): void
    {
        $rules = $this->rulesTargeting($collection);

        if ($rules === []) {
            return;
        }

        $locked = Record::query()
            ->where('app_id', $collection->app_id)
            ->where('collection_id', $collection->id)
            ->whereKey($record->getKey())
            ->lockForUpdate()
            ->first(['id']);

        // Already deleted by someone else: there is nothing left to protect, and the
        // caller's delete behaves as it always has.
        if ($locked === null) {
            return;
        }

        foreach ($rules as $rule) {
            $referencing = Record::query()
                ->where('app_id', $collection->app_id)
                ->where('collection_id', $rule['collection']->id);

            if ((int) $rule['collection']->id === (int) $collection->id) {
                $referencing->whereKeyNot($record->getKey());
            }

            if ($this->referencesRecord($referencing, $rule['field'], (int) $record->getKey())) {
                throw RelationDeleteRestrictedException::forRecord($rule['collection']->name, $rule['field'], $rule['rule']);
            }
        }
    }

    /**
     * Refuse to delete $collection -- which takes all its records with it -- while a live
     * record in another collection references one of its live records through a field
     * with a stored rule. Rules inside $collection itself do not count: the referencing
     * records go too. Call inside the collection delete's transaction.
     *
     * The collection's live records are locked FOR UPDATE, in id order, before the check,
     * so no reference to one of them can be added while it runs.
     *
     * @throws RelationDeleteRestrictedException
     */
    public function guardCollectionDelete(Collection $collection): void
    {
        $rules = array_values(array_filter(
            $this->rulesTargeting($collection),
            fn (array $rule): bool => (int) $rule['collection']->id !== (int) $collection->id,
        ));

        if ($rules === []) {
            return;
        }

        $lock = Record::query()
            ->where('app_id', $collection->app_id)
            ->where('collection_id', $collection->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->select('id');

        // Counted in the database so a large collection's ids are never loaded into PHP.
        $lock->getConnection()->query()->fromSub($lock, 'locked')->count();

        foreach ($rules as $rule) {
            $referencing = Record::query()
                ->where('app_id', $collection->app_id)
                ->where('collection_id', $rule['collection']->id);

            if ($this->referencesAnyLiveRecordIn($referencing, $rule['field'], $collection)) {
                throw RelationDeleteRestrictedException::forCollection($rule['collection']->name, $rule['field'], $rule['rule']);
            }
        }
    }

    /**
     * Lock, FOR SHARE, the targets that $data names through fields of $collection with a
     * stored rule, and report the fields whose targets are no longer live. Call inside
     * the write's transaction, before the insert or update.
     *
     * Only fields present in $data are read, the way RecordSchemaValidator reads them
     * (`mode`, numeric ids > 0). $writing is the record being updated: it is locked FOR
     * UPDATE in the same id order as the targets, so two writers that point records at
     * each other take their locks in one order and cannot deadlock.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string> field => target collection name, for each field
     *                               naming a target that is gone
     */
    public function lockWriteTargets(Collection $collection, array $data, ?Record $writing = null): array
    {
        $wanted = [];

        foreach ($this->ruleFields($collection) as $name => $field) {
            if (! array_key_exists($name, $data) || $field['target'] === 'app_users') {
                continue;
            }

            $ids = self::writtenIds($data[$name], $field['mode']);

            if ($ids === []) {
                continue;
            }

            $targetId = Collection::query()
                ->where('app_id', $collection->app_id)
                ->where('name', $field['target'])
                ->value('id');

            // A target collection that does not exist was already refused by validation.
            if ($targetId === null) {
                continue;
            }

            $wanted[$name] = ['target' => $field['target'], 'collection_id' => (int) $targetId, 'ids' => $ids];
        }

        if ($wanted === []) {
            return [];
        }

        $ids = array_values(array_unique(array_merge(...array_column($wanted, 'ids'))));
        sort($ids);
        $collectionIds = array_values(array_unique(array_column($wanted, 'collection_id')));

        $share = fn (array $some): array => $some === [] ? [] : Record::query()
            ->where('app_id', $collection->app_id)
            ->whereIn('collection_id', $collectionIds)
            ->whereIn('id', $some)
            ->orderBy('id')
            ->sharedLock()
            ->get(['id', 'collection_id'])
            ->mapWithKeys(fn (Record $record): array => [(int) $record->id => (int) $record->collection_id])
            ->all();

        if ($writing === null) {
            $live = $share($ids);
        } else {
            $writingId = (int) $writing->getKey();
            $live = $share(array_values(array_filter($ids, fn (int $id): bool => $id < $writingId)));

            $self = Record::query()
                ->where('collection_id', $writing->collection_id)
                ->whereKey($writingId)
                ->lockForUpdate()
                ->first(['id', 'collection_id']);

            if ($self !== null) {
                $live[$writingId] = (int) $self->collection_id;
            }

            $live = array_replace($live, $share(array_values(array_filter($ids, fn (int $id): bool => $id > $writingId))));
        }

        $vanished = [];

        foreach ($wanted as $name => $field) {
            foreach ($field['ids'] as $id) {
                if (($live[$id] ?? null) !== $field['collection_id']) {
                    $vanished[$name] = $field['target'];

                    break;
                }
            }
        }

        return $vanished;
    }

    /**
     * The refusal for a target that vanished under the write, in RecordSchemaValidator's
     * words. Callers first re-run the validator, which answers exactly as it does for a
     * target that was missing all along (F6: one answer for missing and unreadable); this
     * is the fail-closed fallback should it unexpectedly pass.
     *
     * @param  array<string, string>  $vanished
     */
    public static function missingTargets(array $vanished): ValidationException
    {
        $errors = [];

        foreach ($vanished as $name => $target) {
            $errors["data.{$name}"][] = "The {$name} relation references missing records in {$target}.";
        }

        return ValidationException::withMessages($errors);
    }

    /**
     * Whether any record in $referencing names $id in $field.
     *
     * @param  Builder<Record>  $referencing
     */
    protected function referencesRecord(Builder $referencing, string $field, int $id): bool
    {
        if ($referencing->getConnection()->getDriverName() === 'pgsql') {
            return $referencing
                ->whereRaw(
                    'EXISTS (SELECT 1 '.$this->referencedIdsSql($referencing).' WHERE ids.n = CAST(? AS numeric))',
                    self::bindingsFor($field, [$id]),
                )
                ->exists();
        }

        foreach ($referencing->select(['id', 'data'])->lazyById(500) as $candidate) {
            if (in_array($id, self::referencedIds($candidate->data[$field] ?? null), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether any record in $referencing names, in $field, a live record of $target.
     *
     * @param  Builder<Record>  $referencing
     */
    protected function referencesAnyLiveRecordIn(Builder $referencing, string $field, Collection $target): bool
    {
        if ($referencing->getConnection()->getDriverName() === 'pgsql') {
            // ids.n is numeric and may exceed bigint; the CASE keeps the cast from ever
            // seeing a value out of range (PostgreSQL does not order AND operands).
            return $referencing
                ->whereRaw(
                    'EXISTS (SELECT 1 '.$this->referencedIdsSql($referencing).' WHERE EXISTS ('
                    .'SELECT 1 FROM records AS t WHERE t.app_id = ? AND t.collection_id = ? AND t.deleted_at IS NULL '
                    .'AND t.id = CASE WHEN ids.n >= 1 AND ids.n <= 9223372036854775807 THEN CAST(ids.n AS bigint) END))',
                    self::bindingsFor($field, [$target->app_id, $target->id]),
                )
                ->exists();
        }

        foreach ($referencing->select(['id', 'data'])->lazyById(500) as $candidate) {
            $ids = self::referencedIds($candidate->data[$field] ?? null);

            if ($ids !== [] && Record::query()
                ->where('app_id', $target->app_id)
                ->where('collection_id', $target->id)
                ->whereIn('id', $ids)
                ->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * FROM clause yielding one row per id that the referencing record's field names, as
     * `ids.n` (numeric, NULL for a value that names none). A scalar is read as a
     * one-element array, so both shapes are read whatever the field's `mode`.
     *
     * Bindings, in order: the field name three times, then NUMERIC_STRING_PATTERN
     * (see bindingsFor()).
     *
     * @param  Builder<Record>  $referencing
     */
    protected function referencedIdsSql(Builder $referencing): string
    {
        $value = $referencing->getQuery()->getGrammar()->wrap($referencing->qualifyColumn('data')).' -> CAST(? AS text)';

        return "FROM jsonb_array_elements(CASE WHEN jsonb_typeof({$value}) = 'array' THEN {$value} ELSE jsonb_build_array({$value}) END) AS rel(e) "
            .'CROSS JOIN LATERAL (SELECT CASE jsonb_typeof(rel.e) '
            ."WHEN 'number' THEN trunc(CAST(rel.e #>> '{}' AS numeric)) "
            ."WHEN 'string' THEN CASE WHEN (rel.e #>> '{}') ~ CAST(? AS text) THEN trunc(CAST(rel.e #>> '{}' AS numeric)) END "
            .'END AS n) AS ids';
    }

    /**
     * The bindings referencedIdsSql() needs, followed by $more.
     *
     * @param  array<int, mixed>  $more
     * @return array<int, mixed>
     */
    protected static function bindingsFor(string $field, array $more): array
    {
        return [$field, $field, $field, self::NUMERIC_STRING_PATTERN, ...$more];
    }

    /**
     * Ids a write names in a field, read as RecordSchemaValidator reads them.
     *
     * @return array<int, int>
     */
    protected static function writtenIds(mixed $value, string $mode): array
    {
        $values = $mode === 'many' ? (is_array($value) ? $value : []) : [$value];
        $ids = [];

        foreach ($values as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                $ids[(int) $id] = (int) $id;
            }
        }

        return array_values($ids);
    }

    /**
     * Ids a stored value names, scalar or list, whatever the field's mode (the PHP twin
     * of referencedIdsSql(), for engines other than PostgreSQL).
     *
     * @return array<int, int>
     */
    protected static function referencedIds(mixed $value): array
    {
        $values = is_array($value) ? (array_is_list($value) ? $value : []) : [$value];
        $ids = [];

        foreach ($values as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                $ids[(int) $id] = (int) $id;
            }
        }

        return array_values($ids);
    }
}
