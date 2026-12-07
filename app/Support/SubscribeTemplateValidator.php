<?php

namespace App\Support;

use InvalidArgumentException;
use JsonException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

final class SubscribeTemplateValidator
{
    public static function validate(string $name, string $content): void
    {
        match ($name) {
            'loon' => LoonTemplate::compile($content),
            'singbox' => self::validateSingBox($content),
            'clash', 'clashmeta', 'stash' => self::validateClash($name, $content),
            'surge', 'surfboard' => self::validateIni($name, $content),
            default => throw new InvalidArgumentException("Unsupported template: {$name}"),
        };
    }

    private static function validateSingBox(string $content): void
    {
        try {
            $decoded = json_decode($content, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('sing-box · Invalid JSON: ' . $e->getMessage());
        }

        if (!$decoded instanceof \stdClass) {
            throw new InvalidArgumentException('sing-box · JSON root must be an object');
        }
        if (!property_exists($decoded, 'outbounds') || !is_array($decoded->outbounds)) {
            throw new InvalidArgumentException('sing-box · "outbounds" must be an array');
        }

        foreach ($decoded->outbounds as $idx => $item) {
            if (!$item instanceof \stdClass) {
                throw new InvalidArgumentException("sing-box · outbounds[{$idx}] must be an object");
            }
            if (!property_exists($item, 'type') || !is_string($item->type) || trim($item->type) === '') {
                throw new InvalidArgumentException("sing-box · outbounds[{$idx}].type must be a non-empty string");
            }
            if (property_exists($item, 'tag') && $item->tag !== null && !is_string($item->tag)) {
                throw new InvalidArgumentException("sing-box · outbounds[{$idx}].tag must be a string");
            }
            if (in_array($item->type, ['selector', 'urltest'], true)) {
                if (!property_exists($item, 'outbounds') || !is_array($item->outbounds)) {
                    throw new InvalidArgumentException("sing-box · outbounds[{$idx}].outbounds must be an array");
                }
                foreach ($item->outbounds as $mIdx => $member) {
                    if (!is_string($member)) {
                        throw new InvalidArgumentException("sing-box · outbounds[{$idx}].outbounds[{$mIdx}] must be a string");
                    }
                }
                foreach (['include', 'exclude'] as $field) {
                    if (property_exists($item, $field) && $item->{$field} !== null && !is_string($item->{$field})) {
                        throw new InvalidArgumentException("sing-box · outbounds[{$idx}].{$field} must be a string");
                    }
                }
                if (property_exists($item, 'fallback') && $item->fallback !== null) {
                    if (!is_string($item->fallback) && !is_array($item->fallback)) {
                        throw new InvalidArgumentException("sing-box · outbounds[{$idx}].fallback must be a string or array");
                    }
                    if (is_array($item->fallback)) {
                        foreach ($item->fallback as $fIdx => $cand) {
                            if (!is_string($cand)) {
                                throw new InvalidArgumentException("sing-box · outbounds[{$idx}].fallback[{$fIdx}] must be a string");
                            }
                        }
                    }
                }
            }
        }

        if (property_exists($decoded, 'route') && $decoded->route !== null) {
            if (!$decoded->route instanceof \stdClass) {
                throw new InvalidArgumentException('sing-box · "route" must be an object');
            }
            if (property_exists($decoded->route, 'rules') && $decoded->route->rules !== null && !is_array($decoded->route->rules)) {
                throw new InvalidArgumentException('sing-box · "route.rules" must be an array');
            }
        }

        if (property_exists($decoded, 'endpoints') && $decoded->endpoints !== null && !is_array($decoded->endpoints)) {
            throw new InvalidArgumentException('sing-box · "endpoints" must be an array');
        }
    }

    private static function validateClash(string $name, string $content): void
    {
        try {
            $parsed = ClashTemplate::parse($content, 'XBoard');
        } catch (ParseException $e) {
            $line = $e->getParsedLine();
            $loc = $line > 0 ? "line {$line} · " : '';
            throw new InvalidArgumentException("{$name} · {$loc}Invalid YAML: " . $e->getMessage());
        } catch (\Throwable $e) {
            throw new InvalidArgumentException("{$name} · Invalid YAML: " . $e->getMessage());
        }

        if (!is_array($parsed) || $parsed === [] || array_is_list($parsed)) {
            throw new InvalidArgumentException("{$name} · YAML root must be a mapping object");
        }
        if (!array_key_exists('proxy-groups', $parsed) || !is_array($parsed['proxy-groups']) || !array_is_list($parsed['proxy-groups'])) {
            throw new InvalidArgumentException("{$name} · \"proxy-groups\" must be a list");
        }

        foreach ($parsed['proxy-groups'] as $idx => $group) {
            if (!is_array($group) || array_is_list($group)) {
                throw new InvalidArgumentException("{$name} · proxy-groups[{$idx}] must be a mapping");
            }
            if (!is_string($group['name'] ?? null) || trim($group['name']) === '') {
                throw new InvalidArgumentException("{$name} · proxy-groups[{$idx}].name must be a non-empty string");
            }
            if (!is_string($group['type'] ?? null) || trim($group['type']) === '') {
                throw new InvalidArgumentException("{$name} · proxy-groups[{$idx}].type must be a non-empty string");
            }
            if (array_key_exists('proxies', $group) && $group['proxies'] !== null) {
                if (!is_array($group['proxies']) || !array_is_list($group['proxies'])) {
                    throw new InvalidArgumentException("{$name} · proxy-groups[{$idx}].proxies must be a list");
                }
                foreach ($group['proxies'] as $mIdx => $member) {
                    if (!is_string($member)) {
                        throw new InvalidArgumentException("{$name} · proxy-groups[{$idx}].proxies[{$mIdx}] must be a string");
                    }
                }
            }
            if (array_key_exists('use', $group) && $group['use'] !== null) {
                if (!is_string($group['use']) && (!is_array($group['use']) || !array_is_list($group['use']))) {
                    throw new InvalidArgumentException("{$name} · proxy-groups[{$idx}].use must be a string or list");
                }
            }
        }

        if (array_key_exists('proxies', $parsed) && $parsed['proxies'] !== null && (!is_array($parsed['proxies']) || !array_is_list($parsed['proxies']))) {
            throw new InvalidArgumentException("{$name} · \"proxies\" must be a list");
        }
        if (array_key_exists('rules', $parsed) && $parsed['rules'] !== null && (!is_array($parsed['rules']) || !array_is_list($parsed['rules']))) {
            throw new InvalidArgumentException("{$name} · \"rules\" must be a list");
        }
    }

    private static function validateIni(string $name, string $content): void
    {
        $lines = preg_split('/\r\n|\n|\r/', $content);
        $section = '';
        $hasSection = false;
        $allowSlashComment = $name === 'surfboard';

        foreach ($lines as $i => $raw) {
            $lineNo = $i + 1;
            $trimmed = trim($raw);
            if (
                $trimmed === ''
                || str_starts_with($trimmed, '#')
                || str_starts_with($trimmed, ';')
                || ($allowSlashComment && str_starts_with($trimmed, '//'))
            ) {
                continue;
            }
            if (str_starts_with($trimmed, '[')) {
                if (!preg_match('/^\[([^\[\]]+)\]$/D', $trimmed, $m) || trim($m[1]) === '') {
                    throw new InvalidArgumentException("{$name} · line {$lineNo} · Invalid section header");
                }
                $section = strtolower(trim($m[1]));
                $hasSection = true;
                continue;
            }
            if ($section === '') {
                throw new InvalidArgumentException("{$name} · line {$lineNo} · Content must appear inside a [Section]");
            }
            if ($section === 'general' && !preg_match('/^[^=\s][^=]*=/', $trimmed)) {
                throw new InvalidArgumentException("{$name} · line {$lineNo} · Expected key = value in [General]");
            }
            if (in_array($section, ['proxy', 'proxy group', 'panel'], true)
                && !str_starts_with($trimmed, '$')
                && !preg_match('/^[^=\s][^=]*=/', $trimmed)) {
                throw new InvalidArgumentException("{$name} · line {$lineNo} · Expected name = value or placeholder in [{$section}]");
            }
            if ($section === 'rule' && !str_contains($trimmed, ',')) {
                throw new InvalidArgumentException("{$name} · line {$lineNo} · Expected rule entry with policy in [Rule]");
            }
        }

        if (!$hasSection) {
            throw new InvalidArgumentException("{$name} · Expected at least one [Section]");
        }
    }
}
