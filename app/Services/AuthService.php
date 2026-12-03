<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class AuthService
{
    public const GOOGLE_TOKEN = 'google-login';

    private User $user;

    public function __construct(User $user)
    {
        $this->user = $user;
    }

    public function generateAuthData(?string $name = null): array
    {
        $request = request();
        $ip = filter_var($request->ip(), FILTER_VALIDATE_IP) ?: null;
        $agent = mb_substr(mb_scrub($request->userAgent() ?? '', 'UTF-8'), 0, 512, 'UTF-8');
        $token = DB::transaction(function () use ($name, $ip, $agent) {
            $token = $this->user->createToken($name ?? Str::random(20), ['*'], now()->addYear());
            $token->accessToken->forceFill(['ip' => $ip, 'ua' => $agent === '' ? null : $agent])->saveOrFail();
            return $token;
        });

        // Format token: remove ID prefix and add Bearer
        $tokenParts = explode('|', $token->plainTextToken);
        $formattedToken = 'Bearer ' . ($tokenParts[1] ?? $tokenParts[0]);

        return [
            'token' => $this->user->token,
            'auth_data' => $formattedToken,
            'is_admin' => $this->user->is_admin,
        ];
    }

    public function getSessions(): array
    {
        return $this->user->tokens()->orderByDesc('id')->limit(10)
            ->get(['id', 'ip', 'ua', 'created_at'])->map(fn (PersonalAccessToken $token) => [
                'id' => $token->id,
                'ip' => $token->ip,
                'ua' => $token->ua,
                'login_at' => $token->created_at?->timestamp,
            ])->all();
    }

    public function removeSession(string $sessionId): bool
    {
        $this->user->tokens()->where('id', $sessionId)->delete();
        return true;
    }

    public function removeAllSessions(): bool
    {
        $this->user->tokens()->delete();
        return true;
    }

    public static function findUserByBearerToken(string $bearerToken): ?User
    {
        $token = str_replace('Bearer ', '', $bearerToken);
        
        $accessToken = PersonalAccessToken::findToken($token);
        
        $tokenable = $accessToken?->tokenable;
        
        return $tokenable instanceof User ? $tokenable->withAccessToken($accessToken) : null;
    }

    /**
     * 解密认证数据
     *
     * @param string $authorization
     * @return array|null 用户数据或null
     */
    public static function decryptAuthData(string $authorization): ?array
    {
        $token = PersonalAccessToken::findToken(str_replace('Bearer ', '', $authorization));
        $user = $token?->tokenable;

        if (!$user instanceof User) {
            return null;
        }
        
        return [
            'id' => $user->id,
            'email' => $user->email,
            'is_admin' => $token->name !== self::GOOGLE_TOKEN && (bool)$user->is_admin,
            'is_staff' => $token->name !== self::GOOGLE_TOKEN && (bool)$user->is_staff
        ];
    }
}
