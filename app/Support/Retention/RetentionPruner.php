<?php

namespace App\Support\Retention;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * REL-07B: bounded, app-scoped deletion of rows that have outlived their purpose.
 *
 * Only categories whose rows are disposable by nature are here: operational request logs
 * past their retention period, and app sessions and one-time app tokens past their own
 * expiry. Record version history and analytics are product data, not logs, and are not
 * prunable at all without an owner-approved policy.
 *
 * Every deletion is per app and per batch: the batch's ids are selected first
 * (`SELECT id ... ORDER BY id LIMIT n`), then deleted by that list, each batch its own
 * statement. A run that is interrupted keeps the batches it committed and loses nothing
 * else; the next run picks up where it stopped. The cutoff is fixed by the caller once per
 * run, so rows that age past it mid-run wait for the next one.
 *
 * The batch is not one `DELETE ... WHERE id IN (SELECT id ... LIMIT n)`: MySQL and MariaDB
 * refuse `LIMIT` in an `IN` subquery (1235) and a subquery on the table being deleted from
 * (1093). Selecting first works on every engine and deletes the same rows (Core 1.2.0, P1).
 */
class RetentionPruner
{
    /**
     * What may be pruned, and on what condition.
     *
     * `setting` names the config key under `mozia.retention` that holds the period; a null
     * setting means "no policy", and the category is left alone. `unit` is the setting's unit
     * and `minimum` its smallest accepted value, so a typo cannot become "delete everything".
     *
     * @var array<string, array{table: string, column: string, scope: string, setting: string, unit: string, minimum: int, kind: string}>
     */
    public const CATEGORIES = [
        'api_request_logs' => [
            'table' => 'api_request_logs',
            'column' => 'created_at',
            'scope' => 'app_id',
            'setting' => 'api_request_logs_days',
            'unit' => 'days',
            'minimum' => 1,
            'kind' => 'operational log',
        ],
        'app_sessions' => [
            'table' => 'app_sessions',
            'column' => 'expires_at',
            'scope' => 'app_id',
            'setting' => 'expired_app_sessions_grace_days',
            'unit' => 'days',
            'minimum' => 0,
            'kind' => 'expired session',
        ],
        'app_email_verifications' => [
            'table' => 'app_email_verifications',
            'column' => 'expires_at',
            'scope' => 'app_user_id',
            'setting' => 'expired_app_tokens_grace_days',
            'unit' => 'days',
            'minimum' => 0,
            'kind' => 'expired one-time token',
        ],
        'app_password_resets' => [
            'table' => 'app_password_resets',
            'column' => 'expires_at',
            'scope' => 'app_user_id',
            'setting' => 'expired_app_tokens_grace_days',
            'unit' => 'days',
            'minimum' => 0,
            'kind' => 'expired one-time token',
        ],
    ];

    /**
     * The configured period for a category: null when no policy is set.
     *
     * @throws InvalidArgumentException when the setting is not a whole number at least the minimum
     */
    public function period(string $category): ?int
    {
        $definition = $this->definition($category);
        $value = config("mozia.retention.{$definition['setting']}");

        if ($value === null || $value === '') {
            return null;
        }

        if (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < $definition['minimum']) {
            throw new InvalidArgumentException(sprintf(
                'mozia.retention.%s must be a whole number of %s, at least %d.',
                $definition['setting'], $definition['unit'], $definition['minimum'],
            ));
        }

        return (int) $value;
    }

    /**
     * Rows older than this are eligible. Computed from `$now` so one run uses one cutoff.
     */
    public function cutoff(int $period, CarbonImmutable $now): CarbonImmutable
    {
        return $now->subDays($period);
    }

    public function candidates(string $category, int $appId, CarbonImmutable $cutoff): int
    {
        return $this->eligible($category, $appId, $cutoff)->count();
    }

    /**
     * Delete at most `$limit` eligible rows of one app, oldest ids first. Returns how many.
     */
    public function pruneBatch(string $category, int $appId, CarbonImmutable $cutoff, int $limit): int
    {
        $ids = $this->eligible($category, $appId, $cutoff)->orderBy('id')->limit(max(1, $limit))->pluck('id')->all();

        if ($ids === []) {
            return 0;
        }

        // The eligibility condition goes with the ids: a row that stopped being eligible
        // between the two statements is kept. Only rows eligible when the delete runs go.
        return $this->eligible($category, $appId, $cutoff)->whereIn('id', $ids)->delete();
    }

    /**
     * Prune one app's rows of one category, in batches, up to a bound.
     *
     * @return array{deleted: int, remaining: int}
     */
    public function prune(string $category, int $appId, CarbonImmutable $cutoff, int $batchSize, int $maxBatches): array
    {
        $deleted = 0;

        for ($batch = 0; $batch < $maxBatches; $batch++) {
            $removed = $this->pruneBatch($category, $appId, $cutoff, $batchSize);
            $deleted += $removed;

            if ($removed < $batchSize) {
                break;
            }
        }

        return ['deleted' => $deleted, 'remaining' => $this->candidates($category, $appId, $cutoff)];
    }

    /**
     * @return array{table: string, column: string, scope: string, setting: string, unit: string, minimum: int, kind: string}
     */
    public function definition(string $category): array
    {
        return self::CATEGORIES[$category] ?? throw new InvalidArgumentException("Unknown retention category '{$category}'.");
    }

    protected function eligible(string $category, int $appId, CarbonImmutable $cutoff): Builder
    {
        $definition = $this->definition($category);
        $query = DB::table($definition['table'])
            ->whereNotNull($definition['column'])
            ->where($definition['column'], '<', $cutoff);

        // Tokens carry no app_id; they belong to an app through their app user.
        return $definition['scope'] === 'app_id'
            ? $query->where('app_id', $appId)
            : $query->whereIn('app_user_id', DB::table('app_users')->select('id')->where('app_id', $appId));
    }
}
