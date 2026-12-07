# 订阅模板占位符指南

在「系统配置 → 订阅模板」中，按客户端选用下列占位符。面板在用户获取订阅时填入该用户的节点、公开订阅地址或用量。占位符按下列拼写填写，包括开头的 `$`。

## 节点与策略组

- **`$proxies`**（Surge、Surfboard、Loon 内嵌模式）展开为当前用户可用且客户端支持的节点定义。在 `[Proxy]` 中单独写一行。Loon 只允许一处。
- **`$proxy_group`**（同上）展开为逗号分隔的节点名称，供 `[Proxy Group]` 引用。例如 `节点选择 = select, DIRECT, $proxy_group`。Loon 支持在 select、url-test、fallback 和 load-balance 组中使用。
- **`$loon_nodes_url`**（仅 Loon 远程模式）是当前用户带 `loon_nodes=1` 的纯节点订阅地址。默认模板采用以下写法，用户可在 Loon 中单独刷新 Xboard 节点源。

```ini
[Remote Proxy]
Xboard = $loon_nodes_url,enabled=true
```

同一份 Loon 模板中，远程源只定义一次，策略组引用该源或对应的筛选器（`[Remote Filter]` 支持 `NameRegex`、`NameKeyword` 和 `NodeSelect`）。改用内嵌节点时，移除这个远程源，改用 `$proxies` 配合策略组。两种模式不能混用。

## 更新地址、订阅主机与用量

- **`$subs_link`**（Surge、Surfboard）生成当前用户对应客户端的完整配置更新地址。放在模板首行，例如 `#!MANAGED-CONFIG $subs_link interval=43200 strict=true`。
- **`$subs_domain`**（Surge、Surfboard、Loon）是公开订阅地址的主机名或 IP，不包含协议、端口、路径或 token。例如 `https://sub.example.com:8443/edge/s/…` 对应 `sub.example.com`。
- **`$subscribe_info`**（Surge、Surfboard）生成 `[Panel]` 信息项的标题和内容，包括站点名称、上下行流量、剩余与套餐总量、到期时间。写法为 `SubscribeInfo = $subscribe_info, style=info`。Loon 从订阅响应头读取用量和到期时间。

**订阅地址如何分流，由模板中的规则决定。** 如需明确直连，在 `[Rule]` 的目标位置写入：

```ini
DOMAIN,$subs_domain,DIRECT
```

这行会原位展开为各公开订阅主机的精确规则，域名使用 `DOMAIN`（国际化域名自动转为小写 Punycode ASCII），IPv4 使用 `IP-CIDR /32`，IPv6 使用 `IP-CIDR6 /128`。生成的 IP 规则会自动补全 `,no-resolve`（不重复追加），`DOMAIN` 规则不自动添加 `no-resolve`，其余行末选项按原顺序保留。写成 `DOMAIN,$subs_domain,REJECT` 或指定代理组时，只代入本次选中的一个主机。七份内置模板默认均不添加订阅地址专用直连规则。

## Clash 系列与 sing-box

- **`$app_name`**（Clash、Clash Meta/Mihomo、Stash）替换 YAML 字符串键和值中的站点名称。例如组名写 `name: "$app_name"`，引用它的规则写 `"MATCH,$app_name"`。面板会自动填入节点；组的 `proxies` 列表可用带分隔符的正则筛选节点名，例如 `'/香港|HK/i'`。
- **sing-box** 使用 JSON。面板自动填充节点出站；在 `selector` 或 `urltest` 组上可以设置 `include`（按节点名称匹配）、`exclude`（排除匹配项）和 `fallback`（筛选为空时依次寻找可用项）。例如 `"include": "香港|HK"`、`"exclude": "测试"`、`"fallback": ["日本|JP", "direct"]`。最后一个示例假定模板已有名为 `direct` 的出站。生成配置时面板会移除这三个辅助字段。
