<?php

namespace App\Support\Database\Dialect\MySql;

use App\Support\Database\Dialect\Contracts\RecordAclSql;
use App\Support\Database\Dialect\SqlFragment;
use InvalidArgumentException;

/**
 * The record read ACL on MySQL 8.4 and MariaDB 10.11 / 11.4.
 *
 * records.acl is binary JSON on MySQL (normalised) and LONGTEXT holding the JSON text as
 * written on MariaDB. Every clause reads the value through JSON_EXTRACT and JSON_TYPE,
 * which type a value the way PHP's json_decode() does on both engines: a string stays a
 * STRING, `5` is an INTEGER, `5.0` and `1e2` are DOUBLE.
 *
 * Contract 4.12 (C1): the text JSON_TYPE and JSON_UNQUOTE return is utf8mb4_bin, which
 * the engines refuse to compare with a literal or parameter in the connection collation.
 * Every such comparison is made on binary strings (form B), and the JSON constants in the
 * CASE and COALESCE results are JSON_ARRAY() (form J), never the text '[]'.
 *
 * Each clause is wrapped in parentheses, so RecordReadScope can OR it with the others. A
 * malformed part (a scalar `read`, `roles` or id list) makes its clause false through the
 * CASE ... ELSE JSON_ARRAY() arm; nothing here can raise an error on a stored value (D2).
 *
 * Lists are walked with JSON_TABLE ... FOR ORDINALITY and each element is read back with
 * JSON_EXTRACT, never through a JSON_TABLE value column: the element keeps its JSON type
 * on both engines that way, whatever MariaDB does with a non-scalar column value
 * (contract 4.3, PRB-05 fallback). JSON_CONTAINS and MEMBER OF are not used: they compare
 * numbers numerically, so a stored 5.0 would grant where is_int() denies.
 */
class MySqlFamilyRecordAclSql implements RecordAclSql
{
    /** The ACL keys that name principals by id. */
    protected const ID_KEYS = ['app_users', 'dashboard_users', 'users'];

    /**
     * empty($acl) || ! isset($acl['read']): JSON_EXTRACT gives SQL NULL for no ACL, a
     * non-object ACL and a missing `read`, and the JSON null for `read: null`.
     */
    public function unrestrictedRead(string $acl): SqlFragment
    {
        return new SqlFragment("(COALESCE(CAST(JSON_TYPE(JSON_EXTRACT({$acl}, '\$.\"read\"')) AS BINARY), 'NULL') = 'NULL')");
    }

    /** $acl['read']['public'] === true -- the JSON boolean, not "true" or 1. */
    public function publicRead(string $acl): SqlFragment
    {
        $public = "JSON_EXTRACT({$acl}, '\$.\"read\".\"public\"')";

        return new SqlFragment("(CAST(JSON_TYPE({$public}) AS BINARY) = 'BOOLEAN' AND CAST(JSON_UNQUOTE({$public}) AS BINARY) = 'true')");
    }

    /**
     * Record::principalIdsIn($acl['read'], $key) contains $id: one of the values of the
     * list or object is a JSON integer whose text is exactly the id. MySQL renders an
     * integer without sign, exponent or fraction, and MariaDB keeps the text as written,
     * where an integer has none either, so `5.0`, `"5"` and `1e2` never match 5.
     */
    public function principalIdGrant(string $acl, string $key, int $id): SqlFragment
    {
        return $this->anyValue(
            $acl,
            $this->idKey($key),
            fn (string $value): string => "CAST(JSON_TYPE({$value}) AS BINARY) IN ('INTEGER', 'UNSIGNED INTEGER') AND CAST({$value} AS CHAR) = ?",
            [(string) $id],
        );
    }

    /**
     * D2: in_array($slug, $acl['read']['roles'], true). Only a JSON string whose unquoted
     * bytes equal the slug's grants: the comparison is between binary strings, so case,
     * accents and trailing spaces all count (NO PAD, PRB-11).
     */
    public function roleGrant(string $acl, string $slug): SqlFragment
    {
        return $this->anyValue(
            $acl,
            'roles',
            fn (string $value): string => "CAST(JSON_TYPE({$value}) AS BINARY) = 'STRING' AND CAST(JSON_UNQUOTE({$value}) AS BINARY) = CAST(? AS BINARY)",
            [$slug],
        );
    }

    /**
     * EXISTS a value of $acl['read'][$key], taken from a JSON list or the members of a JSON
     * object, for which $condition holds. Anything else under the key gives no values.
     *
     * @param  callable(string): string  $condition  receives the SQL of one value
     * @param  array<int, string>  $bindings  the bindings of $condition
     */
    protected function anyValue(string $acl, string $key, callable $condition, array $bindings): SqlFragment
    {
        $entry = "JSON_EXTRACT({$acl}, '\$.\"read\".\"{$key}\"')";
        $values = "(CASE CAST(JSON_TYPE({$entry}) AS BINARY) WHEN 'ARRAY' THEN {$entry} WHEN 'OBJECT' THEN COALESCE(JSON_EXTRACT({$entry}, '\$.*'), JSON_ARRAY()) ELSE JSON_ARRAY() END)";
        $where = $condition("JSON_EXTRACT({$values}, CONCAT('\$[', acl_values.i - 1, ']'))");

        return new SqlFragment(
            "(EXISTS (SELECT 1 FROM JSON_TABLE({$values}, '\$[*]' COLUMNS (i FOR ORDINALITY)) AS acl_values WHERE {$where}))",
            $bindings,
        );
    }

    /** JSON on MySQL and JSON text on MariaDB already: the clauses read either. */
    public function aclColumn(string $column): string
    {
        return $column;
    }

    /** The key is spliced into the SQL, so only the known id keys are accepted. */
    protected function idKey(string $key): string
    {
        if (! in_array($key, self::ID_KEYS, true)) {
            throw new InvalidArgumentException("Unknown ACL principal key [{$key}].");
        }

        return $key;
    }
}
