<?php

namespace App\Services\Auth;

/** Per-recipient, per-IP and shared limits for unauthenticated authentication mail. */
final class MailSendBudget
{
    public static function reserve(string $email, ?string $ip): bool
    {
        $limits = [
            ['auth-mail:email:' . hash('sha256', $email), (int) admin_setting('auth_mail_daily_per_email', 10), 86400],
            ['auth-mail:ip:' . hash('sha256', $ip ?? 'unknown'), (int) admin_setting('auth_mail_hourly_per_ip', 20), 3600],
            ['auth-mail:global', (int) admin_setting('auth_mail_hourly_global', 1000), 3600],
        ];
        $reserved = [];
        foreach ($limits as [$key, $limit, $seconds]) {
            if ($limit <= 0) {
                continue;
            }
            if (!AttemptBudget::reserve($key, $limit, $seconds)) {
                foreach ($reserved as $previous) {
                    AttemptBudget::release($previous);
                }
                return false;
            }
            $reserved[] = $key;
        }
        return true;
    }
}
