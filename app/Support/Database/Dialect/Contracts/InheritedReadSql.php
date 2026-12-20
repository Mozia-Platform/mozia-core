<?php

namespace App\Support\Database\Dialect\Contracts;

use App\Support\Database\Dialect\SqlFragment;

/**
 * ADR 0001 §F7 — the read ACL of a child of an INHERITING collection, as a WHERE clause over the
 * child rows, for an app-user principal. It is the SQL form of RecordAccess::canRead for that
 * principal, so a listing or a search over an inheriting collection can count and page over exactly
 * the readable set: meta.total is exact, cursors are real, and a readable child the member did not
 * author is found (completeness), none of which the APP_USER per-record predicate could do (it
 * returns only the member's own / public / directly-granted rows, so parent-granted children were
 * dropped after the count — short pages and a total that counted the member's own rows).
 *
 * The predicate is (parent term) AND (narrowing term):
 *  - parent term: EXISTS a live parent record — app $appId, collection $parentCollectionId, id equal
 *    to the child's CANONICAL parent-field value (CollectionAccessPolicy::canonicalParentId: a JSON
 *    integer or a canonical numeric string, nothing else) — whose OWN read ACL grants the principal
 *    under the app-user read rule (unrestricted, public, creator, or named in app_users);
 *  - narrowing term: the child's own acl.read does not further exclude the principal
 *    (Record::narrowsToAppUser: no read grant list, or the principal is the child's author or is
 *    named in the child's app_users grant; a scalar read narrows to the author only).
 *
 * $childData and $childAcl are the qualified, wrapped `data` and `acl` columns of the child row;
 * the child's `created_by` is read bare, as RecordReadScope reads it. $field is a relation field
 * name from a stored, validated policy. $appUserId is null for an app user without an id, and then
 * only the unrestricted / public / no-grant arms can hold — exactly as RecordAccess decides it.
 *
 * Equality with RecordAccess::canRead is proven per engine (InheritedReadDifferentialTest); where
 * the SQL and the model could ever disagree the REL-04 guard still withholds the total and the
 * cursors, so a disagreement can never disclose a record, only (at worst) omit meta.total.
 */
interface InheritedReadSql
{
    public function childReadableViaParent(
        string $childData,
        string $childAcl,
        string $field,
        int $appId,
        int $parentCollectionId,
        ?int $appUserId,
    ): SqlFragment;
}
