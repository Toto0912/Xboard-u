<?php

namespace App\Support;

use Symfony\Component\Yaml\Yaml;

final class ClashTemplate
{
    public static function parse(string $template, string $appName): array
    {
        $config = Yaml::parse($template);
        return str_contains($template, '$app_name') ? self::replaceName($config, $appName) : $config;
    }

    private static function replaceName(array $values, string $appName): array
    {
        $result = [];
        foreach ($values as $key => $value) {
            $key = is_string($key) ? str_replace('$app_name', $appName, $key) : $key;
            if (is_array($value)) {
                $value = self::replaceName($value, $appName);
            } elseif (is_string($value)) {
                $value = str_replace('$app_name', $appName, $value);
            }
            $result[$key] = $value;
        }
        return $result;
    }
}
