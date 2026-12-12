<?php

namespace App\Support;

final class ClientVersion
{
    public static function forUserAgent(string $agent): array
    {
        if (str_contains($agent, 'tidalab/4.0.0') || str_contains($agent, 'tunnelab/4.0.0')) {
            $platform = str_contains($agent, 'Win64') ? 'windows' : 'macos';
            return [
                'version' => admin_setting("{$platform}_version"),
                'download_url' => admin_setting("{$platform}_download_url"),
            ];
        }

        $data = [];
        foreach (['windows', 'macos', 'android'] as $platform) {
            $data["{$platform}_version"] = admin_setting("{$platform}_version");
            $data["{$platform}_download_url"] = admin_setting("{$platform}_download_url");
        }
        return $data;
    }
}
