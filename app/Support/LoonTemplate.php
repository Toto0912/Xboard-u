<?php

namespace App\Support;

use App\Models\SubscribeTemplate;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

final class LoonTemplate
{
    public const CACHE_KEY = 'subscribe_template:loon:remote-nodes:v3';
    private const BUILTINS = ['DIRECT', 'REJECT', 'REJECT-DROP', 'REJECT-IMG', 'REJECT-DICT', 'REJECT-ARRAY'];

    public static function state(): array
    {
        return Cache::store('redis')->remember(self::CACHE_KEY, 3600, function () {
            $custom = SubscribeTemplate::where('name', 'loon')->value('content');
            if (trim((string) $custom) !== '') {
                try {
                    return ['source' => 'custom', 'text' => $custom, 'template' => self::compile($custom)];
                } catch (InvalidArgumentException $e) {
                    $error = $e->getMessage();
                }
            }
            $default = file_get_contents(resource_path('rules/default.loon.conf'));
            $template = self::compile((string) $default);
            return isset($error)
                ? ['source' => 'fallback_default', 'text' => $custom, 'error' => $error, 'template' => $template]
                : ['source' => 'default', 'text' => $default, 'template' => $template];
        });
    }

    /** Validate before publication, retaining only site data in the compiled template. */
    public static function compile(string $text): array
    {
        $lines = preg_split('/\r\n|\n|\r/', $text);
        $names = array_fill_keys(self::BUILTINS, true);
        $sections = $groups = $refs = $localFilters = $groupMembers = $filterGroups = [];
        $remoteProxies = $filterSourceRefs = [];
        $proxyLine = $remoteLine = $panelSource = $finalLine = null;
        $scopedFilters = [];
        $dynamic = $hasStaticSource = false;
        $section = '';
        $error = static function (int $i, string $why): never {
            throw new InvalidArgumentException('Loon · line ' . ($i + 1) . ' · ' . $why);
        };
        foreach ($lines as $i => $raw) {
            $line = trim($raw);
            if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, ';')) {
                continue;
            }
            if (preg_match('/^\[([^\[\]]+)\]$/D', $line, $m)) {
                $section = strtolower(trim($m[1]));
                $sections[$section] = $i;
                continue;
            }
            if ($section === '' || str_starts_with($line, '[')) {
                $error($i, 'Invalid section header');
            }
            if (in_array($section, ['host', 'dns'], true)) {
                $error($i, "[$section] changes existing node subscriptions");
            }
            if ($section === 'general' && !preg_match('/^[\w.-]+\s*=\s*\S/', $line)) {
                $error($i, 'Expected setting = value in [General]');
            }
            if ($section === 'proxy' && $line === '$proxies') {
                if ($proxyLine !== null) {
                    $error($i, 'Duplicate $proxies');
                }
                $proxyLine = $i;
                continue;
            }
            if (in_array($section, ['proxy', 'proxy group', 'remote proxy', 'remote filter', 'proxy chain'], true)) {
                if (!str_contains($line, '=')) {
                    $error($i, 'Expected name = value');
                }
                [$name, $value] = array_map('trim', explode('=', $line, 2));
                if ($name === '' || $value === '' || isset($names[strtoupper($name)])) {
                    $error($i, 'Empty or duplicate name: ' . $name);
                }
                $names[strtoupper($name)] = true;
                if (in_array($section, ['proxy', 'remote proxy'], true)) {
                    $hasStaticSource = true;
                }
                if ($section === 'remote proxy') {
                    $remoteProxies[strtoupper($name)] = true;
                    if (trim(explode(',', $value, 2)[0]) === '$loon_nodes_url') {
                        if ($remoteLine !== null) {
                            $error($i, 'Duplicate panel node subscription');
                        }
                        $remoteLine = $i;
                        $panelSource = strtoupper($name);
                    } elseif (self::isPanelSubscription($value)) {
                        $error($i, 'Do not embed the panel subscription in [Remote Proxy]');
                    }
                }
                if ($section === 'remote filter') {
                    try {
                        $tokens = self::splitCsv($value);
                    } catch (InvalidArgumentException $e) {
                        $error($i, $e->getMessage());
                    }
                    $rawType = array_shift($tokens);
                    $filterType = strtolower(trim((string) $rawType));
                    if (!in_array($filterType, ['nameregex', 'namekeyword', 'nodeselect'], true)) {
                        $error($i, 'Unsupported remote filter type: ' . (string) $rawType);
                    }
                    $sources = [];
                    $hasFilterKey = false;
                    foreach ($tokens as $token) {
                        $eqPos = self::unquotedEqualsPos($token);
                        if ($eqPos !== null) {
                            $paramKey = trim(substr($token, 0, $eqPos));
                            $paramVal = trim(substr($token, $eqPos + 1));
                            if (strcasecmp($paramKey, 'FilterKey') === 0) {
                                $unquotedVal = self::stripOuterQuotes($paramVal);
                                if ($unquotedVal === '' && $filterType !== 'nodeselect') {
                                    $error($i, 'Empty FilterKey in [Remote Filter]');
                                }
                                if ($unquotedVal !== '') {
                                    $hasFilterKey = true;
                                }
                            }
                        } else {
                            $sourceName = self::stripOuterQuotes($token);
                            if ($sourceName === '') {
                                $error($i, 'Empty remote source in [Remote Filter]');
                            }
                            $sources[] = strtoupper($sourceName);
                            $filterSourceRefs[] = [$i, $sourceName];
                        }
                    }
                    if ($filterType !== 'nodeselect' && !$hasFilterKey) {
                        $error($i, 'Missing FilterKey in [Remote Filter]');
                    }
                    if ($sources === []) {
                        $localFilters[strtoupper($name)] = true;
                    } else {
                        $scopedFilters[strtoupper($name)] = $sources;
                    }
                    continue;
                }
                if ($section !== 'proxy group') {
                    continue;
                }
                try {
                    $parts = self::splitCsv($value);
                } catch (InvalidArgumentException $e) {
                    $error($i, $e->getMessage());
                }
                $type = array_shift($parts);
                if (in_array('$proxy_group', $parts, true)) {
                    if (!in_array(strtolower((string) $type), ['select', 'fallback', 'url-test', 'load-balance'], true)) {
                        $error($i, 'Unsupported dynamic group type');
                    }
                    $dynamic = true;
                    $groups[$i] = [$name, $type, $parts];
                }
                $filterGroups[$i] = [$name, $type, $parts];
                foreach ($parts as $part) {
                    if ($part === '$proxy_group' || self::unquotedEqualsPos($part) !== null) {
                        continue;
                    }
                    $member = self::stripOuterQuotes($part);
                    $groupMembers[strtoupper($member)] = true;
                    $refs[] = [$i, $member];
                }
            } elseif ($section === 'rule') {
                if ($finalLine !== null) {
                    $error($i, 'FINAL must be last in [Rule]');
                }
                $parts = array_map('trim', explode(',', $line));
                if (strtoupper($parts[0]) === 'FINAL') {
                    $finalLine = $i;
                }
                while (count($parts) > 1 && in_array(strtolower(end($parts)), ['no-resolve', 'force-remote-dns'], true)) {
                    array_pop($parts);
                }
                $refs[] = [$i, end($parts)];
            } elseif ($section === 'remote rule') {
                if (!preg_match('~^https?://[^,\s]+,~i', $line) || !preg_match('/,\s*policy\s*=\s*([^,]+)/i', $line, $m)) {
                    $error($i, 'Expected rule URL and policy');
                }
                $refs[] = [$i, trim($m[1])];
            }
        }
        foreach (['general', 'proxy', 'proxy group', 'rule'] as $required) {
            if (!isset($sections[$required])) {
                throw new InvalidArgumentException("Loon · missing [$required]");
            }
        }
        foreach ($filterSourceRefs as [$i, $sourceName]) {
            if (!isset($remoteProxies[strtoupper($sourceName)])) {
                $error($i, 'Undefined remote proxy source: ' . $sourceName);
            }
        }
        if ($remoteLine !== null) {
            if ($proxyLine !== null || $dynamic) {
                $error($remoteLine, 'Do not mix remote and inline panel nodes');
            }
            $panelMembers = [$panelSource];
            foreach ($scopedFilters as $filterName => $sources) {
                if (in_array($panelSource, $sources, true)) {
                    $panelMembers[] = $filterName;
                }
            }
            if (!array_intersect(array_keys($groupMembers), $panelMembers)) {
                $error($sections['proxy group'], 'Reference the panel subscription or its named filter');
            }
        } elseif ($proxyLine === null) {
            $error($sections['proxy'], 'Expected $proxies or a $loon_nodes_url remote subscription');
        } elseif (!$dynamic && !array_intersect_key($groupMembers, $localFilters)) {
            $error($sections['proxy group'], 'Expected $proxy_group or a local node filter in [Proxy Group]');
        }
        if ($finalLine === null) {
            $error($sections['rule'], 'Missing FINAL in [Rule]');
        }
        foreach ($refs as [$i, $name]) {
            if (!isset($names[strtoupper($name)])) {
                $error($i, 'Undefined policy: ' . $name);
            }
        }
        $emptyGroups = [];
        if (!$hasStaticSource) {
            foreach ($filterGroups as $i => [$name, $type, $parts]) {
                $members = array_filter($parts, static fn ($part) => self::unquotedEqualsPos($part) === null);
                if ($members && !array_diff(array_map('strtoupper', $members), array_keys($localFilters))) {
                    $emptyGroups[$i] = $name . ' = select,REJECT';
                }
            }
        }
        return compact('lines', 'names', 'groups', 'proxyLine', 'remoteLine', 'emptyGroups');
    }

    private static function splitCsv(string $value): array
    {
        $parts = [];
        $current = '';
        $inQuotes = false;
        $len = strlen($value);
        for ($i = 0; $i < $len; $i++) {
            $ch = $value[$i];
            if ($ch === '"' && ($i === 0 || $value[$i - 1] !== '\\')) {
                $inQuotes = !$inQuotes;
                $current .= $ch;
            } elseif ($ch === ',' && !$inQuotes) {
                $trimmed = trim($current);
                if ($trimmed !== '') {
                    $parts[] = $trimmed;
                }
                $current = '';
            } else {
                $current .= $ch;
            }
        }
        if ($inQuotes) {
            throw new InvalidArgumentException('Unclosed quote');
        }
        $trimmed = trim($current);
        if ($trimmed !== '') {
            $parts[] = $trimmed;
        }
        return $parts;
    }

    private static function unquotedEqualsPos(string $token): ?int
    {
        $inQuotes = false;
        $len = strlen($token);
        for ($i = 0; $i < $len; $i++) {
            $ch = $token[$i];
            if ($ch === '"' && ($i === 0 || $token[$i - 1] !== '\\')) {
                $inQuotes = !$inQuotes;
            } elseif ($ch === '=' && !$inQuotes) {
                return $i;
            }
        }
        return null;
    }

    private static function stripOuterQuotes(string $value): string
    {
        $trimmed = trim($value);
        if (strlen($trimmed) >= 2 && str_starts_with($trimmed, '"') && str_ends_with($trimmed, '"')) {
            return str_replace(['\\"', '\\\\'], ['"', '\\'], substr($trimmed, 1, -1));
        }
        return $trimmed;
    }

    private static function isPanelSubscription(string $value): bool
    {
        $url = trim(explode(',', $value, 2)[0]);
        if (str_contains($url, '$subs_link')) return true;
        $host = parse_url($url, PHP_URL_HOST);
        $path = parse_url($url, PHP_URL_PATH);
        if (!$path) return false;
        $prefix = trim((string) admin_setting('subscribe_path', 's'), '/');
        $short = preg_match('~^/'.preg_quote($prefix, '~').'/[a-f0-9]{32}/?$~iD', $path);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        if (!$short && !($path === '/api/v1/client/subscribe' && isset($query['token']))) return false;
        if (!$host || $host === '$subs_domain') return true;
        $origins = explode(',', (string) admin_setting('subscribe_url', ''));
        $origins[] = (string) admin_setting('app_url', config('app.url'));
        $hosts = [strtolower(request()->getHost())];
        foreach ($origins as $origin) {
            $hosts[] = strtolower((string) parse_url(trim($origin), PHP_URL_HOST));
        }
        return in_array(strtolower($host), $hosts, true);
    }

    public static function render(array $template, array $nodes, array|string $hosts, ?string $nodesUrl = null): string
    {
        $lines = SubscriptionAddress::expandDomainLines($template['lines'], (array) $hosts);
        foreach ($lines as $i => $line) {
            if ($i === $template['remoteLine']) {
                if ($nodesUrl === null) throw new InvalidArgumentException('Missing node subscription URL');
                // Expand the URL only as the source of this subscription entry.
                $lines[$i] = preg_replace_callback('/(=\s*)\$loon_nodes_url/', static fn ($m) => $m[1].$nodesUrl, $line, 1);
            } elseif ($i === $template['proxyLine']) {
                $lines[$i] = implode("\n", array_values($nodes));
            } elseif (!$nodes && isset($template['emptyGroups'][$i])) {
                $lines[$i] = $template['emptyGroups'][$i];
            } elseif (isset($template['groups'][$i])) {
                [$name, $type, $parts] = $template['groups'][$i];
                $members = [];
                $hasMember = false;
                foreach ($parts as $part) {
                    if ($part === '$proxy_group') {
                        array_push($members, ...array_keys($nodes));
                        $hasMember = $hasMember || count($nodes) > 0;
                    } else {
                        $members[] = $part;
                        $hasMember = $hasMember || self::unquotedEqualsPos($part) === null;
                    }
                }
                $lines[$i] = $name.' = '.($hasMember ? implode(',', [$type, ...$members]) : 'select,REJECT');
            }
        }
        return rtrim(implode("\n", $lines))."\n";
    }
}
