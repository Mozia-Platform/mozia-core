<?php

namespace Modules\Apps\app\Http\Controllers;

use App\Http\Traits\ApiResponse;
use App\Support\PrincipalDTO;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Apps\app\Http\Requests\AppForgotPasswordRequest;
use Modules\Apps\app\Http\Requests\AppLoginRequest;
use Modules\Apps\app\Http\Requests\AppResetPasswordRequest;
use Modules\Apps\app\Http\Requests\AppSignupRequest;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppUser;
use Modules\Apps\app\Services\AppAuthService;
use Modules\Apps\app\Services\AppEmailVerificationService;

class AppAuthController extends Controller
{
    use ApiResponse;

    public function __construct(
        protected AppAuthService $authService,
        protected AppEmailVerificationService $emailVerificationService,
    ) {}

    /**
     * Sign up a user for an app.
     *
     * POST /api/apps/{app}/auth/signup
     */
    public function signup(AppSignupRequest $request, App $app): JsonResponse
    {
        $result = $this->authService->signup($app, $request->validated());

        $response = [
            'user' => [
                'id' => $result['user']->id,
                'name' => $result['user']->name,
                'email' => $result['user']->email,
                'email_verified_at' => $result['user']->email_verified_at?->toISOString(),
            ],
            'session_token' => $result['session_token'],
            'session' => [
                'id' => $result['session']->id,
                'expires_at' => $result['session']->expires_at?->toISOString(),
            ],
        ];

        if ($result['installation']) {
            $response['installation'] = [
                'id' => $result['installation']->id,
                'device_type' => $result['installation']->device_type,
            ];
        }

        return response()->json([
            'success' => true,
            'data' => $response,
            'message' => 'Account created successfully.',
        ], 201);
    }

    /**
     * Log in a user for an app.
     *
     * POST /api/apps/{app}/auth/login
     */
    public function login(AppLoginRequest $request, App $app): JsonResponse
    {
        $result = $this->authService->login($app, $request->validated());

        $response = [
            'user' => [
                'id' => $result['user']->id,
                'name' => $result['user']->name,
                'email' => $result['user']->email,
                'email_verified_at' => $result['user']->email_verified_at?->toISOString(),
            ],
            'session_token' => $result['session_token'],
            'session' => [
                'id' => $result['session']->id,
                'expires_at' => $result['session']->expires_at?->toISOString(),
            ],
        ];

        if ($result['installation']) {
            $response['installation'] = [
                'id' => $result['installation']->id,
                'device_type' => $result['installation']->device_type,
            ];
        }

        return response()->json([
            'success' => true,
            'data' => $response,
            'message' => 'Logged in successfully.',
        ]);
    }

    /**
     * Log out the current user from an app.
     *
     * POST /api/apps/{app}/auth/logout
     */
    public function logout(Request $request, App $app): JsonResponse
    {
        $sessionToken = $request->header('X-Mozia-Session-Token', $request->input('session_token'));
        $deleteInstallation = $request->boolean('delete_installation', false);

        $this->authService->logoutCurrentUser($app, $sessionToken, $deleteInstallation);

        return response()->json([
            'success' => true,
            'message' => 'Logged out successfully.',
        ]);
    }

    /**
     * Initiate forgot-password flow for an app user.
     *
     * POST /api/apps/{app}/auth/forgot-password
     */
    public function forgotPassword(AppForgotPasswordRequest $request, App $app): JsonResponse
    {
        $result = $this->authService->forgotPassword(
            $app,
            $request->validated('email'),
        );

        return response()->json([
            'success' => $result['success'],
            'message' => $result['message'],
        ]);
    }

    /**
     * Reset password for an app user (requires token).
     *
     * POST /api/apps/{app}/auth/reset-password
     */
    public function resetPassword(AppResetPasswordRequest $request, App $app): JsonResponse
    {
        $success = $this->authService->resetPassword(
            $app,
            $request->validated('email'),
            $request->validated('password'),
            $request->validated('token'),
        );

        if (! $success) {
            return $this->errorResponse(
                'Invalid or expired reset token.',
                status: 422,
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Password reset successfully. All sessions have been revoked.',
        ]);
    }

    /**
     * Get the currently authenticated app user's info.
     *
     * GET /api/apps/{app}/auth/me
     */
    public function me(Request $request, App $app): JsonResponse
    {
        /** @var PrincipalDTO|null $principal */
        $principal = $request->attributes->get('principal');

        if (! $principal || $principal->type !== 'app_user' || ! $principal->appUserId) {
            return $this->forbiddenResponse('Not authenticated as an app user.');
        }

        $appUser = AppUser::query()
            ->where('id', $principal->appUserId)
            ->where('app_id', $app->id)
            ->first();

        if (! $appUser) {
            return $this->notFoundResponse('App user not found.');
        }

        return response()->json([
            'success' => true,
            'data' => [
                'user' => [
                    'id' => $appUser->id,
                    'name' => $appUser->name,
                    'email' => $appUser->email,
                    'email_verified_at' => $appUser->email_verified_at?->toISOString(),
                ],
            ],
        ]);
    }

    /**
     * Verify app user email with token.
     *
     * POST /api/apps/{app}/auth/verify-email
     */
    public function verifyEmail(Request $request, App $app): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'token' => 'required|string',
        ]);

        $success = $this->emailVerificationService->verify(
            $app,
            $validated['email'],
            $validated['token'],
        );

        if (! $success) {
            return $this->errorResponse('Invalid or expired verification token.', status: 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Email verified successfully.',
        ]);
    }

    /**
     * Resend verification email for an app user.
     *
     * POST /api/apps/{app}/auth/resend-verification
     *
     * A3: one answer for an unknown address, a verified one and an unverified one. The
     * route is unauthenticated, and three different messages told anyone which addresses
     * are registered in the app and which of them are verified -- the very thing
     * forgot-password's generic answer is there to hide. Only an unverified account is
     * sent a link, as before.
     */
    public function resendVerification(Request $request, App $app): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email',
        ]);

        $appUser = AppUser::query()
            ->where('app_id', $app->id)
            ->where('email', $validated['email'])
            ->first();

        if ($appUser && ! $appUser->email_verified_at) {
            $this->emailVerificationService->createAndSend($app, $appUser);
        }

        return response()->json([
            'success' => true,
            'message' => 'If an unverified account with that email exists, a verification link has been sent.',
        ]);
    }

    /**
     * Social login (Google). Create or log in app user via OAuth.
     *
     * POST /api/apps/{app}/auth/social-login
     * Body: { "provider": "google", "access_token": "..." } or { "provider": "google", "id_token": "..." }
     */
    public function socialLogin(Request $request, App $app): JsonResponse
    {
        $validated = $request->validate([
            'provider' => 'required|string|in:google',
            'access_token' => 'required_without:id_token|string',
            'id_token' => 'required_without:access_token|string',
        ]);

        if (! config('services.google.client_id')) {
            return $this->errorResponse('Google OAuth is not configured.', status: 503);
        }

        $socialUser = $this->authService->socialLogin($app, $validated);

        if (! $socialUser) {
            return $this->errorResponse('Invalid or expired OAuth token.', status: 422);
        }

        $result = $this->authService->createAuthSession($app, $socialUser, $request->input('device_info'));

        $response = [
            'user' => [
                'id' => $result['user']->id,
                'name' => $result['user']->name,
                'email' => $result['user']->email,
                'email_verified_at' => $result['user']->email_verified_at?->toISOString(),
            ],
            'session_token' => $result['session_token'],
            'session' => [
                'id' => $result['session']->id,
                'expires_at' => $result['session']->expires_at?->toISOString(),
            ],
        ];

        if ($result['installation']) {
            $response['installation'] = [
                'id' => $result['installation']->id,
                'device_type' => $result['installation']->device_type,
            ];
        }

        return response()->json([
            'success' => true,
            'data' => $response,
            'message' => 'Logged in successfully.',
        ]);
    }
}
