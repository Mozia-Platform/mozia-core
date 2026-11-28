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
 * key and dashboard principals stay on the record policies and the Gate.
 *
 * Public keys never get here on update or delete: no public key type holds records.update
 * or records.delete (AppKeyCapabilityRegistry), so AuthenticateAppUser refuses them with
 * its 403 before the controller, the form request or -- once authentication runs before
 * route-model binding (F5 M1) -- the record lookup. Nothing here can tell them apart.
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
        );
    }

    /**
     * @throws AuthorizationException
     */
    protected function decide(callable $appUserCheck, string $ability, mixed $arguments): ?PrincipalDTO
    {
        $principal = request()->attributes->get('principal');
        abort_unless($principal instanceof PrincipalDTO, 401);

        if ($principal->isAppUser()) {
            if (! $appUserCheck($principal)) {
                abort(404);
            }

            return $principal;
        }

        Gate::authorize($ability, $arguments);

        return null;
    }
}
