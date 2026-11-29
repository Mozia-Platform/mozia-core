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
 * The message is the same for every refused delete: it names no collection, field or
 * rule. App users may be refused here, and the referencing collection can be one they
 * cannot see (collection names are not disclosed to them), so the details stay with the
 * operator, who finds the rule in the collection schemas. It never carries a referencing
 * record's id, contents or a count.
 */
class RelationDeleteRestrictedException extends RuntimeException
{
    public const ERROR_CODE = 'RELATION_DELETE_RESTRICTED';

    public const STATUS = 409;

    public static function forRecord(): self
    {
        return new self(
            'This record is still referenced through a relation whose legacy delete rule is enforced as restrict. '
            .'Remove those references, or remove the rule from the referencing collection\'s schema, then delete '
            .'the record.'
        );
    }

    public static function forCollection(): self
    {
        return new self(
            'This collection\'s records are still referenced through a relation whose legacy delete rule is enforced '
            .'as restrict. Remove those references, or remove the rule from the referencing collection\'s schema, '
            .'then delete the collection.'
        );
    }
}
