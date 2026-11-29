<?php

namespace App\Support\Database\Dialect\Contracts;

use App\Support\Database\Dialect\SqlFragment;

/**
 * The A2 reference check (LegacyRelationDeleteRules): does the current row's relation
 * field name a record, read as RecordRelationResolver reads it?
 *
 * $data is the qualified, wrapped `data` column of the referencing row. A value counts
 * when it is a JSON number, or a numeric string (LegacyRelationDeleteRules::
 * NUMERIC_STRING_PATTERN), naming the id once truncated to an integer; a list counts
 * through its elements. Over-inclusion only refuses a delete; under-inclusion is a defect.
 */
interface RelationReferenceSql
{
    public function referencesId(string $data, string $field, int $id): SqlFragment;

    public function referencesLiveRecordIn(string $data, string $field, int $appId, int $collectionId): SqlFragment;
}
