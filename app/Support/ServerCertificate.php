<?php

namespace App\Support;

final class ServerCertificate
{
    public static function normalize(mixed $config): array
    {
        if (!is_array($config)) {
            return [];
        }
        if (isset($config['mode'])) {
            if (blank($config['cert_mode'] ?? null)) {
                $config['cert_mode'] = $config['mode'];
            }
            unset($config['mode']);
        }

        $mode = $config['cert_mode'] ?? null;
        if (!in_array($mode, ['file', 'content', 'http', 'dns', 'self', 'none'], true)) {
            return $config;
        }

        // The old "Manual / File" editor wrote both PEM and paths to *_content.
        // Explicit file fields take precedence, including an incomplete pair.
        if ($mode === 'file' && blank($config['cert_file'] ?? null) && blank($config['key_file'] ?? null)) {
            $cert = $config['cert_content'] ?? null;
            $key = $config['key_content'] ?? null;
            if (self::isInline($cert) || self::isInline($key)) {
                $config['cert_mode'] = 'content';
                $mode = 'content';
            } elseif (isset($cert) || isset($key)) {
                $config['cert_file'] = $cert;
                $config['key_file'] = $key;
            }
        }

        if ($mode !== 'content') {
            unset($config['cert_content'], $config['key_content']);
        }
        if ($mode !== 'file') {
            unset($config['cert_file'], $config['key_file']);
        }
        return $config;
    }

    public static function error(array $config): ?string
    {
        $mode = $config['cert_mode'] ?? null;
        if (!in_array($mode, ['content', 'file'], true)) {
            return null;
        }

        foreach (["cert_$mode", "key_$mode"] as $field) {
            $value = $config[$field] ?? null;
            if (!is_string($value) || trim($value) === '' || str_contains($value, "\0")
                || self::isInline($value) !== ($mode === 'content')) {
                return $mode === 'content'
                    ? '请同时粘贴 PEM 格式的证书和私钥。'
                    : '请同时填写节点上的证书和私钥文件路径。';
            }
        }
        return null;
    }

    private static function isInline(mixed $value): bool
    {
        return is_string($value) && (str_contains($value, '-----BEGIN ') || strpbrk($value, "\r\n") !== false);
    }
}
