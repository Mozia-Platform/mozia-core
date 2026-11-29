<?php

namespace App\Support\Database\Dialect\Contracts;

use App\Support\Database\Dialect\HiddenFieldSubject;
use App\Support\Database\Dialect\SqlFragment;

/**
 * Search membership with per-row redaction (SearchService), D1.
 */
interface SearchSql
{
    /** A superset predicate: the ACL may hold a field_access.hidden_fields entry. */
    public function carriesHiddenFields(string $acl): SqlFragment;

    /**
     * A SELECT yielding, for the current row, one row per JSON value that names a field
     * hidden from $subject, in a column named `e`.
     */
    public function hiddenEntries(string $acl, HiddenFieldSubject $subject): SqlFragment;

    /**
     * D1: $term is a literal, case-insensitive substring of a top-level key name, or of a
     * JSON string at any depth under a top-level key, of the fields of $data that
     * $hiddenEntries does not hide. Null $hiddenEntries: nothing is hidden. A hidden entry
     * that cannot name a field makes the row match nothing.
     */
    public function visibleTermMatch(string $data, string $acl, string $term, ?SqlFragment $hiddenEntries): SqlFragment;
}
