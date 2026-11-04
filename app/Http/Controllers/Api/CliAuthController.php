<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * CLI token authentication.
 *
 * Returns a Sanctum API token for use with mozia-cli and CI/CD.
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
}
