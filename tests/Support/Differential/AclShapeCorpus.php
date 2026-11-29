<?php

namespace Tests\Support\Differential;

/**
 * Record ACL shapes for the DB-6 differential test, as raw JSON text.
 *
 * Raw text, not PHP arrays, so each engine stores what it stores: PostgreSQL's jsonb and
 * MySQL's binary JSON normalise numbers (jsonb turns 7.1e6 into 7100000), MariaDB keeps the
 * text as written. The oracle reads every record back from the engine under test, so the
 * PHP rule judges the value that engine actually holds (contract rule 5).
 *
 * The shapes cover the D10 fixture shapes plus floats, numeric strings, `5.0`, exponents,
 * big integers, nested values, objects, `true`, duplicates, scalars where a list or object
 * belongs, and missing and null keys. `{id}` stands for the principal id that the grants
 * name: one app user and one dashboard user share it, so a grant in one id space is also
 * checked not to leak into the other.
 */
final class AclShapeCorpus
{
    /**
     * Label => ACL JSON text, or null for SQL NULL.
     *
     * @return array<string, string|null>
     */
    public static function shapes(int $id): array
    {
        $exponent = self::exponent($id);

        $shapes = [
            // The ACL itself.
            'acl sql null' => null,
            'acl json null' => 'null',
            'acl empty object' => '{}',
            'acl empty list' => '[]',
            'acl list' => '[1,2]',
            'acl number' => '5',
            'acl string' => '"read"',
            'acl true' => 'true',

            // read.
            'read missing' => '{"write":{"app_users":[{id}]}}',
            'read null' => '{"read":null}',
            'read empty object' => '{"read":{}}',
            'read empty list' => '{"read":[]}',
            'read list of the id' => '{"read":[{id}]}',
            'read string' => '{"read":"x"}',
            'read true' => '{"read":true}',
            'read false' => '{"read":false}',
            'read zero' => '{"read":0}',

            // read.public.
            'public true' => '{"read":{"public":true}}',
            'public false' => '{"read":{"public":false}}',
            'public string true' => '{"read":{"public":"true"}}',
            'public one' => '{"read":{"public":1}}',
            'public null' => '{"read":{"public":null}}',
            'public list' => '{"read":{"public":[true]}}',

            // read.app_users.
            'app_users int' => '{"read":{"app_users":[{id}]}}',
            'app_users object' => '{"read":{"app_users":{"a":{id}}}}',
            'app_users empty object' => '{"read":{"app_users":{}}}',
            'app_users string id' => '{"read":{"app_users":["{id}"]}}',
            'app_users float .0' => '{"read":{"app_users":[{id}.0]}}',
            'app_users float .5' => '{"read":{"app_users":[{id}.5]}}',
            'app_users exponent' => '{"read":{"app_users":['.$exponent.']}}',
            'app_users 1e2' => '{"read":{"app_users":[1e2]}}',
            'app_users beyond int64' => '{"read":{"app_users":[99999999999999999999]}}',
            'app_users int64 max' => '{"read":{"app_users":[9223372036854775807]}}',
            'app_users negative' => '{"read":{"app_users":[-{id}]}}',
            'app_users nested list' => '{"read":{"app_users":[[{id}]]}}',
            'app_users nested object' => '{"read":{"app_users":[{"id":{id}}]}}',
            'app_users duplicates' => '{"read":{"app_users":[{id},{id}]}}',
            'app_users mixed' => '{"read":{"app_users":["x",null,true,{id}]}}',
            'app_users true' => '{"read":{"app_users":[true]}}',
            'app_users scalar' => '{"read":{"app_users":{id}}}',
            'app_users string scalar' => '{"read":{"app_users":"{id}"}}',
            'app_users null' => '{"read":{"app_users":null}}',

            // read.dashboard_users and the legacy users key.
            'dashboard_users int' => '{"read":{"dashboard_users":[{id}]}}',
            'dashboard_users object' => '{"read":{"dashboard_users":{"x":{id}}}}',
            'dashboard_users string id' => '{"read":{"dashboard_users":["{id}"]}}',
            'dashboard_users float .0' => '{"read":{"dashboard_users":[{id}.0]}}',
            'dashboard_users scalar' => '{"read":{"dashboard_users":{id}}}',
            'legacy users key' => '{"read":{"users":[{id}]}}',

            // read.roles: the slug "member", and the numeric slug "7".
            'roles member' => '{"read":{"roles":["member"]}}',
            'roles object' => '{"read":{"roles":{"x":"member"}}}',
            'roles escaped' => '{"read":{"roles":["member"]}}',
            'roles case' => '{"read":{"roles":["Member"]}}',
            'roles trailing space' => '{"read":{"roles":["member "]}}',
            'roles true' => '{"read":{"roles":[true]}}',
            'roles false' => '{"read":{"roles":[false]}}',
            'roles numbers' => '{"read":{"roles":[0,1]}}',
            'roles null element' => '{"read":{"roles":[null]}}',
            'roles nested' => '{"read":{"roles":[["member"]]}}',
            'roles nested object' => '{"read":{"roles":[{"slug":"member"}]}}',
            'roles duplicates' => '{"read":{"roles":["member","member"]}}',
            'roles empty' => '{"read":{"roles":[]}}',
            'roles null' => '{"read":{"roles":null}}',
            'roles string' => '{"read":{"roles":"member"}}',
            'roles scalar true' => '{"read":{"roles":true}}',
            'roles 7 int' => '{"read":{"roles":[7]}}',
            'roles 7 string' => '{"read":{"roles":["7"]}}',
            'roles 7 float' => '{"read":{"roles":[7.0]}}',
            'roles 7 padded' => '{"read":{"roles":["07"]}}',
            'roles 7 float string' => '{"read":{"roles":["7.0"]}}',
            'roles 7 exponent string' => '{"read":{"roles":["0.7e1"]}}',
            'roles 7 int and true' => '{"read":{"roles":[7,true]}}',
            'roles 7 object' => '{"read":{"roles":{"a":7,"b":"7"}}}',

            // A malformed part beside a part that grants: the grant still applies.
            'public beside a roles string' => '{"read":{"roles":"member","public":true}}',
            'public beside an app_users scalar' => '{"read":{"app_users":{id},"public":true}}',
            'everything named' => '{"read":{"public":false,"app_users":[{id}],"dashboard_users":[{id}],"roles":["member","7"]}}',
            'write grants only' => '{"read":{"public":false},"write":{"app_users":[{id}],"dashboard_users":[{id}],"roles":["member"]}}',
        ];

        return array_map(
            fn (?string $json): ?string => $json === null ? null : str_replace('{id}', (string) $id, $json),
            $shapes,
        );
    }

    /**
     * Shapes whose grant part is malformed and that nothing else grants. Every non-full
     * scope must exclude them -- in SQL and in the model -- without an exception, unless
     * the caller is the record's creator (an app user's creator grant comes first).
     *
     * @return array<int, string>
     */
    public static function malformed(): array
    {
        return [
            'read list of the id', 'read string', 'read true', 'read false', 'read zero',
            'app_users scalar', 'app_users string scalar', 'dashboard_users scalar',
            'roles string', 'roles scalar true',
        ];
    }

    /**
     * D2 (PGC-2), for a dashboard member with no other grant: the shapes among the role
     * shapes that grant each slug. Everything else in the `roles` group denies -- `true`,
     * numbers for the numeric slug, case and trailing-space variants, nested values.
     *
     * @return array<string, array<int, string>>
     */
    public static function roleGrants(): array
    {
        return [
            'member' => ['roles member', 'roles object', 'roles escaped', 'roles duplicates'],
            '7' => ['roles 7 string', 'roles 7 object'],
        ];
    }

    /**
     * $id written with an exponent and no fraction left over: 7123456 -> 7.123456e6. jsonb
     * stores that as the integer 7123456; MySQL and MariaDB keep a double.
     */
    protected static function exponent(int $id): string
    {
        $digits = (string) $id;

        return $digits[0].'.'.substr($digits, 1).'e'.(strlen($digits) - 1);
    }
}
