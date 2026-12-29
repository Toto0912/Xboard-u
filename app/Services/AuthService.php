<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class AuthService
{
    private User $user;

    public function __construct(User $user)
    {
        $this->user = $user;
    }

    public const ADMIN_CAPTCHA_ABILITY = 'admin:captcha';

    public function generateAuthData(bool $adminCaptchaVerified = false): array
    {
        // Create a new Sanctum token with device info
        $token = $this->user->createToken(
            Str::random(20), // token name (device identifier)
            $this->user->is_admin && $adminCaptchaVerified ? ['*', self::ADMIN_CAPTCHA_ABILITY] : ['*'], // abilities
            now()->addYear() // expiration
        );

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
        return $this->user->tokens()->get()->filter(fn (PersonalAccessToken $token) => self::tokenIsCurrent($token))->values()->toArray();
    }

    public function removeSession(string $sessionId): bool
    {
        $this->user->tokens()->where('id', $sessionId)->delete();
        return true;
    }

    public function removeCurrentSession(): bool
    {
        $token = $this->user->currentAccessToken();
        if (!$token instanceof PersonalAccessToken) {
            return false;
        }
        // The current authenticated token is the only identifier accepted.
        $this->user->tokens()->whereKey($token->getKey())->delete();
        return true;
    }

    public function removeAllSessions(): bool
    {
        $this->user->tokens()->delete();
        return true;
    }

    public static function findUserByBearerToken(string $bearerToken): ?User
    {
        $token = trim(preg_replace('/^Bearer\s+/i', '', trim($bearerToken)));
        $accessToken = $token === '' ? null : PersonalAccessToken::findToken($token);
        if (!$accessToken || !self::tokenIsCurrent($accessToken)) {
            return null;
        }
        $user = $accessToken->tokenable;
        return $user instanceof User && !$user->banned ? $user->withAccessToken($accessToken) : null;
    }

    public static function tokenIsCurrent(PersonalAccessToken $accessToken): bool
    {
        $expiration = config('sanctum.expiration');
        return (!$accessToken->expires_at || $accessToken->expires_at->isFuture())
            && (!$expiration || $accessToken->created_at->gt(now()->subMinutes($expiration)));
    }

    /**
     * 解密认证数据
     *
     * @param string $authorization
     * @return array|null 用户数据或null
     */
    public static function decryptAuthData(string $authorization): ?array
    {
        $user = self::findUserByBearerToken($authorization);
        
        if (!$user) {
            return null;
        }
        
        return [
            'id' => $user->id,
            'email' => $user->email,
            'is_admin' => (bool)$user->is_admin,
            'is_staff' => (bool)$user->is_staff
        ];
    }
}
