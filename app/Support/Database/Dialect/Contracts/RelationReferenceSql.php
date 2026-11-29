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
 * through its elements, an object whose keys are exactly "0".."n-1" (any order) through
 * its values (PGC-11), and a scalar is read as a one-element list, whatever the field's
 * `mode`. Other objects, booleans, null and nested lists name nothing. Over-inclusion only
 * refuses a delete; under-inclusion is a defect. LegacyRelationDeleteRules::
 * referencedIds() is the definition the SQL is tested against.
 *
 * Each method returns a boolean predicate for a WHERE clause on the referencing rows,
 * parenthesised so it can be ANDed as it is. The fragments read the `records` table by
 * name for the target subquery.
 */
interface RelationReferenceSql
{
    public function referencesId(string $data, string $field, int $id): SqlFragment;

    /**
     * Whether the field names a live (not soft-deleted) record of collection
     * $collectionId in app $appId.
     */
    public function referencesLiveRecordIn(string $data, string $field, int $appId, int $collectionId): SqlFragment;
}
