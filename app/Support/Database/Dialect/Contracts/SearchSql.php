<?php

namespace App\Support\Database\Dialect\Contracts;

use App\Support\Database\Dialect\HiddenFieldSubject;
use App\Support\Database\Dialect\SqlFragment;

/**
 * Search membership with per-row redaction (SearchService), D1.
 *
 * DB-7 narrowed the DB-2 draft: the hidden-entry SELECT is no longer part of the
 * interface. Its form is the dialect's own (a row source on PostgreSQL, JSON arrays on the
 * MySQL family), so visibleTermMatch() takes the subject and builds it itself.
 */
interface SearchSql
{
    /**
     * The ACL holds a field_access.hidden_fields entry (any value, JSON null included).
     * Rows without one hide nothing from anybody.
     */
    public function carriesHiddenFields(string $acl): SqlFragment;

    /**
     * D1: $term is a literal, case-insensitive substring of the name of a top-level key of
     * $data, or of a JSON string at any depth under such a key (the top-level value
     * included), among the keys not hidden from $subject on this row. Numbers, booleans,
     * null, nested key names and JSON punctuation never match; a $data that is not a JSON
     * object matches nothing.
     *
     * Hidden from $subject: the names Record::getHiddenFieldsForPrincipal() reads for it,
     * where a dotted name hides its whole top-level key as well as the literal key, and an
     * entry that cannot name a field (anything but a JSON string, or a JSON integer of at
     * most 18 digits; untyped role entries included) makes the row match nothing. A null
     * $subject has nothing hidden: master and secret keys, super admins.
     *
     * The dialect escapes `%`, `_` and `!` in $term itself.
     */
    public function visibleTermMatch(string $data, string $acl, string $term, ?HiddenFieldSubject $subject): SqlFragment;
}
