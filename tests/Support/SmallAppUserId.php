<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppUser;

/**
 * An app user whose id is small enough to be a JSON list index.
 *
 * Field-map fixtures name a subject by list position (`app_users: [null, ..., ["salary"]]`),
 * a list as long as the id. On MySQL and MariaDB AUTO_INCREMENT never goes back, and tests
 * that insert explicit ids in the millions push every later id there: one such list became
 * a 39 MB INSERT on MariaDB ("server has gone away", 2006) and drove the MySQL Pest process
 * out of memory (F1). The user is created as usual and, when its id is above the limit,
 * moved to the smallest free id; nothing references it yet. On PostgreSQL the sequence is
 * not moved by the update, so later inserts keep their own, higher ids.
 */
final class SmallAppUserId
{
    public const LIMIT = 1000;

    public static function create(App $app, array $attributes = []): AppUser
    {
        $user = AppUser::factory()->create(['app_id' => $app->id, ...$attributes]);

        if ($user->id <= self::LIMIT) {
            return $user;
        }

        $taken = DB::table('app_users')->where('id', '<=', self::LIMIT)->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)->flip();

        for ($id = 1; $id <= self::LIMIT; $id++) {
            if (! $taken->has($id)) {
                DB::table('app_users')->where('id', $user->id)->update(['id' => $id]);

                return AppUser::query()->findOrFail($id);
            }
        }

        throw new \RuntimeException('No app user id up to '.self::LIMIT.' is free for a list-index fixture.');
    }
}
