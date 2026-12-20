<?php

namespace App\Support\Access;

use App\Support\PrincipalDTO;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/**
 * ADR 0001 §3.1 — the single policy-aware authorization decision function, called by every read and
 * write surface so no call site can fall back to the per-record rule by omission.
 *
 * For a collection with no parent policy this is exactly today's per-record behaviour. For an
 * inheriting collection a child's read is `read(P, R) AND narrowing(P, C)`: the parent's own read
 * rule is mandatory (so a removed member loses access with one write to the parent, no child ACL
 * rewrite), and the child's creator shortcut survives only inside the narrowing term. A malformed
 * (deny) policy fails closed for app users and public keys.
 *
 * Nothing here is chat-specific.
 */
final class RecordAccess
{
    /**
     * Policy-aware READ of a child record for an app-user or key principal.
     * (Dashboard reads keep their existing owner-bypass / canUserRead path.)
     */
    public function canRead(Record $record, Collection $collection, PrincipalDTO $principal, App $app, ParentAccessCache $parents): bool
    {
        if ($principal->isMasterKey) {
            return true;
        }

        $policy = $collection->accessPolicy();

        if ($policy->isDeny()) {
            return false; // fail closed
        }

        if (! $policy->hasParent()) {
            return $record->canPrincipalRead($principal, $app); // today's rule, unchanged
        }

        $parent = $this->resolveParent($record, $policy, $app, $parents);
        if ($parent === null || $parent->deleted_at !== null) {
            // missing / non-canonical / cross-collection / soft-deleted → fail closed. The explicit
            // deleted_at check is defence in depth: today ParentAccessCache's soft-delete scope already
            // excludes trashed parents, but this does not rely on that staying true.
            return false;
        }

        // Parent term: the parent's OWN read rule (including R's creator). Mandatory; nothing on the
        // child can bypass it.
        if (! $parent->canPrincipalRead($principal, $app)) {
            return false;
        }

        // Narrowing term: the child's own acl.read may only further restrict. C's creator counts
        // only here, where it can never outlive the parent term.
        return $record->narrowsToAppUser($principal);
    }

    /**
     * ADR §2.2 — whether principal P may CREATE a child under parent R. The caller has already
     * confirmed P can READ R (otherwise it answers 422, not 403). This decides the create_child
     * right from the configured source. Keys (non-master) bypass create_child (a server key is the
     * application backend); master keys bypass everything.
     */
    public function canCreateChild(Record $parent, CollectionAccessPolicy $policy, PrincipalDTO $principal, App $app): bool
    {
        if ($principal->isMasterKey || ($principal->isKey() && ! $principal->isPublicKey())) {
            return true;
        }

        if (! $principal->isAppUser()) {
            return false; // public keys never write; dashboard writes handled elsewhere
        }

        return match ($policy->createChildSource()) {
            CollectionAccessPolicy::CREATE_CHILD_READ => true, // any reader may post (read already confirmed)
            CollectionAccessPolicy::CREATE_CHILD_WRITE => $parent->canPrincipalWrite($principal, $app),
            CollectionAccessPolicy::CREATE_CHILD_ACL => $parent->created_by === $principal->appUserId
                || in_array($principal->appUserId, Record::appUserIdsInAcl($parent->acl['create_child'] ?? null), true),
            default => false,
        };
    }

    /**
     * Resolve, canonicalize and fetch the parent record named by the child's inheritance field.
     * Returns null for a missing, non-canonical, soft-deleted or cross-collection parent.
     */
    public function resolveParent(Record $record, CollectionAccessPolicy $policy, App $app, ParentAccessCache $parents): ?Record
    {
        $field = $policy->parentField();
        $parentCollectionId = $policy->parentCollectionId();
        if ($field === null || $parentCollectionId === null) {
            return null;
        }

        $data = is_array($record->data) ? $record->data : [];
        $parentId = CollectionAccessPolicy::canonicalParentId($data[$field] ?? null);
        if ($parentId === null) {
            return null;
        }

        return $parents->get($app->id, $parentCollectionId, $parentId);
    }
}
