<?php

namespace App\Support;

use App\Models\SubscribeTemplate;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

final class LoonTemplate
{
    public const CACHE_KEY = 'subscribe_template:loon:remote-nodes:v1';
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
        $proxyLine = $remoteLine = $panelSource = $finalLine = null;
        $scopedFilters = [];
        $dynamic = $hasStaticSource = false;
        $section = '';
        $error = static function (int $i, string $why): never {
            throw new InvalidArgumentException('Loon · line '.($i + 1).' · '.$why);
        };
        foreach ($lines as $i => $raw) {
            $line = trim($raw);
            if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, ';')) continue;
            if (preg_match('/^\[([^\[\]]+)\]$/D', $line, $m)) {
                $section = strtolower(trim($m[1]));
                $sections[$section] = $i;
                continue;
            }
            if ($section === '' || str_starts_with($line, '[')) $error($i, 'Invalid section header');
            if (in_array($section, ['host','dns'], true)) $error($i, "[$section] changes existing node subscriptions");
            if ($section === 'general' && !preg_match('/^[\w.-]+\s*=\s*\S/', $line)) {
                $error($i, 'Expected setting = value in [General]');
            }
            if ($section === 'proxy' && $line === '$proxies') {
                if ($proxyLine !== null) $error($i, 'Duplicate $proxies');
                $proxyLine = $i;
                continue;
            }
            if (in_array($section, ['proxy', 'proxy group', 'remote proxy', 'remote filter', 'proxy chain'], true)) {
                if (!str_contains($line, '=')) $error($i, 'Expected name = value');
                [$name, $value] = array_map('trim', explode('=', $line, 2));
                if ($name === '' || $value === '' || isset($names[strtoupper($name)])) $error($i, 'Empty or duplicate name: '.$name);
                $names[strtoupper($name)] = true;
                if (in_array($section, ['proxy', 'remote proxy'], true)) $hasStaticSource = true;
                if ($section === 'remote proxy' && trim(explode(',', $value, 2)[0]) === '$loon_nodes_url') {
                    if ($remoteLine !== null) $error($i, 'Duplicate panel node subscription');
                    $remoteLine = $i;
                    $panelSource = strtoupper($name);
                } elseif ($section === 'remote proxy' && self::isPanelSubscription($value)) {
                    $error($i, 'Do not embed the panel subscription in [Remote Proxy]');
                }
                // Without a named subscription, a NameRegex filter selects local nodes.
                if ($section === 'remote filter' && preg_match('/^NameRegex\s*,\s*FilterKey\s*=\s*\S/i', $value)) {
                    $localFilters[strtoupper($name)] = true;
                }
                if ($section === 'remote filter' && preg_match('/^NameRegex\s*,\s*([^,=]+?)\s*,\s*FilterKey\s*=\s*\S/i', $value, $match)) {
                    $scopedFilters[strtoupper($name)] = strtoupper(trim($match[1]));
                }
                if ($section !== 'proxy group') continue;
                $parts = array_map('trim', str_getcsv($value, ',', '"', ''));
                $type = array_shift($parts);
                if (in_array('$proxy_group', $parts, true)) {
                    if (!in_array(strtolower($type), ['select','fallback','url-test','load-balance'], true)) $error($i, 'Unsupported dynamic group type');
                    $dynamic = true;
                    $groups[$i] = [$name, $type, $parts];
                }
                $filterGroups[$i] = [$name, $type, $parts];
                foreach ($parts as $part) {
                    if ($part === '$proxy_group' || str_contains($part, '=')) continue;
                    $groupMembers[strtoupper($part)] = true;
                    $refs[] = [$i, $part];
                }
            } elseif ($section === 'rule') {
                if ($finalLine !== null) $error($i, 'FINAL must be last in [Rule]');
                $parts = array_map('trim', explode(',', $line));
                if (strtoupper($parts[0]) === 'FINAL') $finalLine = $i;
                while (count($parts) > 1 && in_array(strtolower(end($parts)), ['no-resolve','force-remote-dns'], true)) array_pop($parts);
                $refs[] = [$i, end($parts)];
            } elseif ($section === 'remote rule') {
                if (!preg_match('~^https?://[^,\s]+,~i', $line) || !preg_match('/,\s*policy\s*=\s*([^,]+)/i', $line, $m)) $error($i, 'Expected rule URL and policy');
                $refs[] = [$i, trim($m[1])];
            }
        }
        foreach (['general', 'proxy', 'proxy group', 'rule'] as $required) {
            if (!isset($sections[$required])) throw new InvalidArgumentException("Loon · missing [$required]");
        }
        if ($remoteLine !== null) {
            if ($proxyLine !== null || $dynamic) $error($remoteLine, 'Do not mix remote and inline panel nodes');
            $panelMembers = array_keys($scopedFilters, $panelSource, true);
            $panelMembers[] = $panelSource;
            if (!array_intersect(array_keys($groupMembers), $panelMembers)) {
                $error($sections['proxy group'], 'Reference the panel subscription or its named filter');
            }
        } elseif ($proxyLine === null) {
            $error($sections['proxy'], 'Expected $proxies or a $loon_nodes_url remote subscription');
        } elseif (!$dynamic && !array_intersect_key($groupMembers, $localFilters)) {
            $error($sections['proxy group'], 'Expected $proxy_group or a local node filter in [Proxy Group]');
        }
        if ($finalLine === null) $error($sections['rule'], 'Missing FINAL in [Rule]');
        foreach ($refs as [$i, $name]) {
            if (!isset($names[strtoupper($name)])) $error($i, 'Undefined policy: '.$name);
        }
        $emptyGroups = [];
        if (!$hasStaticSource) {
            foreach ($filterGroups as $i => [$name, $type, $parts]) {
                $members = array_filter($parts, static fn ($part) => !str_contains($part, '='));
                if ($members && !array_diff(array_map('strtoupper', $members), array_keys($localFilters))) {
                    $emptyGroups[$i] = $name.' = select,REJECT';
                }
            }
        }
        return compact('lines','names','groups','proxyLine','remoteLine','emptyGroups');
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

    public static function render(array $template, array $nodes, string $host, ?string $nodesUrl = null): string
    {
        $lines = $template['lines'];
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
                        $hasMember = $hasMember || !str_contains($part, '=');
                    }
                }
                $lines[$i] = $name.' = '.($hasMember ? implode(',', [$type, ...$members]) : 'select,REJECT');
            } elseif (trim($line) === 'DOMAIN,$subs_domain,DIRECT' && filter_var(trim($host,'[]'), FILTER_VALIDATE_IP)) {
                $ip = trim($host,'[]');
                $lines[$i] = str_contains($ip, ':') ? "IP-CIDR6,$ip/128,DIRECT" : "IP-CIDR,$ip/32,DIRECT";
            } else {
                $lines[$i] = strtr($line, ['$subs_domain' => $host]);
            }
        }
        return rtrim(implode("\n", $lines))."\n";
    }
}

