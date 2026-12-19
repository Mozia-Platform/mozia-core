<?php

namespace App\Console\Commands;

use App\Services\Functions\Isolation\GvisorContainerProvider;
use Illuminate\Console\Command;

/**
 * Core 1.6.0 Functions Runtime — reclaim orphaned execution sandboxes (worker-crash orphan recovery).
 *
 * The provider removes its sandbox in execute()'s finally, but a worker SIGKILLed mid-run skips that, so
 * a gVisor container (or a deno-subprocess staging dir) can be left behind. This scheduled sweep reclaims
 * them: labeled gVisor containers that are exited or older than the grace window, and stale staging
 * directories. It is safe to run frequently and is a no-op when nothing is orphaned.
 */
class FunctionPruneSandboxesCommand extends Command
{
    protected $signature = 'mozia:function-prune-sandboxes {--older-than=120 : Seconds after which a still-present sandbox is an orphan}';

    protected $description = 'Reclaim orphaned function execution sandboxes (containers + staging dirs).';

    public function handle(): int
    {
        // Floor the grace at the longest possible execution (derives from max_timeout_ms) so the sweep
        // never `docker rm -f`'s a sandbox container that is still legitimately running a long function.
        $older = max(5, (int) $this->option('older-than'), \App\Services\Functions\FunctionRunner::reclaimFloorSeconds());
        $removed = 0;

        // 1. gVisor containers (only meaningful when the gVisor provider is configured/used).
        try {
            $g = (array) config('mozia.functions.gvisor', []);
            $provider = new GvisorContainerProvider([
                'runtime' => $g['runtime'] ?? 'runsc',
                'image' => $g['image'] ?? 'denoland/deno:distroless-2.7.11',
                'docker_binary' => $g['docker_binary'] ?? 'docker',
                'cpus' => (string) ($g['cpus'] ?? '1'),
                'seccomp_profile' => $g['seccomp_profile'] ?? null,
            ], (string) config('mozia.functions.bootstrap', ''));
            $removed += $provider->pruneOrphans($older);
        } catch (\Throwable $e) {
            $this->warn('container sweep skipped: '.$e->getMessage());
        }

        // 2. Stale staging directories (both providers stage into sys_get_temp_dir()/mozia-fn-*).
        $cutoff = time() - $older;
        foreach (glob(sys_get_temp_dir().'/mozia-fn-*') ?: [] as $dir) {
            if (is_dir($dir) && @filemtime($dir) !== false && filemtime($dir) <= $cutoff) {
                $this->removeDir($dir);
                $removed++;
            }
        }

        $this->info("pruned {$removed} orphaned sandbox resource(s).");

        return self::SUCCESS;
    }

    private function removeDir(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            $p = $dir.'/'.$e;
            is_dir($p) ? $this->removeDir($p) : @unlink($p);
        }
        @rmdir($dir);
    }
}
