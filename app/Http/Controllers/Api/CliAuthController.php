<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * CLI token authentication.
 *
 * Returns a Sanctum API token for use with mozia-cli and CI/CD, and revokes it.
 */
class CliAuthController extends Controller
{
    use ApiResponse;

    /**
     * Create a CLI token for the authenticated user.
     *
     * POST /api/cli/token
     * Body: { "email": "...", "password": "..." }
     */
    public function token(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::guard('web')->attempt($validated)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        $user = Auth::guard('web')->user();

        $user->tokens()->where('name', 'mozia-cli')->delete();

        $token = $user->createToken('mozia-cli')->plainTextToken;

        return $this->successResponse([
            'token' => $token,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ],
        ]);
    }

    /**
     * Revoke the mozia-cli token this request authenticated with.
     *
     * DELETE /api/cli/token (Authorization: Bearer <token>)
     *
     * Only the presented token is deleted; other sessions and app keys are untouched.
     * A request authenticated any other way (a dashboard session cookie) has no CLI
     * token to revoke and is refused rather than guessing which token was meant.
     */
    public function revoke(Request $request): JsonResponse
    {
        $token = $request->user()?->currentAccessToken();

        if (! $token instanceof PersonalAccessToken || $token->name !== 'mozia-cli') {
            return $this->forbiddenResponse('Only a mozia-cli token can be revoked here; send it as the bearer token.');
        }

        $token->delete();

        return $this->deletedResponse('CLI token revoked.');
    }
}
