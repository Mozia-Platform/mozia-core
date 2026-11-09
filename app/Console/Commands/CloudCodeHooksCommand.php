<?php

namespace App\Console\Commands;

use App\Models\CloudHook;
use Illuminate\Console\Command;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Collections\app\Models\Collection;

/**
 * REL-06: report, and deliberately deactivate, the Cloud Code hooks that block writes.
 *
 * Cloud Code cannot run in Core 1.0, so an active hook fails its collection's writes closed
 * (503 CLOUD_CODE_DISABLED) rather than letting them through without the logic it was meant
 * to apply. That is the safe default and nothing changes it automatically -- not a
 * migration, not an upgrade. This command is how an operator who has decided the hook's
 * logic is no longer needed lets those writes through again.
 *
 * Reporting is the default and changes nothing. `--deactivate` shows the plan and asks for
 * confirmation; `--dry-run` shows the plan and stops; `--force` confirms non-interactively.
 * Hooks are switched off (`active = false`), never deleted, so the definitions survive. A
 * second run finds nothing left to do.
 */
class CloudCodeHooksCommand extends Command
{
    protected $signature = 'mozia:cloud-code-hooks
                            {--app= : Only hooks of this app id}
                            {--deactivate : Switch the listed active hooks off (asks for confirmation)}
                            {--dry-run : With --deactivate, show what would change and change nothing}
                            {--force : With --deactivate, do not ask for confirmation}';

    protected $description = 'Report active Cloud Code hooks that block writes, and deactivate them on explicit confirmation';

    public function handle(): int
    {
        $hooks = $this->activeHooks();

        if ($hooks->isEmpty()) {
            $this->info('No active Cloud Code hooks'.($this->option('app') ? ' for this app' : '').'. Nothing blocks record writes; nothing to do.');

            return self::SUCCESS;
        }

        $collections = Collection::query()
            ->whereIn('id', $hooks->pluck('collection_id')->unique())
            ->get(['id', 'app_id', 'name'])
            ->keyBy('id');

        $this->table(
            ['Hook', 'App', 'Collection', 'Event', 'Function', 'Effect'],
            $hooks->map(fn (CloudHook $hook): array => [
                $hook->id,
                $hook->app_id,
                $this->collectionLabel($hook, $collections),
                $hook->event_type,
                $hook->function_name,
                $this->effect($hook, $collections),
            ])->all(),
        );

        $blocked = $hooks->filter(fn (CloudHook $hook): bool => $this->blocksWrites($hook, $collections));
        $this->line(sprintf(
            '%d active hook(s); %d collection(s) refuse writes with 503 CLOUD_CODE_DISABLED because of them.',
            $hooks->count(),
            $blocked->pluck('collection_id')->unique()->count(),
        ));

        if (! $this->option('deactivate')) {
            $this->line('Nothing was changed. To let these writes through, run again with --deactivate (and --dry-run to preview).');

            return self::SUCCESS;
        }

        $this->warn('Deactivating a hook lets its collection accept writes WITHOUT the logic the hook was meant to run '
            .'(a beforeSave hook may have been validating data). The hook definitions are kept; only `active` changes.');

        if ($this->option('dry-run')) {
            $this->line("Dry run: {$hooks->count()} hook(s) would be deactivated. Nothing was changed.");

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm("Deactivate these {$hooks->count()} hook(s)?")) {
            $this->line('Not confirmed. Nothing was changed.');

            return self::FAILURE;
        }

        $ids = $hooks->pluck('id')->all();

        // Only hooks that are still active: a concurrent run, or a second one, changes nothing.
        $changed = DB::transaction(fn (): int => CloudHook::query()
            ->whereKey($ids)
            ->where('active', true)
            ->update(['active' => false, 'updated_at' => now()]));

        // Identifiers only -- never the function source or the hook's data.
        Log::notice('Cloud Code hooks deactivated by operator command.', [
            'command' => 'mozia:cloud-code-hooks',
            'deactivated' => $changed,
            'hook_ids' => $ids,
            'app_ids' => $hooks->pluck('app_id')->unique()->values()->all(),
            'collection_ids' => $hooks->pluck('collection_id')->unique()->values()->all(),
        ]);

        $this->info("Deactivated {$changed} hook(s). Their collections accept writes again.");

        return self::SUCCESS;
    }

    /**
     * @return SupportCollection<int, CloudHook>
     */
    protected function activeHooks(): SupportCollection
    {
        return CloudHook::query()
            ->where('active', true)
            ->when($this->option('app'), fn ($query, $app) => $query->where('app_id', (int) $app))
            ->orderBy('app_id')
            ->orderBy('collection_id')
            ->orderBy('id')
            ->get();
    }

    /**
     * Writes are only refused when the hook and its collection belong to the same app: a
     * hook recorded against another app's collection (possible before REL-06) is matched
     * by nothing and blocks nothing, but it is still reported so it can be cleaned up.
     *
     * @param  SupportCollection<int, Collection>  $collections
     */
    protected function blocksWrites(CloudHook $hook, SupportCollection $collections): bool
    {
        $collection = $collections->get($hook->collection_id);

        return $collection !== null && $collection->app_id === $hook->app_id;
    }

    /**
     * @param  SupportCollection<int, Collection>  $collections
     */
    protected function collectionLabel(CloudHook $hook, SupportCollection $collections): string
    {
        $collection = $collections->get($hook->collection_id);

        return $collection === null
            ? "#{$hook->collection_id} (deleted)"
            : "{$collection->name} (#{$collection->id})";
    }

    /**
     * @param  SupportCollection<int, Collection>  $collections
     */
    protected function effect(CloudHook $hook, SupportCollection $collections): string
    {
        if (! $this->blocksWrites($hook, $collections)) {
            return $collections->has($hook->collection_id)
                ? 'none: collection belongs to another app'
                : 'none: collection no longer exists';
        }

        return in_array($hook->event_type, [CloudHook::EVENT_BEFORE_DELETE, CloudHook::EVENT_AFTER_DELETE], true)
            ? 'deletes refused'
            : 'creates and updates refused';
    }
}
