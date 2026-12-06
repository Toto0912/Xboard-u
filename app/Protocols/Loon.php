<?php

namespace App\Protocols;

use App\Support\AbstractProtocol;
use App\Models\Server;
use App\Support\LoonTemplate;
use App\Utils\Helper;
use Illuminate\Support\Uri;

class Loon extends AbstractProtocol
{
    public $flags = ['loon'];

    public $allowedProtocols = [
        Server::TYPE_SHADOWSOCKS,
        Server::TYPE_VMESS,
        Server::TYPE_TROJAN,
        Server::TYPE_HYSTERIA,
        Server::TYPE_VLESS,
        Server::TYPE_ANYTLS,
    ];

    protected function filterServersByVersion()
    {
        $servers = parent::filterServersByVersion();
        return array_filter($servers, function ($server) {
            $settings = $server['protocol_settings'] ?? [];
            if ($server['type'] === Server::TYPE_HYSTERIA) {
                return (int) ($settings['version'] ?? 0) === 2 && $this->supports('3.1.3', 637, true);
            }
            if ($server['type'] === Server::TYPE_TROJAN) {
                return (int) ($settings['tls'] ?? 1) === 2
                    ? $this->supports('3.5.0', 970, false)
                    : $this->supports('3.2.1', 0, true);
            }
            return true;
        });
    }

    private function supports(string $release, int $build, bool $unknown): bool
    {
        $version = $this->clientVersion;
        if (preg_match('~\bLoon[/ ]+v?\d+\.\d+(?:\.\d+)?\s*\((?:build\s*)?(\d{3,})\)~i', (string) $this->userAgent, $m)) {
            $version = $m[1];
        }
        if (!$version) return $unknown;
        return ctype_digit($version) ? (int) $version >= $build : version_compare($version, $release, '>=');
    }

    public function handle()
    {
        $template = LoonTemplate::state()['template'];
        if (request()->query('loon_nodes') === '1') {
            $nodes = $this->nodeLines($template['names']);
            $body = $nodes ? base64_encode(implode("\n", $nodes)."\n") : '';
        } else {
            $nodes = $template['proxyLine'] === null ? [] : $this->nodeLines($template['names']);
            $nodesUrl = $template['remoteLine'] === null ? null : $this->nodeSubscriptionUrl();
            $host = $nodesUrl === null ? request()->getHost() : parse_url($nodesUrl, PHP_URL_HOST);
            $body = LoonTemplate::render($template, $nodes, $host ?? request()->getHost(), $nodesUrl);
        }
        $user = $this->user;
        $usage = "upload={$user['u']}; download={$user['d']}; total={$user['transfer_enable']}";
        if (isset($user['expired_at'])) $usage .= '; expire='.(int) $user['expired_at'];
        $response = response($body, 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'private, no-store',
            'Subscription-Userinfo' => $usage,
        ]);
        $response->setVary('User-Agent', false);
        return $response;
    }

    private function nodeSubscriptionUrl(): string
    {
        if (blank(admin_setting('subscribe_url'))) {
            return request()->fullUrlWithQuery(['loon_nodes' => '1']);
        }

        $publicUrl = Helper::getSubscribeUrl($this->user['token']);
        return (string) Uri::of($publicUrl)->withQuery(request()->only(['types', 'filter']) + ['loon_nodes' => '1']);
    }

    private function nodeLines(array $used): array
    {
        $nodes = [];
        foreach ($this->servers as $item) {
            $base = trim(preg_replace('/[\p{Cc},="\[\]#;]/u', ' ', $item['name']) ?? '');
            if ($base === '') $base = 'Node';
            $name = $base;
            for ($suffix = 2; isset($used[strtoupper($name)]); $suffix++) {
                $name = $base.' ('.$suffix.')';
            }
            $item['name'] = $name;
            $password = $item['password'];
            $line = match ($item['type']) {
                Server::TYPE_SHADOWSOCKS => self::buildShadowsocks($password, $item),
                Server::TYPE_VMESS => self::buildVmess($password, $item),
                Server::TYPE_TROJAN => self::buildTrojan($password, $item),
                Server::TYPE_HYSTERIA => self::buildHysteria($password, $item, $this->user),
                Server::TYPE_VLESS => self::buildVless($password, $item),
                Server::TYPE_ANYTLS => self::buildAnyTLS($password, $item),
                default => '',
            };
            $line = rtrim((string) $line, "\r\n");
            if ($line === '' || strpbrk($line, "\r\n") !== false) continue;
            $used[strtoupper($name)] = true;
            $nodes[$name] = $line;
        }
        return $nodes;
    }

    public static function buildShadowsocks($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $cipher = data_get($protocol_settings, 'cipher');

        $config = [
            "{$server['name']}=Shadowsocks",
            "{$server['host']}",
            "{$server['port']}",
            "{$cipher}",
            "{$password}",
            'fast-open=false',
            'udp=true'
        ];

        if (data_get($protocol_settings, 'plugin') && data_get($protocol_settings, 'plugin_opts')) {
            $plugin = data_get($protocol_settings, 'plugin');
            $pluginOpts = data_get($protocol_settings, 'plugin_opts', '');
            // 解析插件选项
            $parsedOpts = collect(explode(';', $pluginOpts))
                ->filter()
                ->mapWithKeys(function ($pair) {
                    if (!str_contains($pair, '=')) {
                        return [];
                    }
                    [$key, $value] = explode('=', $pair, 2);
                    return [trim($key) => trim($value)];
                })
                ->all();
            switch ($plugin) {
                case 'obfs':
                    $config[] = "obfs-name={$parsedOpts['obfs']}";
                    if (isset($parsedOpts['obfs-host'])) {
                        $config[] = "obfs-host={$parsedOpts['obfs-host']}";
                    }
                    if (isset($parsedOpts['path'])) {
                        $config[] = "obfs-uri={$parsedOpts['path']}";
                    }
                    break;
            }
        }

        $config = array_filter($config);
        $uri = implode(',', $config) . "\r\n";
        return $uri;
    }

    public static function buildVmess($uuid, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $config = [
            "{$server['name']}=vmess",
            "{$server['host']}",
            "{$server['port']}",
            'auto',
            "{$uuid}",
            'fast-open=false',
            'udp=true',
            "alterId=0"
        ];

        if (data_get($protocol_settings, 'tls')) {
            $config[] = 'over-tls=true';
            if (data_get($protocol_settings, 'tls_settings')) {
                $tls_settings = data_get($protocol_settings, 'tls_settings');
                $config[] = 'skip-cert-verify=' . (data_get($tls_settings, 'allow_insecure') ? 'true' : 'false');
                if (data_get($tls_settings, 'server_name'))
                    $config[] = "tls-name={$tls_settings['server_name']}";
            }
        }

        switch (data_get($server['protocol_settings'], 'network')) {
            case 'tcp':
                $tcpSettings = data_get($protocol_settings, 'network_settings', []);
                $config[] = data_get($tcpSettings, 'header.type') === 'http' ? 'transport=http' : 'transport=tcp';
                if (data_get($tcpSettings, key: 'header.request.path')) {
                    $paths = data_get($tcpSettings, key: 'header.request.path');
                    $path = is_array($paths) ? $paths[array_rand($paths)] : $paths;
                    $config[] = "path={$path}";
                }
                if (data_get($tcpSettings, key: 'header.request.headers.Host')) {
                    $hosts = data_get($tcpSettings, key: 'header.request.headers.Host');
                    $host = is_array($hosts) ? $hosts[array_rand($hosts)] : $hosts;
                    $config[] = "host={$host}";
                }
                break;
            case 'ws':
                $config[] = 'transport=ws';
                $wsSettings = data_get($protocol_settings, 'network_settings');
                if (data_get($wsSettings, key: 'path'))
                    $config[] = "path={$wsSettings['path']}";
                if (data_get($wsSettings, key: 'headers.Host'))
                    $config[] = "host={$wsSettings['headers']['Host']}";
                break;
            case 'grpc':
                $config[] = 'transport=grpc';
                if ($serviceName = data_get($protocol_settings, 'network_settings.serviceName'))
                    $config[] = "grpc-service-name={$serviceName}";
                break;
            case 'h2':
                $config[] = 'transport=h2';
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $config[] = "path={$path}";
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $config[] = "host=" . (is_array($host) ? $host[0] : $host);
                break;
            case 'httpupgrade':
                $config[] = 'transport=httpupgrade';
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $config[] = "path={$path}";
                if ($host = data_get($protocol_settings, 'network_settings.headers.Host'))
                    $config[] = "host={$host}";
                break;
        }

        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }

    public static function buildTrojan($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $config = [
            "{$server['name']}=trojan",
            "{$server['host']}",
            "{$server['port']}",
            "{$password}",
        ];

        $tlsMode = (int) data_get($protocol_settings, 'tls', 1);
        switch ($tlsMode) {
            case 2: // Reality
                if ($serverName = data_get($protocol_settings, 'reality_settings.server_name')) {
                    $config[] = "sni={$serverName}";
                }
                if ($pubkey = data_get($protocol_settings, 'reality_settings.public_key')) {
                    $config[] = "public-key={$pubkey}";
                }
                if ($shortid = data_get($protocol_settings, 'reality_settings.short_id')) {
                    $config[] = "short-id={$shortid}";
                }
                $config[] = 'skip-cert-verify=' . (data_get($protocol_settings, 'reality_settings.allow_insecure', false) ? 'true' : 'false');
                break;
            default: // Standard TLS
                if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
                    $config[] = "tls-name={$serverName}";
                }
                $config[] = 'skip-cert-verify=' . (data_get($protocol_settings, 'tls_settings.allow_insecure', false) ? 'true' : 'false');
                break;
        }

        switch (data_get($protocol_settings, 'network', 'tcp')) {
            case 'ws':
                $config[] = 'transport=ws';
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $config[] = "path={$path}";
                if ($host = data_get($protocol_settings, 'network_settings.headers.Host'))
                    $config[] = "host={$host}";
                break;
            case 'grpc':
                $config[] = 'transport=grpc';
                if ($serviceName = data_get($protocol_settings, 'network_settings.serviceName'))
                    $config[] = "grpc-service-name={$serviceName}";
                break;
            case 'h2':
                $config[] = 'transport=h2';
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $config[] = "path={$path}";
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $config[] = "host=" . (is_array($host) ? $host[0] : $host);
                break;
            case 'httpupgrade':
                $config[] = 'transport=httpupgrade';
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $config[] = "path={$path}";
                if ($host = data_get($protocol_settings, 'network_settings.host', $server['host']))
                    $config[] = "host={$host}";
                break;
        }

        $config = array_filter($config);
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }

    public static function buildVless($password, $server)
	{
		$protocol_settings = data_get($server, 'protocol_settings', []);

		$config = [
			"{$server['name']}=VLESS",
			"{$server['host']}",
			"{$server['port']}",
			"{$password}",
			
			"udp=true"
		];

		// flow
		if ($flow = data_get($protocol_settings, 'flow')) {
			$config[] = "flow={$flow}";
		}

		// TLS/Reality
		switch (data_get($protocol_settings, 'tls')) {
			case 1:
				$config[] = "over-tls=true";
				$config[] = "skip-cert-verify=" . (data_get($protocol_settings, 'tls_settings.allow_insecure', false) ? "true" : "false");
				if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
					$config[] = "sni={$serverName}";
				}
				break;
			case 2:
				$config[] = "over-tls=true";
				$config[] = "skip-cert-verify=" . (data_get($protocol_settings, 'reality_settings.allow_insecure', false) ? "true" : "false");
				if ($serverName = data_get($protocol_settings, 'reality_settings.server_name')) {
					$config[] = "sni={$serverName}";
				}
				if ($pubkey = data_get($protocol_settings, 'reality_settings.public_key')) {
					$config[] = "public-key={$pubkey}";
				}
				if ($shortid = data_get($protocol_settings, 'reality_settings.short_id')) {
					$config[] = "short-id={$shortid}";
				}
				break;
			default:
				$config[] = "over-tls=false";
				break;
		}

		// network
		switch (data_get($protocol_settings, 'network')) {
			case 'ws':
				$config[] = "transport=ws";
				if ($path = data_get($protocol_settings, 'network_settings.path')) {
					$config[] = "path={$path}";
				}
				if ($host = data_get($protocol_settings, 'network_settings.headers.Host')) {
					$config[] = "host={$host}";
				}
				break;
			case 'grpc':
				$config[] = "transport=grpc";
				if ($serviceName = data_get($protocol_settings, 'network_settings.serviceName')) {
					$config[] = "grpc-service-name={$serviceName}";
				}
				break;
			case 'h2':
				$config[] = "transport=h2";
				if ($path = data_get($protocol_settings, 'network_settings.path')) {
					$config[] = "path={$path}";
				}
				if ($host = data_get($protocol_settings, 'network_settings.host')) {
					$config[] = "host=" . (is_array($host) ? $host[0] : $host);
				}
				break;
			case 'httpupgrade':
				$config[] = "transport=httpupgrade";
				if ($path = data_get($protocol_settings, 'network_settings.path')) {
					$config[] = "path={$path}";
				}
				if ($host = data_get($protocol_settings, 'network_settings.host', $server['host'])) {
					$config[] = "host={$host}";
				}
				break;
			case null:
            case '':
            case 'tcp':
                $config[] = 'transport=tcp';
                break;
            default:
                return '';
		}

		$config = array_filter($config);
		$uri = implode(',', $config) . "\r\n";
		return $uri;
	}

    public static function buildHysteria($password, $server, $user)
    {
        $protocol_settings = $server['protocol_settings'];
        if ($protocol_settings['version'] != 2) {
            return;
        }
        $config = [
            "{$server['name']}=Hysteria2",
            $server['host'],
            $server['port'],
            $password,
        ];
        if ($sni = data_get($protocol_settings, 'tls.server_name')) {
            $config[] = 'sni=' . $sni;
        }
        if (data_get($protocol_settings, 'tls.allow_insecure'))
            $config[] = "skip-cert-verify=true";
        if ($down = data_get($protocol_settings, 'bandwidth.down')) {
            $config[] = "download-bandwidth={$down}";
        }
        $config[] = "udp=true";
        $config = array_filter($config);
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }
    
    public static function buildAnyTLS($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
    
        $config = [
            "{$server['name']}=anytls",
            "{$server['host']}",
            "{$server['port']}",
            "{$password}",
            "udp=true"
        ];
    
        if ($serverName = data_get($protocol_settings, 'tls.server_name')) {
            $config[] = "sni={$serverName}";
        }
         // ✅ 跳过证书校验
         if (data_get($protocol_settings, 'tls.allow_insecure')) {
            $config[] = 'skip-cert-verify=true';
        }
 
        $config = array_filter($config);
    
        return implode(',', $config) . "\r\n";
    }
}
