<?php

namespace App\Contracts;

use Modules\Apps\app\Models\App;

/**
 * Interface for quota checking and enforcement.
 * Core uses this for file upload and middleware; mozia-cloud provides real implementation.
 */
interface QuotaServiceInterface
{
    /**
     * Check if app can perform an operation. Returns null if allowed, or error info.
     *
     * @return array{metric: string, limit: int, current: int, soft?: bool}|null
     */
    public function checkQuota(App $app, string $operation): ?array;

    /**
     * Check storage quota for an incoming file upload (current + incoming bytes).
     * Returns null if allowed, or error info.
     *
     * @return array{metric: string, limit: int, current: int, soft?: bool}|null
     */
    public function checkStorageQuotaForUpload(App $app, int $incomingBytes): ?array;

    /**
     * Forget any cached current-storage calculation after a file mutation.
     */
    public function forgetStorageUsage(App $app): void;

    /**
     * Atomically reserve storage against the app's limit.
     *
     * `checkStorageQuotaForUpload()` is check-then-act: it reads a total and returns,
     * and two concurrent callers both read the same total and both proceed. Reproduced
     * on PostgreSQL with eight independent processes, each holding its own connection
     * and its own empty cache, against a 100 MB plan: all eight were admitted and
     * 134 MB was stored. A reservation answers the question and takes the space in one
     * indivisible step, so only the first caller can be told yes.
     *
     * `$token` is an idempotency key. Reserving twice under one token reserves once and
     * returns the same answer, so an internally retried upload cannot book the bytes
     * twice.
     *
     * Returns null when the reservation is granted, or the denial shape.
     *
     * @return array{metric: string, limit: int, current: int, soft?: bool}|null
     */
    public function reserveStorage(App $app, int $bytes, string $token): ?array;

    /**
     * Confirm that a reserved upload landed. Idempotent; an unknown token is a no-op.
     *
     * The reservation only has to hold the space until the `files` row exists, because
     * that row is what later reads count. Committing therefore retires the reservation
     * rather than moving a counter, which is why a missed delete cannot make usage
     * drift upwards.
     */
    public function commitStorageReservation(App $app, string $token): void;

    /**
     * Give reserved space back after a failed or abandoned upload.
     * Idempotent; an unknown token is a no-op.
     */
    public function releaseStorageReservation(App $app, string $token): void;

    /**
     * Authorize one record insert, atomically, from inside the inserting transaction.
     *
     * Records need no reservation the way storage does: a create is instantaneous, so
     * there is no window between taking the space and the row existing. What there *was*
     * is a window between asking and inserting -- the quota lived in middleware and the
     * insert in a service, and eight concurrent requests each read a count that did not
     * yet include the others. Reproduced on PostgreSQL: 10,007 live records on a 10,000
     * record plan.
     *
     * **This must be the first statement of the outermost transaction that performs the
     * insert.** It takes a per-app lock and re-counts, so a second caller waits and then
     * sees the first caller's row. Called outside a transaction it locks and releases
     * immediately and guarantees nothing. Called inside an *already open* transaction it
     * becomes a savepoint, and on an engine with snapshot isolation the count that
     * follows the lock can come from a read view older than the lock -- which admits
     * over the limit, silently. On PostgreSQL's READ COMMITTED, where this is the first
     * statement, the count is taken after the lock wait and is correct.
     *
     * Verified on PostgreSQL only. The same caveat as the storage reservation applies:
     * InnoDB's REPEATABLE READ has not been tested and is not claimed.
     *
     * Returns null when the insert may proceed, or the denial shape.
     *
     * @return array{metric: string, limit: int, current: int, soft?: bool}|null
     */
    public function guardRecordCreation(App $app): ?array;
}
