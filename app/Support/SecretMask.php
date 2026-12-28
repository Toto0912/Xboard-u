<?php

namespace App\Support;

final class SecretMask
{
    public const MASK = '********';

    /**
     * Keys that must never be returned in clear text by admin read endpoints.
     */
    public const SENSITIVE_KEYS = [
        'server_token',
        'email_password',
        'telegram_bot_token',
        'recaptcha_key',
        'recaptcha_v3_secret_key',
        'turnstile_secret_key',
    ];

    public static function isMasked(mixed $value): bool
    {
        return is_string($value) && trim($value) === self::MASK;
    }

    public static function mask(mixed $value): mixed
    {
        if (!is_string($value) && !is_numeric($value)) {
            return $value;
        }
        return trim((string) $value) === '' ? '' : self::MASK;
    }

    public static function maskIfSensitive(string $key, mixed $value): mixed
    {
        return self::isSensitiveKey($key) ? self::mask($value) : $value;
    }

    public static function isSensitiveKey(string $key): bool
    {
        return in_array($key, self::SENSITIVE_KEYS, true)
            || (bool) preg_match('/(?:^|_)(?:key|secret|password|token|api_key|private_key)(?:$|_)/i', $key)
            || (bool) preg_match('/(?:secret|password|api_key|private_key|token)$/i', $key);
    }

    public static function maskConfig(array $config): array
    {
        foreach ($config as $key => $value) {
            if (is_string($key)) {
                $config[$key] = self::maskIfSensitive($key, $value);
            }
        }
        return $config;
    }
}
