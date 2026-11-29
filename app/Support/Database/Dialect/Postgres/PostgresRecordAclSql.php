<?php

namespace App\Support\Database\Dialect\Postgres;

use App\Support\Database\Dialect\Contracts\RecordAclSql;
use App\Support\Database\Dialect\SqlFragment;
use InvalidArgumentException;

/**
 * The record read ACL on PostgreSQL, where records.acl is jsonb.
 *
 * Moved from RecordReadScope byte for byte, except roleGrant() (D2). Each clause names the
 * PHP condition it reproduces. PHP reads the ACL as json_decode() of jsonb's own text
 * output, so a JSON value's type and rendering here are exactly what the PHP rules see.
 */
class PostgresRecordAclSql implements RecordAclSql
{
    /** The ACL keys that name principals by id. */
    protected const ID_KEYS = ['app_users', 'dashboard_users', 'users'];

    /**
     * empty($acl) || ! isset($acl['read']): no ACL, a non-object ACL, no `read` key, or
     * `read` stored as JSON null.
     */
    public function unrestrictedRead(string $acl): SqlFragment
    {
        return new SqlFragment("COALESCE(jsonb_typeof({$acl}->'read'), 'null') = 'null'");
    }

    /** $acl['read']['public'] === true -- the JSON boolean, not "true" or 1. */
    public function publicRead(string $acl): SqlFragment
    {
        return new SqlFragment("({$acl}->'read'->'public') = 'true'::jsonb");
    }

    /**
     * Record::principalIdsIn($acl['read'], $key) contains $id: the key holds a JSON array
     * or object, and one of its values is a JSON integer equal to $id. A string "5" or a
     * float 5.5 is not an int to is_int(), and jsonb renders an integer exactly as PHP's
     * json_decode needs to see it to produce one, so the text comparison is exact.
     */
    public function principalIdGrant(string $acl, string $key, int $id): SqlFragment
    {
        $path = "{$acl}->'read'->'".$this->idKey($key)."'";

        return new SqlFragment(
            "EXISTS (SELECT 1 FROM jsonb_array_elements(CASE WHEN jsonb_typeof({$path}) = 'array' THEN {$path} ELSE '[]'::jsonb END) AS e(v) WHERE jsonb_typeof(e.v) = 'number' AND e.v::text = ?)"
            ." OR EXISTS (SELECT 1 FROM jsonb_each(CASE WHEN jsonb_typeof({$path}) = 'object' THEN {$path} ELSE '{}'::jsonb END) AS e(k, v) WHERE jsonb_typeof(e.v) = 'number' AND e.v::text = ?)",
            [(string) $id, (string) $id],
        );
    }

    /**
     * [PG-CHANGE D2] Record::resolveReadAccess: in_array($slug, $acl['read']['roles'], true)
     * over a list or an object. Only a JSON string equal to the slug byte for byte grants;
     * text equality under a deterministic collation is byte equality.
     *
     * Up to 1.1 the comparison was PHP's loose `==`, so this clause also matched the JSON
     * boolean true, and a numeric slug ("7") was decided by pre-reading the distinct role
     * lists and matching their md5. Both are gone: `true`, numbers and nested values never
     * match, and "7" matches only the JSON string "7".
     */
    public function roleGrant(string $acl, string $slug): SqlFragment
    {
        $path = "{$acl}->'read'->'roles'";

        return new SqlFragment(
            "EXISTS (SELECT 1 FROM jsonb_array_elements(CASE WHEN jsonb_typeof({$path}) = 'array' THEN {$path} ELSE '[]'::jsonb END) AS e(v) WHERE jsonb_typeof(e.v) = 'string' AND e.v #>> '{}' = ?)"
            ." OR EXISTS (SELECT 1 FROM jsonb_each(CASE WHEN jsonb_typeof({$path}) = 'object' THEN {$path} ELSE '{}'::jsonb END) AS e(k, v) WHERE jsonb_typeof(e.v) = 'string' AND e.v #>> '{}' = ?)",
            [$slug, $slug],
        );
    }

    /**
     * A `json` column read as jsonb; for a jsonb column the cast changes nothing.
     *
     * jsonb refuses the escape \u0000, which a `json` column stores as written, so one such
     * ACL would make the cast, and the whole query, fail. An ACL whose text holds that
     * escape is read as SQL NULL instead: every clause is then false for it (fail closed;
     * the uploader keeps it through files.app_user_id). Write requests refuse NUL since
     * 1.2.0 (O24), so only rows stored before can reach this. A literal backslash followed
     * by `u0000` in a string is read the same way, which can only hide, never grant.
     */
    public function aclColumn(string $column): string
    {
        return "(CASE WHEN strpos(({$column})::text, '\\u0000') > 0 THEN NULL ELSE ({$column})::jsonb END)";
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
