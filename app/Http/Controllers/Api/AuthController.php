<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\RegisterUserRequest;
use App\Models\User;
use App\Services\ExternalBranchResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(RegisterUserRequest $request)
    {
        $data = $request->validated();
        $profile = $data['profile'] ?? [];
        $deviceName = $data['device_name'] ?? 'api';
        unset($data['profile'], $data['device_name']);

        $user = DB::transaction(function () use ($data, $profile) {
            $user = User::create([
                ...$data,
                'role' => User::ROLE_VIEWER,
                'is_active' => true,
            ]);
            $user->profile()->create($profile);

            return $user;
        });

        return response()->json([
            'token' => $user->createToken($deviceName)->plainTextToken,
            'user' => $user->load('profile'),
        ], 201);
    }

    public function login(Request $request)
    {
        $data = $request->validate([
            'login' => ['nullable', 'string', 'required_without:email'],
            'email' => ['nullable', 'email', 'required_without:login'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);
        $login = $data['login'] ?? $data['email'];
        $user = User::where('email', $login)->orWhere('username', $login)->first();
        if (! $user || ! $user->is_active || ! Hash::check($data['password'], $user->password)) {
            $credentialField = isset($data['login']) ? 'login' : 'email';
            throw ValidationException::withMessages([$credentialField => 'The provided credentials are incorrect.']);
        }

        $user->forceFill(['last_login_at' => now()])->save();

        return response()->json(['token' => $user->createToken($data['device_name'] ?? 'api')->plainTextToken, 'user' => $user->load('profile')]);
    }

    public function exchangeBakingStoreSession(Request $request, ExternalBranchResolver $branches)
    {
        $bakingStoreToken = $request->bearerToken();
        if (! $bakingStoreToken || strlen($bakingStoreToken) > 2048) {
            throw ValidationException::withMessages([
                'token' => 'A valid Baking Store bearer token is required.',
            ]);
        }

        $integration = $branches->integrationFromHeaders($request);
        $apiUrl = $integration
            ? trim((string) $integration->api_base_url)
            : trim((string) config('services.bakingstore.api_url'));

        if ($apiUrl === '') {
            return response()->json([
                'message' => 'Baking Store authentication is not configured for this branch.',
            ], 503);
        }

        try {
            $response = Http::acceptJson()
                ->withToken($bakingStoreToken)
                ->timeout(5)
                ->get(rtrim($apiUrl, '/').'/user');
        } catch (ConnectionException) {
            return response()->json([
                'message' => 'Baking Store authentication is temporarily unavailable.',
            ], 503);
        }

        if ($response->unauthorized() || $response->forbidden()) {
            return response()->json([
                'message' => 'Your Baking Store session is no longer valid.',
            ], 401);
        }

        if (! $response->successful()) {
            return response()->json([
                'message' => 'Baking Store authentication is temporarily unavailable.',
            ], 503);
        }

        $bakingStoreUser = $response->json();
        $email = mb_strtolower(trim((string) ($bakingStoreUser['email'] ?? '')));

        if ($email === '') {
            return response()->json([
                'message' => 'The Baking Store session did not include a user email.',
            ], 502);
        }

        if (array_key_exists('status', $bakingStoreUser) && (int) $bakingStoreUser['status'] !== 0) {
            return response()->json([
                'message' => 'Your Baking Store account is inactive.',
            ], 403);
        }

        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();

        if (! $user) {
            $user = DB::transaction(function () use ($bakingStoreUser, $email) {
                return User::firstOrCreate(
                    ['email' => $email],
                    [
                        'name' => trim((string) ($bakingStoreUser['name'] ?? '')) ?: $email,
                        'username' => 'bakingstore.'.substr(hash('sha256', $email), 0, 16),
                        'password' => Str::random(64),
                        'role' => User::ROLE_VIEWER,
                        'is_active' => true,
                    ],
                );
            });
        }

        if (! $user->is_active) {
            return response()->json([
                'message' => 'The linked Central Accounting user is inactive.',
            ], 403);
        }

        $user->forceFill(['last_login_at' => now()])->save();

        return response()->json([
            'token' => $user->createToken('bakingstore-frontend')->plainTextToken,
            'user' => $user->load('profile'),
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->noContent();
    }
}
