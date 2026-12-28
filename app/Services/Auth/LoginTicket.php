<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Services\AuthService;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\PersonalAccessToken;

final class LoginTicket
{
    public static function issue(User $user, int $lifetime, string $method = 'email_link'): string
    {
        $code = Helper::guid();
        $token = $user->currentAccessToken();
        Cache::put(CacheKey::get('TEMP_TOKEN', $code), [
            'user' => $user->getKey(),
            'credential' => hash('sha256', (string) $user->getAuthPassword()),
            'email' => $user->email,
            'is_admin' => (bool) $user->is_admin,
            'is_staff' => (bool) $user->is_staff,
            'token' => $token instanceof PersonalAccessToken ? $token->getKey() : null,
            'method' => $method,
        ], $lifetime);

        return $code;
    }

    public static function canDeliver(string $code, bool $legacy = false): bool
    {
        $ticket = Cache::get(CacheKey::get('TEMP_TOKEN', $code));
        if (!is_array($ticket) || !isset($ticket['user'], $ticket['credential'])) {
            return false;
        }
        $user = User::find($ticket['user']);
        if (!$user || $user->banned || !self::matchesIdentity($ticket, $user)) {
            return false;
        }
        $latest = Cache::get('mail_login_latest:' . $user->id);
        return ($legacy && $latest === null) || (is_string($latest) && hash_equals($latest, $code));
    }

    public static function userForChallenge(string $code): ?User
    {
        $ticket = Cache::get(CacheKey::get('TEMP_TOKEN', $code));
        return is_array($ticket) && isset($ticket['user']) ? User::find($ticket['user']) : null;
    }

    public static function consume(string $code): ?User
    {
        return self::consumeTicket($code)['user'] ?? null;
    }

    public static function consumeTicket(string $code): ?array
    {
        $key = CacheKey::get('TEMP_TOKEN', $code);
        $ticket = Cache::lock($key . ':consume', 10)->get(fn () => Cache::pull($key));
        if (!is_array($ticket) || !isset($ticket['user'], $ticket['credential'])) {
            return null;
        }

        $user = User::whereKey($ticket['user'])->lockForUpdate()->first();
        if (!$user || $user->banned || !self::matchesIdentity($ticket, $user)) {
            return null;
        }
        // Superseded email links must not remain redeemable after a replacement was requested.
        if (($ticket['method'] ?? 'email_link') === 'email_link') {
            $latest = Cache::get('mail_login_latest:' . $user->id);
            if (is_string($latest) && !hash_equals($latest, $code)) {
                return null;
            }
        }
        if (isset($ticket['token'])) {
            $token = $user->tokens()->find($ticket['token']);
            if (!$token || !AuthService::tokenIsCurrent($token)) {
                return null;
            }
        }

        return ['user' => $user, 'method' => ($ticket['method'] ?? null) === 'quick_login' ? 'quick_login' : 'email_link'];
    }

    private static function matchesIdentity(array $ticket, User $user): bool
    {
        return hash_equals($ticket['credential'], hash('sha256', (string) $user->getAuthPassword()))
            && (!isset($ticket['email']) || $ticket['email'] === $user->email)
            && (!isset($ticket['is_admin']) || $ticket['is_admin'] === (bool) $user->is_admin)
            && (!isset($ticket['is_staff']) || $ticket['is_staff'] === (bool) $user->is_staff);
    }

    public static function redirectPath(?string $target): string
    {
        if (!$target || !preg_match('~^/?[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*/?(?:[?#][^\x00-\x20\\\\]*)?$~D', $target)) {
            return 'dashboard';
        }
        return $target;
    }

    public static function loginPath(string $code, ?string $target): string
    {
        return '/#/login?' . http_build_query(['verify' => $code, 'redirect' => self::redirectPath($target)], '', '&', PHP_QUERY_RFC3986);
    }
}
