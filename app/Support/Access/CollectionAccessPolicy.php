<?php

namespace App\Support\Access;

use Throwable;

/**
 * ADR 0001 — immutable, parsed form of a collection's `access_policy`.
 *
 * Generic (NOT chat-specific): the same configuration serves comments under posts,
 * tasks under projects, line items under orders. Three states:
 *
 *  - none()  : the policy column is null → exactly today's per-record behaviour.
 *  - deny()  : a stored policy that cannot be parsed (hand-edited, wrong version,
 *              unknown keys/values) → FAIL CLOSED. App users and public keys are
 *              denied every action on the collection (the same default-deny as
 *              Collection::appUserCan), and an error is logged by the caller.
 *  - valid   : a well-formed policy with a parent section and/or an author section.
 *
 * fromStored() is the RUNTIME parser. The save-time structural guard lives in
 * CollectionAccessPolicyValidator; fromStored still fails closed on anything it
 * cannot understand, so a row that drifts out of sync never widens access.
 */
final class CollectionAccessPolicy
{
    public const VERSION = 1;

    public const CREATE_CHILD_READ = 'read';

    public const CREATE_CHILD_WRITE = 'write';

    public const CREATE_CHILD_ACL = 'acl';

    public const CHILD_READ_ACL_REJECT = 'reject';

    public const CHILD_READ_ACL_NARROW = 'narrow';

    public const MANAGE_CREATOR = 'creator';

    public const MANAGE_CREATOR_AND_ACL = 'creator_and_acl';

    /** The largest canonical parent id (positive JSON integer, at most 18 digits). */
    private const MAX_CANONICAL_ID = 1_000_000_000_000_000_000; // 10**18

    private function __construct(
        private readonly bool $none,
        private readonly bool $deny,
        private readonly ?string $parentField,
        private readonly ?int $parentCollectionId,
        private readonly string $createChild,
        private readonly string $childReadAcl,
        private readonly bool $authorExpose,
        private readonly ?string $authorField,
        private readonly string $manage,
    ) {}

    public static function none(): self
    {
        return new self(true, false, null, null, self::CREATE_CHILD_READ, self::CHILD_READ_ACL_REJECT, false, null, self::MANAGE_CREATOR);
    }

    public static function deny(): self
    {
        return new self(false, true, null, null, self::CREATE_CHILD_READ, self::CHILD_READ_ACL_REJECT, false, null, self::MANAGE_CREATOR);
    }

    /**
     * Parse a stored policy value. null → none(); malformed → deny(); else a valid policy.
     *
     * @param  array<string, mixed>|null  $policy
     */
    public static function fromStored(?array $policy): self
    {
        if ($policy === null) {
            return self::none();
        }

        try {
            if (($policy['version'] ?? null) !== self::VERSION) {
                return self::deny();
            }
            foreach (array_keys($policy) as $k) {
                if (! in_array($k, ['version', 'parent', 'author', 'manage'], true)) {
                    return self::deny();
                }
            }

            $parentField = null;
            $parentCollectionId = null;
            $createChild = self::CREATE_CHILD_READ;
            $childReadAcl = self::CHILD_READ_ACL_REJECT;

            if (array_key_exists('parent', $policy)) {
                $p = $policy['parent'];
                if (! is_array($p)) {
                    return self::deny();
                }
                foreach (array_keys($p) as $k) {
                    if (! in_array($k, ['field', 'collection_id', 'create_child', 'child_read_acl'], true)) {
                        return self::deny();
                    }
                }
                $parentField = $p['field'] ?? null;
                if (! is_string($parentField) || $parentField === '') {
                    return self::deny();
                }
                $parentCollectionId = $p['collection_id'] ?? null;
                if (! is_int($parentCollectionId) || $parentCollectionId <= 0) {
                    return self::deny();
                }
                $createChild = $p['create_child'] ?? self::CREATE_CHILD_READ;
                if (! in_array($createChild, [self::CREATE_CHILD_READ, self::CREATE_CHILD_WRITE, self::CREATE_CHILD_ACL], true)) {
                    return self::deny();
                }
                $childReadAcl = $p['child_read_acl'] ?? self::CHILD_READ_ACL_REJECT;
                if (! in_array($childReadAcl, [self::CHILD_READ_ACL_REJECT, self::CHILD_READ_ACL_NARROW], true)) {
                    return self::deny();
                }
            }

            $authorExpose = false;
            $authorField = null;
            if (array_key_exists('author', $policy)) {
                $a = $policy['author'];
                if (! is_array($a)) {
                    return self::deny();
                }
                foreach (array_keys($a) as $k) {
                    if (! in_array($k, ['expose', 'field'], true)) {
                        return self::deny();
                    }
                }
                $authorExpose = $a['expose'] ?? false;
                if (! is_bool($authorExpose)) {
                    return self::deny();
                }
                if (array_key_exists('field', $a)) {
                    $authorField = $a['field'];
                    if (! is_string($authorField) || $authorField === '') {
                        return self::deny();
                    }
                }
            }

            $manage = $policy['manage'] ?? self::MANAGE_CREATOR;
            if (! in_array($manage, [self::MANAGE_CREATOR, self::MANAGE_CREATOR_AND_ACL], true)) {
                return self::deny();
            }

            return new self(false, false, $parentField, $parentCollectionId, $createChild, $childReadAcl, $authorExpose, $authorField, $manage);
        } catch (Throwable) {
            return self::deny();
        }
    }

    /**
     * ADR 3.2 — a child's parent id must be a positive JSON integer of at most 18 digits.
     * A string of digits is normalised; anything else (floats, "12.0", "1e1", arrays) has no
     * parent and FAILS CLOSED (null). Must agree byte-for-byte with the SQL rule in RecordAclSql.
     */
    public static function canonicalParentId(mixed $value): ?int
    {
        if (is_int($value)) {
            return ($value > 0 && $value < self::MAX_CANONICAL_ID) ? $value : null;
        }
        if (is_string($value) && preg_match('/^[1-9][0-9]{0,17}$/', $value) === 1) {
            $n = (int) $value;

            return ($n > 0 && $n < self::MAX_CANONICAL_ID) ? $n : null;
        }

        return null;
    }

    public function isNone(): bool
    {
        return $this->none;
    }

    public function isDeny(): bool
    {
        return $this->deny;
    }

    /** A real, enforceable policy (not none, not deny). */
    public function isActive(): bool
    {
        return ! $this->none && ! $this->deny;
    }

    public function hasParent(): bool
    {
        return $this->parentField !== null;
    }

    public function parentField(): ?string
    {
        return $this->parentField;
    }

    public function parentCollectionId(): ?int
    {
        return $this->parentCollectionId;
    }

    public function createChildSource(): string
    {
        return $this->createChild;
    }

    public function childReadAclRejects(): bool
    {
        return $this->childReadAcl === self::CHILD_READ_ACL_REJECT;
    }

    public function authorExposed(): bool
    {
        return $this->authorExpose;
    }

    public function authorField(): ?string
    {
        return $this->authorField;
    }

    public function manageDelegated(): bool
    {
        return $this->manage === self::MANAGE_CREATOR_AND_ACL;
    }
}
