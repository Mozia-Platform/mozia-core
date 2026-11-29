<?php

use App\Support\Database\Dialect\MySql\MySqlFamilyRecordAclSql;
use App\Support\Database\Dialect\Postgres\PostgresRecordAclSql;
use Tests\TestCase;

uses(TestCase::class);

/*
| RecordAclSql::aclColumn(): an ACL column other than records.acl as the clauses expect it.
| files.acl is `json` on PostgreSQL, where the clauses compare jsonb; the MySQL family reads
| JSON and JSON text alike. The records clauses themselves are pinned in SqlDialectTest.
*/

test('an ACL column is read as jsonb on PostgreSQL and as it is on the MySQL family', function () {
    $pg = new PostgresRecordAclSql;
    $my = new MySqlFamilyRecordAclSql;

    $column = "(CASE WHEN strpos((\"files\".\"acl\")::text, '\\u0000') > 0 THEN NULL ELSE (\"files\".\"acl\")::jsonb END)";

    expect($pg->aclColumn('"files"."acl"'))->toBe($column)
        ->and($pg->publicRead($pg->aclColumn('"files"."acl"'))->sql)->toBe("({$column}->'read'->'public') = 'true'::jsonb")
        ->and($my->aclColumn('`files`.`acl`'))->toBe('`files`.`acl`')
        ->and($my->publicRead($my->aclColumn('`files`.`acl`'))->sql)->toContain("CAST(JSON_UNQUOTE(JSON_EXTRACT(`files`.`acl`, '\$.\"read\".\"public\"')) AS BINARY) = 'true'");
});
