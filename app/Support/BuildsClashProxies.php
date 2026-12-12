<?php

namespace App\Support;

trait BuildsClashProxies
{
    public static function buildSocks5($password, $server)
    {
        return self::authenticatedProxy('socks5', $password, $server);
    }

    public static function buildHttp($password, $server)
    {
        return self::authenticatedProxy('http', $password, $server);
    }

    private static function authenticatedProxy(string $type, $password, $server): array
    {
        $settings = $server['protocol_settings'];
        $proxy = [
            'name' => $server['name'],
            'type' => $type,
            'server' => $server['host'],
            'port' => $server['port'],
        ];
        if ($type === 'socks5') {
            $proxy['udp'] = true;
        }
        $proxy['username'] = $password;
        $proxy['password'] = $password;
        if (data_get($settings, 'tls')) {
            $proxy['tls'] = true;
            $proxy['skip-cert-verify'] = (bool) data_get($settings, 'tls_settings.allow_insecure', false);
        }
        return $proxy;
    }
}
