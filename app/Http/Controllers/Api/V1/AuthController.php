<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\LoginRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    /**
     * Exchange an e-mail address and password for a Sanctum API token.
     *
     * Unknown e-mail addresses and wrong passwords produce the same response.
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $user = User::query()->where('email', $request->normalizedEmail())->first();
        $password = $request->string('password')->toString();

        if ($user === null) {
            // Spend the same hashing time as a real check to avoid revealing which e-mails exist.
            Hash::make($password);

            throw $this->invalidCredentials();
        }

        if (! Hash::check($password, $user->password)) {
            throw $this->invalidCredentials();
        }

        if (Hash::needsRehash($user->password)) {
            $user->forceFill(['password' => $password])->save();
        }

        $token = $user->createToken($request->deviceName());

        return response()->json([
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'user' => new UserResource($user),
        ]);
    }

    /**
     * Return the user who owns the current token.
     */
    public function user(Request $request): UserResource
    {
        return new UserResource($request->user());
    }

    /**
     * Revoke only the token used for this request.
     */
    public function logout(Request $request): Response
    {
        $token = $request->user()->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->noContent();
    }

    /**
     * The single, generic failure used for every credential mismatch.
     */
    private function invalidCredentials(): ValidationException
    {
        return ValidationException::withMessages([
            'email' => __('auth.failed'),
        ]);
    }
}
