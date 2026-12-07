# Subscription template placeholder guide

Under System configuration → Subscription templates, choose the placeholders supported by your client. When a user fetches a subscription, the panel fills in that user's nodes, public subscription address or usage. Enter each placeholder exactly as shown, including the leading `$`.

## Nodes and policy groups

- **`$proxies`** (Surge, Surfboard and inline Loon profiles) expands to the node definitions available to the user and supported by the client. Put it on a line of its own in `[Proxy]`. Loon accepts it once.
- **`$proxy_group`** (same clients) expands to a comma-separated list of node names for `[Proxy Group]`. Example: `Nodes = select, DIRECT, $proxy_group`. Loon supports it in select, url-test, fallback and load-balance groups.
- **`$loon_nodes_url`** (remote Loon profiles only) supplies a node-only URL containing `loon_nodes=1`. The default template uses the entry below so users can refresh the Xboard node source independently.

```ini
[Remote Proxy]
Xboard = $loon_nodes_url,enabled=true
```

Define this remote source once and reference it or its filter (`[Remote Filter]` supports `NameRegex`, `NameKeyword`, and `NodeSelect`) in a policy group. To embed nodes instead, remove the remote source and use `$proxies` with a policy group. Loon accepts one of these modes per template.

## Update URL, subscription host and usage

- **`$subs_link`** (Surge and Surfboard) supplies the user's full configuration update URL for that client. Use it on the first line, for example `#!MANAGED-CONFIG $subs_link interval=43200 strict=true`.
- **`$subs_domain`** (Surge, Surfboard and Loon) supplies the public subscription hostname or IP, without the scheme, port, path or token. For example, `https://sub.example.com:8443/edge/s/…` gives `sub.example.com`.
- **`$subscribe_info`** (Surge and Surfboard) supplies a `[Panel]` item's title and content, including the site name, upload, download, remaining and total traffic, and expiration. Use `SubscribeInfo = $subscribe_info, style=info`. Loon reads usage and expiration from the subscription response headers.

**The template controls routing to the subscription host.** To request a direct connection, place this line at the intended priority in `[Rule]`:

```ini
DOMAIN,$subs_domain,DIRECT
```

It expands in place to an exact rule for each public subscription host: `DOMAIN` for hostnames (internationalized domains are normalized to lowercase Punycode ASCII), `IP-CIDR /32` for IPv4, and `IP-CIDR6 /128` for IPv6. Generated IP rules automatically append `,no-resolve` without duplication, while `DOMAIN` rules do not; any other trailing options are preserved in their original order. With `DOMAIN,$subs_domain,REJECT` or a named proxy group, only the host selected for this response is substituted. The seven bundled templates do not add a subscription-specific direct rule by default.

## Clash clients and sing-box

- **`$app_name`** (Clash, Clash Meta/Mihomo and Stash) inserts the site name in YAML string keys and values. For example, use `name: "$app_name"` for a group and `"MATCH,$app_name"` in a rule that refers to it. The panel adds nodes automatically. To filter a group's `proxies` list by node name, enter a delimited regular expression such as `'/Hong Kong|HK/i'`.
- **sing-box** uses JSON. The panel adds node outbounds automatically. In a `selector` or `urltest` group, `include` matches node names, `exclude` removes matches, and `fallback` tries alternatives in order if no nodes remain. Examples: `"include": "Hong Kong|HK"`, `"exclude": "test"`, `"fallback": ["Japan|JP", "direct"]`. The last example assumes an outbound tagged `direct` exists. The panel removes these three helper fields from the generated profile.
