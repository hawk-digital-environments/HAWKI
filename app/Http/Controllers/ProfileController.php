<?php

namespace App\Http\Controllers;

use App\Services\Frontend\Config\SecurityConfig;
use App\Services\Profile\ApiTokenService;
use App\Services\Profile\PasskeyService;
use App\Services\Profile\ProfileService;
use App\Services\Profile\Values\PasskeyBackupSecret;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;


class ProfileController extends Controller
{

    // SECTION: PROFILE INFORMATION
    public function update(Request $request, ProfileService $profileService): JsonResponse
    {

        $validatedData = $request->validate([
            'displayName' => 'string|max:20',
            'bio' => 'string|max:255',
        ]);

        $profileService->update($validatedData);
        return response()->json([
            'success' => true,
            'response' => 'User information updated'
        ]);
    }

    public function uploadAvatar(Request $request, ProfileService $profileService): JsonResponse
    {
        $validatedData = $request->validate([
            'image' => 'required|file|max:20480'
        ]);
        $url = $profileService->assignAvatar($validatedData['image']);
        return response()->json([
            'success' => true,
            'url' => $url
        ]);
    }


    public function requestProfileReset(ProfileService $profileService): JsonResponse|RedirectResponse
    {
        $profileService->resetProfile();
        return response()->json([
            'success' => true,
            'redirectUri' => '/register'
        ]);
    }

    /**
     * @deprecated This method is deprecated and will be removed in HAWKI v3. There will be no replacement.
     */
    public function validatePasskey(Request $request, SecurityConfig $securityConfig)
    {
        $request->validate([
            'passkey' => 'string',
        ]);
        $passkey = (string)$request->input('passkey', '');


        // Validate that passkey is not empty
        if (empty($passkey)) {
            return response()->json([
                'success' => false,
                'message' => 'Passkey cannot be empty'
            ]);
        }

        // Validate passkey pattern using the same regex as frontend
        if ($securityConfig->passkeyRestrictCharacters
            && !preg_match('/^[A-Za-z0-9!@#$%^&*()_+-]+$/', $passkey)) {
            return response()->json([
                'success' => false,
                'message' => 'Passkey contains invalid characters'
            ]);
        }

        // Additional validation checks could be added here
        // For example, minimum length requirements
        if (strlen($passkey) < 8) {
            return response()->json([
                'success' => false,
                'message' => 'Passkey must be at least 8 characters long'
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Passkey is valid'
        ]);
    }


    // SECTION: PASSKEY BACKUP
    public function backupPassKey(Request $request, PasskeyService $passkeyService): JsonResponse
    {

        $validatedData = $request->validate([
            'cipherText' => 'required|string',
            'tag' => 'required|string',
            'iv' => 'required|string',
        ]);

        // The legacy flow backs up the passkey of whoever is logged in — the service used to read
        // that from the session itself, it is now passed in explicitly.
        $passkeyService->backupPassKey($this->backupOwner($request), PasskeyBackupSecret::fromArray($validatedData));

        return response()->json([
            'success' => true,
            'message' => 'Backup Successfull!',
        ]);


    }

    public function requestPasskeyBackup(Request $request, PasskeyService $passkeyService): JsonResponse
    {

        $backup = $passkeyService->retrievePasskeyBackup($this->backupOwner($request));
        if ($backup === null) {
            abort(404, 'No passkey backup found for user');
        }

        return response()->json([
            'success' => true,
            'passkeyBackup' => $backup->toArray(),
        ]);
    }

    private function backupOwner(Request $request): string
    {
        $actor = $request->user() ?? $request->getUserContext()->getRegisteringUser();
        if ($actor === null) {
            abort(403, 'No authenticated backup owner.');
        }

        return $actor->username;
    }

    // SECTION: API TOKENS

    public function requestApiToken(Request $request, ApiTokenService $apiTokenService): JsonResponse
    {
        $validatedData = $request->validate([
            'name' => 'required|string|max:16',
        ]);
        try {
            $token = $apiTokenService->createApiToken($validatedData['name']);
            // Return a JSON response with the new token
            return response()->json([
                'success' => true,
                'token' => $token->plainTextToken,
                'name' => $token->accessToken->name,
                'id' => $token->accessToken->id,
            ]);
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            throw $e;
        }
    }


    public function fetchTokenList(ApiTokenService $apiTokenService): JsonResponse
    {
        $tokenList = $apiTokenService->fetchTokenList();
        // Return a JSON response with the token data
        return response()->json([
            'success' => true,
            'tokens' => $tokenList,
        ]);
    }


    public function revokeToken(Request $request, ApiTokenService $apiTokenService): JsonResponse
    {
        // Validate request data with appropriate rules
        $validatedData = $request->validate([
            'tokenId' => 'required|integer',
        ]);

        $apiTokenService->revokeToken($validatedData['tokenId']);

        return response()->json([
            'success' => true,
            'message' => 'Token revoked successfully.',
        ]);
    }
}
