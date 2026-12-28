<?php

namespace App\Services\Auth;

use App\Utils\CacheKey;
use Illuminate\Support\Facades\Cache;

final class EmailChallenge
{
    public static function canDeliver(string $email, array $challenge, string $code): bool
    {
        $cached = Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', $email));
        if (!is_array($cached)) {
            // Only jobs created before this change may use legacy scalar challenges.
            return !isset($challenge['id']) && is_scalar($cached) && hash_equals((string) $cached, $code);
        }
        return hash_equals((string) ($cached['code'] ?? ''), $code)
            && (!isset($challenge['id']) || (
                hash_equals((string) ($cached['id'] ?? ''), $challenge['id'])
                && ($cached['purpose'] ?? null) === ($challenge['purpose'] ?? null)
            ));
    }

    public static function matches(string $email, string $purpose, string $value): bool
    {
        $cached = Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', $email));
        if (is_array($cached)) {
            if (($cached['purpose'] ?? null) !== $purpose) {
                return false;
            }
            $cached = $cached['code'] ?? null;
        }
        // Codes already in flight before the upgrade expire within five minutes.
        return (is_string($cached) || is_int($cached)) && hash_equals((string) $cached, $value);
    }
}
