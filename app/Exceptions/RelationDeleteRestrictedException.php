<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * 1.1.2 (A2): a delete refused because a relation `on_delete` rule stored before 1.1.2
 * still protects the record (or the collection's records) being deleted.
 *
 * Every stored rule -- restrict, nullify or cascade -- is enforced as restrict: nullify
 * and cascade are never performed, so the only way not to violate one is to refuse.
 *
 * The message names the referencing collection, the relation field and the stored rule:
 * schema, not data. It never carries a referencing record's id, contents or a count.
 */
class RelationDeleteRestrictedException extends RuntimeException
{
    public const ERROR_CODE = 'RELATION_DELETE_RESTRICTED';

    public const STATUS = 409;

    public static function forRecord(string $referencingCollection, string $field, string $rule): self
    {
        return new self(
            "This record is still referenced by records in {$referencingCollection} through the relation field {$field}, "
            ."whose delete rule ({$rule}) is enforced as restrict. Remove those references, or remove the rule from "
            ."the {$referencingCollection} schema, then delete the record."
        );
    }

    public static function forCollection(string $referencingCollection, string $field, string $rule): self
    {
        return new self(
            "This collection's records are still referenced by records in {$referencingCollection} through the relation "
            ."field {$field}, whose delete rule ({$rule}) is enforced as restrict. Remove those references, or remove "
            ."the rule from the {$referencingCollection} schema, then delete the collection."
        );
    }
}
