<?php

namespace Modules\Records\app\Support;

use App\Support\PrincipalDTO;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Services\RecordAuthorizationService;

/**
 * The authorization decision for record writes, shared by the controller and the form
 * requests (F6).
 *
 * A form request validates before the controller runs, so a caller the controller would
 * refuse still reached the body rules: an outsider's invalid PUT answered 422 for an
 * existing record and 404 for a missing id, which told them which ids exist. The form
 * request now asks this first, and the controller asks it again, so the decision is made
 * once, in one place, before anything looks at the payload.
 *
 * The decision itself is the controller's: app users go through RecordAuthorizationService
 * and are refused with 404 (a 403 confirms an id the listing route deliberately hides);
 * key and dashboard principals stay on the record policies and the Gate. One exception: a
 * public key refused a write on a record it cannot read gets 404, not 403 -- see decide().
 */
class RecordWriteAuthorizer
{
    public function __construct(
        protected RecordAuthorizationService $recordAuthorization,
    ) {}

    /**
     * Returns the app-user principal, or null for key and dashboard principals.
     *
     * @throws AuthorizationException
     */
    public function authorizeCreate(App $app, Collection $collection): ?PrincipalDTO
    {
        return $this->decide(
            fn (PrincipalDTO $principal): bool => $this->recordAuthorization->canCreate($principal, $app, $collection),
            'create',
            [Record::class, $app],
        );
    }

    /**
     * Returns the app-user principal, or null for key and dashboard principals.
     *
     * @throws AuthorizationException
     */
    public function authorizeUpdate(App $app, Collection $collection, Record $record): ?PrincipalDTO
    {
        return $this->decide(
            fn (PrincipalDTO $principal): bool => $this->recordAuthorization->canUpdate($principal, $app, $collection, $record),
            'update',
            $record,
            fn (PrincipalDTO $principal): bool => $this->recordAuthorization->canKeyRead($principal, $app, $collection, $record),
        );
    }

    /**
     * Returns the app-user principal, or null for key and dashboard principals.
     *
     * @throws AuthorizationException
     */
    public function authorizeDelete(App $app, Collection $collection, Record $record): ?PrincipalDTO
    {
        return $this->decide(
            fn (PrincipalDTO $principal): bool => $this->recordAuthorization->canDelete($principal, $app, $collection, $record),
            'delete',
            $record,
            fn (PrincipalDTO $principal): bool => $this->recordAuthorization->canKeyRead($principal, $app, $collection, $record),
        );
    }

    /**
     * $publicKeyMayRead is given on routes that name a record. Public keys never write, so
     * the Gate refuses them everywhere -- but the 403 came only for ids that exist; a
     * missing id is a 404 from route binding. A key extracted from a client could map
     * which ids exist in collections it may not read. When the key cannot read the record
     * either, it now gets that same 404. Where it can read the record (show would return
     * it), the 403 tells it nothing new and stays, as FIX-02 documents it.
     *
     * @throws AuthorizationException
     */
    protected function decide(
        callable $appUserCheck,
        string $ability,
        mixed $arguments,
        ?callable $publicKeyMayRead = null,
    ): ?PrincipalDTO {
        $principal = request()->attributes->get('principal');
        abort_unless($principal instanceof PrincipalDTO, 401);

        if ($principal->isAppUser()) {
            if (! $appUserCheck($principal)) {
                abort(404);
            }

            return $principal;
        }

        try {
            Gate::authorize($ability, $arguments);
        } catch (AuthorizationException $denied) {
            if ($publicKeyMayRead !== null && $principal->isPublicKey() && ! $publicKeyMayRead($principal)) {
                abort(404);
            }

            throw $denied;
        }

        return null;
    }
}
