<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Models\UserLogin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use LogicException;

class IssueLoginCredential
{
    /**
     * First-party Nuxt requests use a server-side session; native clients keep
     * using revocable Sanctum personal access tokens.
     *
     * @return array{token: ?string, token_id: ?int}
     */
    public function issue(Request $request, User $user, string $loginType): array
    {
        $token = null;
        $tokenId = null;

        if ($request->header('X-Auth-Mode') === 'session') {
            if (! $request->hasSession()) {
                throw new LogicException('Session auth requires a stateful Sanctum request.');
            }

            Auth::guard('web')->login($user);
            $request->session()->regenerate();
        } else {
            $newToken = $user->createToken($request->userAgent());
            $accessToken = $newToken->accessToken ?? $newToken->token;
            $accessToken->ip = $request->ip();
            $accessToken->login_type = $loginType;
            $accessToken->save();
            $token = $newToken->plainTextToken;
            $tokenId = $accessToken->id;
        }

        UserLogin::create([
            'user_id' => $user->id,
            'device' => $request->header('User-Agent') ?? 'unknown',
            'ip_address' => $request->ip(),
            'token_id' => $tokenId,
            'logged_in_at' => now(),
            'login_type' => $loginType,
        ]);

        return ['token' => $token, 'token_id' => $tokenId];
    }
}
