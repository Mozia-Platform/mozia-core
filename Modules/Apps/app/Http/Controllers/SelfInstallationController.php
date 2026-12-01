<?php

namespace Modules\Apps\app\Http\Controllers;

use App\Http\Traits\ApiResponse;
use App\Support\PrincipalDTO;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Apps\app\Exceptions\InstallationOwnershipConflictException;
use Modules\Apps\app\Http\Requests\StoreSelfInstallationRequest;
use Modules\Apps\app\Http\Requests\UpdateSelfInstallationRequest;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Services\InstallationService;
use Modules\Apps\app\Transformers\InstallationResource;

/**
 * B2.1: self-service device installation management for an AUTHENTICATED APP USER (session).
 *
 * This lets a mobile client register and maintain its own push installation without a server key
 * and without the broad `installations.*` capabilities — those stay on the server/dashboard
 * endpoints. Every operation here is scoped to the caller's authenticated session:
 *
 *  - The owner is the session's app user, never a body `app_user_id`.
 *  - The installation acted on is the one bound to THIS session (`app_session_id`), never one named
 *    by a client-supplied id or by a bare device token — so knowing another device's token or id
 *    grants no access, and ownership cannot be transferred.
 *  - Tokens are returned masked (InstallationResource / AUTH-04); no other user's token is exposed.
 *  - Multi-device is preserved: each device has its own session, hence its own installation.
 *
 * The route group accepts keys and dashboard sessions too (it is the shared app-auth group), so
 * this controller explicitly requires an app-user SESSION and rejects every other principal.
 */
class SelfInstallationController extends Controller
{
    use ApiResponse;

    public function __construct(
        protected InstallationService $installationService,
    ) {}

    /** POST /api/apps/{app}/me/installation — register or re-register the caller's device. */
    public function store(StoreSelfInstallationRequest $request, App $app): JsonResponse
    {
        $session = $this->requireSession($request);

        // Owner and session come from the authenticated session; the body only carries the token
        // and non-identifying metadata. A token already owned by a DIFFERENT app user is never
        // transferred by possession — registration throws, and we answer 409 instead of silently
        // stealing that device. Account switching on a shared device works through the prior user's
        // logout (which detaches/removes the installation) followed by this registration.
        try {
            $installation = $this->installationService->register(
                $app,
                $request->validated(),
                (int) $session->app_user_id,
                (int) $session->id,
            );
        } catch (InstallationOwnershipConflictException $e) {
            return $this->errorResponse($e->getMessage(), [], 409, InstallationOwnershipConflictException::ERROR_CODE);
        }

        return $this->createdResponse(new InstallationResource($installation));
    }

    /** PATCH /api/apps/{app}/me/installation — rotate token and/or update metadata, in place. */
    public function update(UpdateSelfInstallationRequest $request, App $app): JsonResponse
    {
        $session = $this->requireSession($request);

        $installation = $this->installationService->currentForSession($app, (int) $session->id);
        if ($installation === null) {
            return $this->notFoundResponse('No installation is registered for this session.');
        }

        $data = $request->validated();

        if (array_key_exists('device_token', $data) && $data['device_token'] !== (string) $installation->device_token) {
            try {
                $this->installationService->rotateToken($installation, (string) $data['device_token']);
            } catch (\Illuminate\Database\QueryException) {
                // (app_id, device_token) is unique: the new token already names another device. We
                // never steal it — the caller rotates only its own device's token.
                return $this->errorResponse('That device token is already registered to another device.', [], 409, 'INSTALLATION_TOKEN_CONFLICT');
            }
        }

        $metadata = array_intersect_key($data, array_flip(['device_type', 'app_version', 'locale', 'push_type']));
        if ($metadata !== []) {
            $this->installationService->updateMetadata($installation, $metadata);
        }

        return $this->successResponse(new InstallationResource($installation->fresh()));
    }

    /** DELETE /api/apps/{app}/me/installation — remove the caller's own device installation. */
    public function destroy(Request $request, App $app): JsonResponse
    {
        $session = $this->requireSession($request);

        $installation = $this->installationService->currentForSession($app, (int) $session->id);
        if ($installation === null) {
            return $this->deletedResponse('No installation to remove.');
        }

        $this->installationService->delete($installation);

        return $this->deletedResponse('Installation removed.');
    }

    /**
     * Require a valid app-user session. The shared app-auth group also admits app keys and
     * dashboard sessions; those must NOT manage an end user's device here (they have the
     * server/dashboard endpoints), so anything but an app-user session is refused.
     */
    private function requireSession(Request $request): AppSession
    {
        $session = $request->attributes->get('mozia_session');
        $principal = $request->attributes->get('principal');

        abort_unless(
            $session instanceof AppSession
                && $principal instanceof PrincipalDTO
                && $principal->isAppUser(),
            403,
            'This operation requires an app-user session.',
        );

        return $session;
    }
}
