<?php

namespace App\Support\Database\Dialect\Contracts;

use App\Support\Database\Dialect\SqlFragment;

/**
 * Clauses of the record read ACL (RecordReadScope), one per rule of the Record model.
 *
 * $acl is a qualified, wrapped column holding the record ACL. Each clause is a boolean
 * expression over the current row; RecordReadScope ORs them. A malformed ACL part (a
 * scalar where an object or list is expected) makes its clause false: fail closed (D2).
 */
interface RecordAclSql
{
    /** empty($acl) || ! isset($acl['read']): no ACL, a non-object ACL, no or null `read`. */
    public function unrestrictedRead(string $acl): SqlFragment;

    /** $acl['read']['public'] === true: the JSON boolean only. */
    public function publicRead(string $acl): SqlFragment;

    /**
     * A JSON integer equal to $id among the values of $acl['read'][$key], a list or an
     * object. $key is one of app_users, dashboard_users, users.
     */
    public function principalIdGrant(string $acl, string $key, int $id): SqlFragment;

    /**
     * D2: a JSON string byte-equal to $slug among the values of $acl['read']['roles'],
     * a list or an object. JSON true, numbers and nested values never match.
     */
    public function roleGrant(string $acl, string $slug): SqlFragment;

    /**
     * $column (qualified, wrapped) as the ACL operand the clauses above expect, for an ACL
     * column other than records.acl: files.acl is `json` on PostgreSQL, where the clauses
     * need jsonb. records.acl is passed to the clauses as it is.
     */
    public function aclColumn(string $column): string;
}
