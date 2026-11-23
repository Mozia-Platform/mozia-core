<?php

namespace App\Console\Commands;

use App\Support\Security\CliTokens;
use Illuminate\Console\Command;

/**
 * Shorten the life of existing mozia-cli tokens, for every user at once.
 *
 * Each CLI token is made to expire within --days (0: now); tokens that already expire
 * sooner are unchanged, other Sanctum tokens are never touched. Users run `mozia login`
 * again when theirs expires. Expired rows are removed by `sanctum:prune-expired`.
 */
class ExpireCliTokensCommand extends Command
{
    protected $signature = 'mozia:cli-tokens:expire
                            {--days= : Expire every CLI token within this many days (0 = now); required}';

    protected $description = 'Make every mozia-cli token expire within the given number of days (0 = immediately)';

    public function handle(): int
    {
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        if ($days === false) {
            $this->error('--days must be a whole number of days, 0 or more (0 expires every CLI token now).');

            return self::FAILURE;
        }

        $changed = CliTokens::capExpiry($days);

        $this->info($days === 0
            ? "{$changed} CLI token(s) expired now."
            : "{$changed} CLI token(s) now expire within {$days} day(s).");

        return self::SUCCESS;
    }
}
