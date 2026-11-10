<?php

namespace Modules\Records\app\Repositories;

use App\Support\Query\QueryCache;
use App\Support\Query\QueryDTO;
use App\Support\Query\RecordQueryBuilder;
use App\Support\Query\RecordReadScope;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

class RecordRepository
{
    public function __construct(
        protected RecordQueryBuilder $queryBuilder,
        protected QueryCache $queryCache,
    ) {}

    /**
     * Query records for a collection using the Parse-style query engine.
     * Results are cached and automatically invalidated on writes.
     *
     * @return array{items: \Illuminate\Database\Eloquent\Collection, total: int}
     */
    public function query(Collection $collection, QueryDTO $queryDTO, ?RecordReadScope $scope = null): array
    {
        return $this->queryCache->remember(
            $collection,
            $queryDTO,
            fn () => $this->queryBuilder->execute($collection, $queryDTO, $scope),
            $scope,
        );
    }

    /**
     * Create a new record.
     *
     * @param  array<string, mixed>  $data
     */
    /**
     * The insert itself.
     *
     * The record quota is enforced one layer up, in `RecordService::create()`, because
     * that is where the transaction is opened -- `QuotaServiceInterface::guardRecordCreation()`
     * has to run inside it. **Anything that reaches this method directly creates a
     * record with no ceiling.** Today `RecordService` is the only caller; a bulk import
     * or an admin tool that injects this repository would bypass the quota silently.
     */
    public function create(array $data): Record
    {
        return Record::query()->create($data);
    }

    /**
     * Find a record by ID scoped to a collection. Enforces app_id and collection_id isolation.
     */
    public function findForCollection(int $recordId, Collection $collection): ?Record
    {
        return Record::query()
            ->where('id', $recordId)
            ->where('collection_id', $collection->id)
            ->where('app_id', $collection->app_id)
            ->first();
    }

    /**
     * Update a record.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Record $record, array $data): Record
    {
        $record->update($data);

        return $record->fresh();
    }

    /**
     * Delete a record.
     */
    public function delete(Record $record): bool
    {
        return $record->delete();
    }
}
