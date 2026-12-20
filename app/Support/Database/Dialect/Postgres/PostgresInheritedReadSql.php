<?php

namespace App\Support\Database\Dialect\Postgres;

use App\Support\Database\Dialect\Contracts\InheritedReadSql;
use App\Support\Database\Dialect\SqlFragment;
use InvalidArgumentException;

/**
 * ADR 0001 §F7 — the inheriting-child read predicate on PostgreSQL, where records.data and
 * records.acl are jsonb. It composes the proven PostgresRecordAclSql clauses: the app-user read
 * clauses over the parent's acl (the parent term) and over the child's acl (the narrowing term's
 * "named in app_users" arm). See InheritedReadSql for the decision this reproduces.
 *
 * The child's parent id is read exactly as CollectionAccessPolicy::canonicalParentId reads it: the
 * jsonb value under the field, when it is a number or a string whose text is a canonical positive
 * integer (^[1-9][0-9]{0,17}$, which already bounds it below 10**18), is the parent id; anything
 * else (a list, an object, a float's text, a null, a boolean) names no parent and the EXISTS is
 * false. The model reads the value back from the same jsonb, so a normalised number (1e3 -> 1000)
 * is seen the same way on both sides.
 */
class PostgresInheritedReadSql implements InheritedReadSql
{
    /** CollectionAccessPolicy::canonicalParentId's pattern; 18 digits max is already < 10**18. */
    private const CANONICAL_ID = '^[1-9][0-9]{0,17}$';

    public function childReadableViaParent(
        string $childData,
        string $childAcl,
        string $field,
        int $appId,
        int $parentCollectionId,
        ?int $appUserId,
    ): SqlFragment {
        if (preg_match('/^[a-zA-Z0-9_]+$/', $field) !== 1) {
            // The field comes from a stored, validated policy (a single relation field name); refuse
            // anything that is not a bare identifier rather than splice it into the jsonb path.
            throw new InvalidArgumentException("Unsafe inheritance field name [{$field}].");
        }

        $acl = new PostgresRecordAclSql;
        $bindings = [];

        // --- parent term: EXISTS a live, readable parent whose id the child's field names. ---
        $cv = "({$childData} -> '{$field}')";
        $parentId = "p.id = CASE WHEN jsonb_typeof({$cv}) IN ('number', 'string') "
            ."AND ({$cv} #>> '{}') ~ '".self::CANONICAL_ID."' THEN CAST({$cv} #>> '{}' AS bigint) END";

        $grants = [];
        $grants[] = '('.$acl->unrestrictedRead('p.acl')->sql.')';  // no bindings
        $grants[] = '('.$acl->publicRead('p.acl')->sql.')';        // no bindings
        if ($appUserId !== null) {
            $grants[] = '(p.created_by = ?)';
            $pg = $acl->principalIdGrant('p.acl', 'app_users', $appUserId);
            $grants[] = '('.$pg->sql.')';
        }

        $parentTerm = 'EXISTS (SELECT 1 FROM records p WHERE p.app_id = ? AND p.collection_id = ? '
            ."AND p.deleted_at IS NULL AND {$parentId} AND (".implode(' OR ', $grants).'))';

        // Bindings in textual order: app_id, collection_id, then (if any) the app-user arms.
        $bindings[] = $appId;
        $bindings[] = $parentCollectionId;
        if ($appUserId !== null) {
            $bindings[] = $appUserId;                       // p.created_by = ?
            $bindings = array_merge($bindings, $pg->bindings); // principalIdGrant (two)
        }

        // --- narrowing term: Record::narrowsToAppUser over the child's own acl.read. ---
        $narrow = [];
        $narrow[] = '('.$acl->unrestrictedRead($childAcl)->sql.')'; // read null / absent / non-object
        $read = "{$childAcl}->'read'";
        // Record::narrowsToAppUser: a read with no grant list narrows to true. A JSON array read has
        // no string grant keys (array_key_exists('app_users', [1,2,3]) is false), so it narrows to
        // true just as an object without any of the four grant keys does.
        $narrow[] = "(jsonb_typeof({$read}) = 'array' OR (jsonb_typeof({$read}) = 'object' "
            ."AND NOT jsonb_exists({$read}, 'app_users') AND NOT jsonb_exists({$read}, 'dashboard_users') "
            ."AND NOT jsonb_exists({$read}, 'users') AND NOT jsonb_exists({$read}, 'roles')))";
        if ($appUserId !== null) {
            $cg = $acl->principalIdGrant($childAcl, 'app_users', $appUserId);
            $narrow[] = '(created_by = ? OR ('.$cg->sql.'))';
        }

        $narrowTerm = '('.implode(' OR ', $narrow).')';
        if ($appUserId !== null) {
            $bindings[] = $appUserId;                        // created_by = ?
            $bindings = array_merge($bindings, $cg->bindings); // principalIdGrant (two)
        }

        return new SqlFragment("(({$parentTerm}) AND {$narrowTerm})", $bindings);
    }
}
