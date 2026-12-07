<?php

namespace App\Support;

use App\Services\Plugin\HookManager;
use App\Utils\Helper;
use Illuminate\Support\Arr;
use Illuminate\Support\Uri;

final class SubscriptionAddress
{
    private function __construct(
        public readonly string $url,
        public readonly array $hosts,
        public readonly ?string $browserPath,
    ) {}

    public static function forToken(string $token, ?string $override = null, bool $legacy = false): self
    {
        return self::generate($token, Helper::subscriptionOrigins(), $override, $legacy);
    }

    public static function forCurrentResponse(string $token): self
    {
        $origins = Helper::subscriptionOrigins();
        $legacy = !$origins && request()->routeIs('client.subscribe.legacy');
        return self::generate($token, $origins, null, $legacy);
    }

    private static function generate(string $token, array $origins, ?string $override, bool $legacy): self
    {
        $request = request();
        $override = trim((string) $override);
        $site = trim((string) admin_setting('app_url', ''));
        $base = ($override !== '' && Helper::isValidPublicOrigin($override))
            ? $override
            : ($origins
                ? Helper::replaceByPattern(Arr::random($origins))
                : (Helper::isValidPublicOrigin($site) ? $site : ''));
        $browserFallback = $base === '';
        if ($browserFallback) {
            // A trusted proxy supplies the entire public mount, including "/" for the root.
            $forwarded = $request->isFromTrustedProxy() ? $request->headers->all('x-forwarded-prefix') : [];
            $prefix = $forwarded ? implode(',', $forwarded) : $request->getBaseUrl();
            $decoded = rawurldecode($prefix);
            $valid = str_starts_with($prefix, '/') && !preg_match('~[?#,\\\\\x00-\x1f\x7f]|//|(?:^|/)\.{1,2}(?:/|$)~', $decoded);
            $base = $request->getSchemeAndHttpHost().($valid ? rtrim($prefix, '/') : '');
        }
        $route = app('router')->getRoutes()->getByName($legacy ? 'client.subscribe.legacy' : 'client.subscribe');
        $path = '/'.str_replace('{token}', rawurlencode($token), ltrim($route->uri(), '/'));
        // Append the route before query parameters on a configured public base.
        $split = strcspn($base, '?#');
        $generated = rtrim(substr($base, 0, $split), '/').$path.substr($base, $split);
        if ($legacy) {
            $generated = self::mergeQuery($generated, ['token' => $token]);
        }
        $url = HookManager::filter('subscribe.url', $generated);
        $hosts = [(string) parse_url($url, PHP_URL_HOST)];
        foreach ($origins as $origin) {
            $host = strtolower((string) parse_url($origin, PHP_URL_HOST));
            if (str_contains($host, '[') && !filter_var(trim($host, '[]'), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                $observed = $request->getHost();
                if (self::matchesDynamicHost($host, $observed)) {
                    $hosts[] = $observed;
                }
            } else {
                $hosts[] = $host;
            }
        }
        $normalizedHosts = [];
        foreach ($hosts as $host) {
            $normalized = self::normalizeRuleHost((string) $host);
            if ($normalized !== null) {
                $normalizedHosts[] = $normalized;
            }
        }
        // Only the browser knows the public mount when the proxy rewrites the upstream path.
        $browserPath = $browserFallback && $url === $generated ? '.'.$path : null;
        return new self($url, array_values(array_unique($normalizedHosts)), $browserPath);
    }

    private static function normalizeRuleHost(string $host): ?string
    {
        $host = trim($host);
        if ($host === '') {
            return null;
        }
        $unwrapped = trim($host, '[]');
        if (filter_var($unwrapped, FILTER_VALIDATE_IP)) {
            return strtolower($unwrapped);
        }
        if (function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if ($ascii === false || $ascii === '') {
                return null;
            }
            $host = $ascii;
        }
        $host = strtolower($host);
        return filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) ? $host : null;
    }

    private static function matchesDynamicHost(string $pattern, string $host): bool
    {
        $parts = preg_split('/(\[uuid\]|\[\d+-\d+\])/', $pattern, -1, PREG_SPLIT_DELIM_CAPTURE);
        $regex = '';
        $ranges = [];
        foreach ($parts as $part) {
            if ($part === '[uuid]') {
                $regex .= '(?:[a-f0-9]{32}|[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12})';
            } elseif (preg_match('/^\[(\d+)-(\d+)\]$/D', $part, $range)) {
                $regex .= '(0|[1-9][0-9]*)';
                $ranges[] = [(int) $range[1], (int) $range[2]];
            } else {
                $regex .= preg_quote($part, '~');
            }
        }
        if (!preg_match('~^'.$regex.'$~iD', $host, $matches)) {
            return false;
        }
        foreach ($ranges as $index => $range) {
            $number = $matches[$index + 1];
            if ($number < min($range) || $number > max($range)) {
                return false;
            }
        }
        return true;
    }

    public function updateUrl(array $format): string
    {
        $request = request();
        $target = Uri::of($this->url);
        $params = $request->only(['types', 'filter']);
        if (strcasecmp($target->scheme().'://'.$target->authority(), $request->getSchemeAndHttpHost()) === 0
            && is_string($request->query('entry')) && !$target->query()->has('entry')) {
            $params['entry'] = $request->query('entry');
        }
        return self::mergeQuery($this->url, $params + $format, ['flag', 'loon_nodes']);
    }

    /** Keep unrelated signed or repeated query parameters in their original wire form. */
    private static function mergeQuery(string $url, array $params, array $remove = []): string
    {
        [$address, $fragment] = array_pad(explode('#', $url, 2), 2, null);
        [$path, $query] = array_pad(explode('?', $address, 2), 2, '');
        $replace = array_fill_keys(array_merge(array_keys($params), $remove), true);
        $pairs = [];
        $hasToken = false;
        foreach (explode('&', $query) as $pair) {
            $key = urldecode(explode('=', $pair, 2)[0]);
            if ($pair === '' || isset($replace[$key]) || ($key === 'token' && $hasToken)) {
                continue;
            }
            $pairs[] = $pair;
            $hasToken = $hasToken || $key === 'token';
        }
        $extra = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        if ($extra !== '') {
            $pairs[] = $extra;
        }
        return $path.($pairs ? '?'.implode('&', $pairs) : '').($fragment === null ? '' : '#'.$fragment);
    }

    private static function appendNoResolve(string $suffix): string
    {
        $options = array_filter(
            array_map('trim', explode(',', ltrim($suffix, ','))),
            static fn (string $option): bool => $option !== '',
        );
        foreach ($options as $option) {
            if (strcasecmp($option, 'no-resolve') === 0) {
                return $suffix;
            }
        }
        return $suffix . ',no-resolve';
    }

    private static function directRule(string $host, string $suffix = ''): string
    {
        $ip = trim($host, '[]');
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return "IP-CIDR6,$ip/128,DIRECT" . self::appendNoResolve($suffix);
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return "IP-CIDR,$ip/32,DIRECT" . self::appendNoResolve($suffix);
        }
        return "DOMAIN,$host,DIRECT" . $suffix;
    }

    /** Keep original line indexes for compiled Loon templates. */
    public static function expandDomainLines(array $lines, array $hosts, string $newline = "\n"): array
    {
        $inRules = false;
        foreach ($lines as $index => $line) {
            $trimmed = trim($line);
            if (str_starts_with($trimmed, '[')) {
                $inRules = strcasecmp($trimmed, '[Rule]') === 0;
            }
            if ($inRules && preg_match('/^DOMAIN\s*,\s*\$subs_domain\s*,\s*DIRECT\s*(,.*)?$/iD', $trimmed, $match)) {
                $suffix = $match[1] ?? '';
                $lines[$index] = implode($newline, array_map(
                    static fn (string $host): string => self::directRule($host, $suffix),
                    $hosts,
                ));
            } else {
                $lines[$index] = str_replace('$subs_domain', $hosts[0] ?? '', $line);
            }
        }
        return $lines;
    }

    public function expandDomains(string $template): string
    {
        $newline = str_contains($template, "\r\n") ? "\r\n" : "\n";
        return implode($newline, self::expandDomainLines(preg_split('/\r?\n/', $template), $this->hosts, $newline));
    }
}
