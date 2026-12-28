# xboard-u

基于 [cedar2025/Xboard](https://github.com/cedar2025/Xboard) 的面板二次开发项目，搭配 [xboard-node-u](https://github.com/Toto0912/xboard-node-u) 使用。管理端和用户端界面均已开源。

---

## 最新版本

<!-- 此处只保留最新版本的更新摘要。各版本的详细功能和升级步骤写入《v2.4 起的功能与升级说明》。 -->

[v2.5.3](docs/v2.4%20-%20lastest%20二次开发功能说明.md#v253) 新增三项功能。

- 编辑 VLESS 或 Trojan 节点时，点击 Dest 旁的「探测」，即可查看 **REALITY 目标的 TLS 握手和证书信息**。
- 在「系统管理 → 系统配置 → 安全设置」中，可按 IP 或 Token **限制订阅拉取频率**。两项默认关闭。
- 插件的只读页面支持**折线图、柱状图和面积图**。安装并启用[流量趋势示例](docs/plugin-examples/README.md#流量趋势)后，可按日查看全站节点的上传量、下载量和总流量。

[v2.4 起的功能与升级说明](docs/v2.4%20-%20lastest%20二次开发功能说明.md)

---

支持以往版本的全部功能，详见 [v1.0 - v2.3 二次开发功能说明](docs/v1.0%20-%20v2.3%20二次开发功能说明.md)。
  - **HY2 端口跳跃与带宽／伪装**：支持连接／服务连续端口范围、固定或随机跳跃间隔及节点端自动转发（详见 [HY2 端口跳跃](docs/HY2-PORT-HOPPING.md)），并支持 [带宽方向换算与 Masquerade 伪装](docs/HYSTERIA2.md)。
  - **CDN 套用（客户端／服务端分离）**：支持推送到客户端的订阅参数与下发到节点的服务端监听参数分别设置与一键同步（详见 [CDN 套用](docs/v1.0%20-%20v2.3%20二次开发功能说明.md#v200)）。
  - **现代客户端订阅转换与默认模板升级**：补齐 Clash Meta / Mihomo 与 Stash 的 [XHTTP 上下行分离](docs/v1.0%20-%20v2.3%20二次开发功能说明.md#v111)，为 Mihomo / Stash Reality 订阅自动启用 `X25519MLKEM768` 密钥交换，完善新版 Surge（VLESS / XHTTP / TUIC / HY2）与旧版 Clash 兼容，并刷新 Sing-box、Clash、Clash Meta / Stash、Surge 默认订阅模板。
  - **自定义出站、路由与 Fallback 回落**：支持 Sing-box / Xray 原生[自定义出站](docs/CUSTOM-OUTBOUNDS.md)与[自定义路由](docs/CUSTOM-ROUTES.md)（兼容旧面板格式），以及 VLESS / Trojan [Fallback 回落](docs/v1.0%20-%20v2.3%20二次开发功能说明.md#v112)。
  - **双栈监听与在线／统计优化**：默认下发双栈监听 `listen_ip: "::"`，优化设备快照同步、队列预算与流量写入，并将节点「在线人数」调整为按最近 10 分钟内单次上报达 64 KiB 门槛去重统计。

---

## 🚀 Quick Start

适合使用 SQLite 快速部署全新面板。请先安装 Git、Docker 和 Docker Compose v2，在终端执行：

```bash
git clone -b main --depth 1 https://github.com/Toto0912/Xboard-u.git && \
cd Xboard-u && \
cp compose.sample.yaml compose.yaml && \
touch .env && \
docker compose run -it --rm \
    -e ENABLE_SQLITE=true \
    -e ENABLE_REDIS=true \
    -e ADMIN_ACCOUNT=admin@example.com \
    xboard php artisan xboard:install && \
docker compose up -d
```

> 安装后访问：`http://服务器IP:7001`。请保存安装时显示的管理员邮箱、密码和管理后台地址。
>
> `admin@example.com` 可替换成自己的管理员邮箱。已有面板请使用迁移指南，不要重新初始化。

---

### 更新

使用这三项新功能无需升级节点端。请先查阅 [v2.5.3 升级说明](docs/v2.4%20-%20lastest%20二次开发功能说明.md#升级到-v253)，按当前面板版本确认是否需要执行数据库迁移。

备份数据库、`.env`、主题和插件目录，保留现有目录挂载。

- 若面板镜像使用 `latest` 标签，直接执行以下命令即可拉取并更新至最新正式版。
- 若面板镜像固定了版本号，请先将标签改为 `v2.5.3`。

在原安装目录执行以下命令。

```bash
docker compose pull && docker compose up -d
```

如需执行插件相关的数据库迁移，请在容器日志中确认迁移已完成。

旧面板镜像由 Docker 管理，Linux 默认存放在 `/var/lib/docker`（经典存储驱动）或 `/var/lib/containerd`（containerd 镜像存储）。如需清理，可在更新前用 `docker compose images -q xboard` 记下镜像 ID，确认新版运行正常后用 `docker image rm <旧镜像ID>` 删除旧镜像。

---

## 📖 安装与迁移

- [使用 aaPanel + Docker 部署（推荐，MySQL）](docs/AAPANEL-MYSQL-UPGRADE.md)
- [从原版 Xboard 迁移到 xboard-u](docs/UPGRADE-XBOARD-U.md)

---

## 插件开发

开发者无需修改 Xboard-u 核心源码，就可以通过插件监听面板事件、自动处理工单、在管理端添加菜单和业务页面，或将已有数据绘制成统计图表。

### 实际应用参考

以下是开发者可以根据业务需求自行实现的插件功能。

| 自定义功能 | 实现效果 |
| --- | --- |
| Telegram 工单通知 | 用户提交工单后，自动通知指定管理员或客服群组 |
| 工单自动分类 | 根据工单内容，将问题归入「支付异常」「节点故障」等分类 |
| AI 自动回复 | 接入 AI 大模型，自动解答用户常见问题 |
| 工单自动分配 | 根据业务类型，将工单分配给不同客服 |
| 服务器续费管理 | 在后台新增管理页面，记录服务器租金、供应商及到期时间 |
| 套餐销量排行 | 用柱状图对比各套餐的已支付订单数 |
| 用户增长趋势 | 用折线图展示每日新增用户数量 |
| 节点流量统计 | 对比各节点的流量消耗，查看用量随时间的变化 |

### 开发指南与示例

插件开发者可沿用原版 Xboard 的 `admin_menus` 和 `admin_crud` 声明添加菜单、生成列表和表单。Xboard-u 还支持在只读页面通过 `chart` 声明绘制折线图、柱状图和面积图，无需重新编译管理端。

- [插件开发指南](docs/PLUGIN-DEVELOPMENT.md)
- [插件开发示例及 ZIP 下载](docs/plugin-examples/README.md) · [工单事件标记](docs/plugin-examples/README.md#工单事件标记) · [公告分类](docs/plugin-examples/README.md#公告分类) · [流量趋势](docs/plugin-examples/README.md#流量趋势)
- [插件功能验收记录](docs/plugin-examples/VERIFICATION.md)

> 请只安装可信的 PHP 插件。禁用插件会隐藏菜单并保留数据，卸载可能删除插件业务数据。

---

## 节点手动证书

进入节点的「高级设置 → 证书配置」，按证书所在位置选择模式。

| 模式 | 填写内容 | 下发给节点的字段 |
| --- | --- | --- |
| 粘贴 PEM 证书 | 完整证书链和私钥，保留 PEM 首尾标记和换行 | `content` · `cert_content`、`key_content` |
| 节点文件路径 | 节点进程可读取的证书和私钥文件路径。使用 Docker 时填写节点容器内的路径 | `file` · `cert_file`、`key_file` |

旧版 `Manual / File` 中成对填写的 PEM 或文件路径会在下次下发时自动识别，无需重新保存。切换模式并保存后，面板会清除另一种手动模式的证书和私钥字段。

---

## 自定义出站与路由

以下内容在面板的节点高级设置中填写，不在本地服务器配置文件中填写。

- [自定义出站](docs/CUSTOM-OUTBOUNDS.md)
- [自定义路由](docs/CUSTOM-ROUTES.md)

HY2 配置：[带宽与伪装](docs/HYSTERIA2.md) · [端口跳跃](docs/HY2-PORT-HOPPING.md)。

---

## 许可

沿用 [MIT License](LICENSE)，保留上游版权信息。版本变化见 [CHANGELOG](CHANGELOG.md)。
