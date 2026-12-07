<?php

namespace App\Support;

use ArrayAccess;

final class SubscriptionHeaders
{
    public static function userInfo(array|ArrayAccess $user): string
    {
        $upload = (int) ($user['u'] ?? 0);
        $download = (int) ($user['d'] ?? 0);
        $total = (int) ($user['transfer_enable'] ?? 0);
        $info = "upload={$upload}; download={$download}; total={$total}";
        if (isset($user['expired_at'])) {
            $info .= '; expire=' . (int) $user['expired_at'];
        }
        return $info;
    }
}
