<?php

namespace App\Support;

use App\Exceptions\ApiException;
use App\Models\Server;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

final class PanelDnsRoute
{
    private static function key(Server $node): string
    {
        return "node:dns-resolve:{$node->id}:" . (int) $node->machine_id;
    }

    public static function observe(Server $node, bool $supported): void
    {
        if ($supported) {
            Cache::put(self::key($node), true, now()->addHour());
        } else {
            Cache::forget(self::key($node));
        }
    }

    public static function supportsTransport(Server $node): bool
    {
        $settings = $node->serverConnection()['protocol_settings'] ?? [];
        $network = strtolower(trim((string) ($settings['network'] ?? '')));
        return ServerTransport::canonicalNetwork($network, 'singbox') !== 'xhttp';
    }

    public static function confirmed(Server $node): bool
    {
        return self::supportsTransport($node) && (bool) Cache::get(self::key($node));
    }

    public static function checkNode(Server $node, $rules): void
    {
        foreach ($rules as $rule) {
            if ($rule->action === 'dns') {
                throw new ApiException("节点 {$node->name} 使用旧 DNS 规则 #{$rule->id}。请确认原用途并改为「代理出站 (Proxy)」或「指定 DNS 解析（仅 Singbox 内核有效）」。", 422);
            }
            if ($rule->action === 'resolve' && !self::confirmed($node)) {
                throw new ApiException("节点 {$node->name} (#{$node->id}) 尚未确认支持规则 #{$rule->id} 的指定 DNS 解析。请使用已上报能力的 sing-box 节点。", 422);
            }
        }
    }

    public static function validate(array $match, mixed $value): string
    {
        $value = is_string($value) ? trim($value) : '';
        $ip = $value;
        $port = '53';
        if (preg_match('/^\[([^\]]+)\]:(\d+)$/D', $value, $m)) {
            [$ip, $port] = [$m[1], $m[2]];
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) $ip = '';
        } elseif (!filter_var($ip, FILTER_VALIDATE_IP) && preg_match('/^([^:]+):(\d+)$/D', $value, $m)) {
            [$ip, $port] = [$m[1], $m[2]];
        }
        if (!filter_var($ip, FILTER_VALIDATE_IP) || (int) $port < 1 || (int) $port > 65535) {
            throw ValidationException::withMessages(['action_value' => '请输入 UDP DNS 服务器 IP 和有效端口，IPv6 带端口时使用方括号。']);
        }
        foreach ($match as $item) {
            $domain = is_string($item) ? trim($item) : '';
            if (preg_match('/^geosite:(?!\.)[a-z0-9_!@.-]+(?<!\.)$/iD', $domain) && !str_contains($domain, '..')) continue;
            $domain = preg_replace('/^\*\./', '', $domain);
            if (!$domain || !filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || filter_var($domain, FILTER_VALIDATE_IP) || preg_match('/^[\d.]+$/D', $domain)) {
                throw ValidationException::withMessages(['match' => '指定 DNS 仅支持域名、域名后缀或 GeoSite。']);
            }
        }
        return (str_contains($ip, ':') ? '[' . inet_ntop(inet_pton($ip)) . ']' : $ip) . ':' . (int) $port;
    }
}
