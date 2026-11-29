<?php

namespace App\Console\Commands;

use App\Support\Database\Dialect\DialectResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\AppKey;

/**
 * API keys P0: clear the plaintext copy that keys created before Core 1.0.1 still carry.
 *
 * Owner-run, never automatic. Keys keep working afterwards: every middleware looks keys
 * up by `key_hash`, and this command only clears a row whose stored hash matches its
 * plaintext. What is lost is the ability to read a key back out of the database, which
 * is the point -- a database dump or backup no longer exposes credentials.
 *
 * Dry run unless --force. Executing also requires --confirm-database naming the current
 * database, and --backup pointing at a mozia:backup directory that mozia:backup-verify
 * accepts. Prints counts only, never a key, hash or hint.
 */
class PurgeKeyPlaintextCommand extends Command
{
    protected $signature = 'mozia:keys:purge-plaintext
                            {--force : Clear the plaintext values (without it, nothing is changed)}
                            {--confirm-database= : The name of the database being changed; must match the current connection}
                            {--backup= : A mozia:backup directory taken before this run; it is verified first}';

    protected $description = 'Clear stored plaintext API key values, keeping hash-based authentication (dry run unless --force)';

    public function handle(): int
    {
        $connection = DB::connection();
        $database = (string) $connection->getDatabaseName();

        $this->line(sprintf(
            'Environment: %s, connection: %s (%s), host: %s, database: %s',
            app()->environment(),
            $connection->getName(),
            app(DialectResolver::class)->for($connection)->engine()->label(),
            (string) ($connection->getConfig('host') ?? 'n/a'),
            $database,
        ));

        $plaintext = AppKey::query()->whereNotNull('key_value');
        $total = AppKey::query()->count();
        $withPlaintext = (clone $plaintext)->count();
        [$ready, $unsafe] = $this->classify();

        $this->table(['Keys', 'Count'], [
            ['All keys', $total],
            ['Hash only already', $total - $withPlaintext],
            ['With a plaintext value', $withPlaintext],
            ['  …hash matches (can be cleared)', count($ready)],
            ['  …hash missing or wrong (kept; needs attention)', count($unsafe)],
        ]);

        if (! $this->option('force')) {
            $this->info('Dry run: nothing was changed. Re-run with --force, --confirm-database and --backup to clear the values.');

            return count($unsafe) > 0 ? self::FAILURE : self::SUCCESS;
        }

        if ($this->option('confirm-database') !== $database) {
            $this->error("Refusing: --confirm-database must be exactly '{$database}'. Nothing was changed.");

            return self::FAILURE;
        }

        $backup = (string) $this->option('backup');

        if ($backup === '' || ! is_dir($backup)) {
            $this->error('Refusing: --backup must name an existing mozia:backup directory taken before this run. Nothing was changed.');

            return self::FAILURE;
        }

        if (Artisan::call('mozia:backup-verify', ['backup' => $backup]) !== self::SUCCESS) {
            $this->error('Refusing: mozia:backup-verify did not accept the backup. Nothing was changed.');

            return self::FAILURE;
        }

        if ($this->input->isInteractive()
            && ! $this->confirm('Clear '.count($ready)." plaintext key values in '{$database}'? Keys keep working; their values can no longer be read from the database.")) {
            $this->info('Cancelled. Nothing was changed.');

            return self::FAILURE;
        }

        $cleared = 0;

        foreach (array_chunk($ready, 500) as $ids) {
            $cleared += DB::transaction(fn (): int => AppKey::query()
                ->whereIn('id', $ids)
                ->whereNotNull('key_value')
                ->whereNotNull('key_hash')
                ->toBase()
                ->update(['key_value' => null]));
        }

        $this->info("Cleared {$cleared} plaintext values.");

        if (count($unsafe) > 0) {
            $this->warn(count($unsafe).' keys were left unchanged because their stored hash is missing or does not match. Investigate them before clearing.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Split rows that still have plaintext into those whose stored hash proves the value
     * (safe to clear) and those it does not (kept, reported).
     *
     * @return array{0: list<int>, 1: list<int>}
     */
    protected function classify(): array
    {
        $ready = [];
        $unsafe = [];

        AppKey::query()
            ->whereNotNull('key_value')
            ->select(['id', 'key_value', 'key_hash'])
            ->orderBy('id')
            ->chunkById(500, function ($keys) use (&$ready, &$unsafe): void {
                foreach ($keys as $key) {
                    $matches = $key->key_hash !== null
                        && hash_equals($key->key_hash, AppKey::hashKeyValue((string) $key->key_value));

                    if ($matches) {
                        $ready[] = $key->id;
                    } else {
                        $unsafe[] = $key->id;
                    }
                }
            });

        return [$ready, $unsafe];
    }
}
