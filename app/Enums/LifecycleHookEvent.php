<?php

namespace App\Enums;

/**
 * The eight lifecycle hook events (Core 1.5.0). A write fans out to a specific event and the generic
 * `*Save` event, specific first (deterministic ordering, see the contract §1):
 *   create → [beforeCreate, beforeSave] / [afterCreate, afterSave]
 *   update → [beforeUpdate, beforeSave] / [afterUpdate, afterSave]
 *   delete → [beforeDelete]             / [afterDelete]
 */
enum LifecycleHookEvent: string
{
    case BeforeCreate = 'beforeCreate';
    case AfterCreate = 'afterCreate';
    case BeforeUpdate = 'beforeUpdate';
    case AfterUpdate = 'afterUpdate';
    case BeforeDelete = 'beforeDelete';
    case AfterDelete = 'afterDelete';
    case BeforeSave = 'beforeSave';
    case AfterSave = 'afterSave';

    public function phase(): LifecycleHookPhase
    {
        return str_starts_with($this->value, 'before')
            ? LifecycleHookPhase::Before
            : LifecycleHookPhase::After;
    }

    public function isBefore(): bool
    {
        return $this->phase() === LifecycleHookPhase::Before;
    }

    /**
     * Ordered events a given operation fires in a given phase — specific before generic.
     *
     * @return list<self>
     */
    public static function forOperation(string $operation, LifecycleHookPhase $phase): array
    {
        $p = $phase === LifecycleHookPhase::Before ? 'before' : 'after';

        return match ($operation) {
            'create' => [self::from($p.'Create'), self::from($p.'Save')],
            'update' => [self::from($p.'Update'), self::from($p.'Save')],
            'delete' => [self::from($p.'Delete')],
            default => [],
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $e): string => $e->value, self::cases());
    }
}
