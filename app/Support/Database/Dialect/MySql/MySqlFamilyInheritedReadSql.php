<?php

namespace App\Support\Database\Dialect\MySql;

use App\Support\Database\Dialect\Contracts\InheritedReadSql;
use App\Support\Database\Dialect\SqlFragment;
use InvalidArgumentException;

/**
 * ADR 0001 §F7 — the inheriting-child read predicate on MySQL 8.4 and MariaDB 10.11 / 11.4. It
 * composes MySqlFamilyRecordAclSql (the app-user read clauses) over the parent's acl and the
 * child's acl, exactly as PostgresInheritedReadSql composes its own. See InheritedReadSql.
 *
 * Contract 4.12 (C1): JSON_TYPE / JSON_UNQUOTE return utf8mb4_bin text, compared on binary strings.
 * The child's parent id is read as CollectionAccessPolicy::canonicalParentId reads it: a JSON
 * INTEGER, or a JSON STRING whose text is a canonical positive integer (^[1-9][0-9]{0,17}$, already
 * < 10**18). A DOUBLE (42.0, 1e3 on MariaDB where the text is kept), a list, an object, a boolean
 * or null names no parent. The model reads the value back from the same column, so each engine's
 * own normalisation is seen the same way on both sides.
 */
class MySqlFamilyInheritedReadSql implements InheritedReadSql
{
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
            throw new InvalidArgumentException("Unsafe inheritance field name [{$field}].");
        }

        $acl = new MySqlFamilyRecordAclSql;
        $bindings = [];

        // --- parent term ---
        $cv = "JSON_EXTRACT({$childData}, '\$.\"{$field}\"')";
        $parentId = "p.id = (CASE WHEN CAST(JSON_TYPE({$cv}) AS BINARY) IN ('INTEGER', 'UNSIGNED INTEGER', 'STRING') "
            ."AND CAST(JSON_UNQUOTE({$cv}) AS BINARY) REGEXP '".self::CANONICAL_ID."' "
            ."THEN CAST(JSON_UNQUOTE({$cv}) AS UNSIGNED) END)";

        $grants = [];
        $grants[] = '('.$acl->unrestrictedRead('p.acl')->sql.')';
        $grants[] = '('.$acl->publicRead('p.acl')->sql.')';
        if ($appUserId !== null) {
            $grants[] = '(p.created_by = ?)';
            $pg = $acl->principalIdGrant('p.acl', 'app_users', $appUserId);
            $grants[] = '('.$pg->sql.')';
        }

        $parentTerm = 'EXISTS (SELECT 1 FROM records p WHERE p.app_id = ? AND p.collection_id = ? '
            ."AND p.deleted_at IS NULL AND {$parentId} AND (".implode(' OR ', $grants).'))';

        $bindings[] = $appId;
        $bindings[] = $parentCollectionId;
        if ($appUserId !== null) {
            $bindings[] = $appUserId;
            $bindings = array_merge($bindings, $pg->bindings);
        }

        // --- narrowing term: Record::narrowsToAppUser over the child's acl.read ---
        $read = "JSON_EXTRACT({$childAcl}, '\$.\"read\"')";
        $narrow = [];
        $narrow[] = '('.$acl->unrestrictedRead($childAcl)->sql.')';
        // Record::narrowsToAppUser: a JSON array read (no string grant keys) narrows to true, as does
        // an object without any of the four grant keys.
        $narrow[] = "(CAST(JSON_TYPE({$read}) AS BINARY) = 'ARRAY' OR (CAST(JSON_TYPE({$read}) AS BINARY) = 'OBJECT' "
            ."AND JSON_CONTAINS_PATH({$childAcl}, 'one', '\$.\"read\".\"app_users\"') = 0 "
            ."AND JSON_CONTAINS_PATH({$childAcl}, 'one', '\$.\"read\".\"dashboard_users\"') = 0 "
            ."AND JSON_CONTAINS_PATH({$childAcl}, 'one', '\$.\"read\".\"users\"') = 0 "
            ."AND JSON_CONTAINS_PATH({$childAcl}, 'one', '\$.\"read\".\"roles\"') = 0))";
        if ($appUserId !== null) {
            $cg = $acl->principalIdGrant($childAcl, 'app_users', $appUserId);
            $narrow[] = '(created_by = ? OR ('.$cg->sql.'))';
        }

        $narrowTerm = '('.implode(' OR ', $narrow).')';
        if ($appUserId !== null) {
            $bindings[] = $appUserId;
            $bindings = array_merge($bindings, $cg->bindings);
        }

        return new SqlFragment("(({$parentTerm}) AND {$narrowTerm})", $bindings);
    }
}
