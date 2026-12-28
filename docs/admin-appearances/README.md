# 管理端外观主题

> 当前版本已隐藏管理端外观入口，登录页和后台使用默认样式。以下内容保留供维护参考。已有 JSON 配置仍在，用户端 ZIP 主题可正常使用。

管理端外观对整个站点的管理员登录页和后台生效。每位管理员仍可在右上角选择浅色、深色或跟随系统。用户前台和 Sora 的主题包、配置及发布方式保持原样。

## 使用和切换

1. 在「系统管理 → 主题配置」打开「管理端主题」。页面默认进入「用户端主题」，该标签仍用于上传用户端 ZIP。
2. 选择「上传外观 (.json)」。可以直接使用[完整示例 Ocean Blue](ocean-blue.json)，或使用[只覆盖主色和前景色的紫罗兰](purple.json)。上传后先查看卡片，站点外观保持原样。
3. 点击「启用主题」。服务器确认后，本页立即切换。其他管理员重新打开标签可读到新启用项，整页刷新后同步实际配色。卡片展示主色、背景、侧栏、卡片四种代表色，未填写的颜色沿用内置值。
4. 需要撤销时在「系统默认」卡片点击「恢复默认」。这会保留已上传的主题。内置主题和启用中的主题不能删除。更换同一 ID 的文件时先切到其他主题，确认删除旧项后再上传，也可以换一个新 ID。

保存时可以切换页面。请求尚未完成时，当前后台会话会阻止重复写入。离线提交不会排队。看到“已保存，列表刷新失败”时，已启用的样式仍然有效，点击刷新只重读列表。若请求中断且结果尚未确认，请先核对列表和实际启用项，再决定是否操作。列表本身不会改动当前页面配色。

## 文件格式

保存为 UTF-8 JSON，扩展名为 `.json`。下面是一个仅修改浅色主色与按钮文字的文件。深色模式仍使用面板内置配色。

```json
{
  "schema": 1,
  "id": "pine",
  "name": "松青",
  "light": {
    "primary": "#116252",
    "primary-foreground": "#FFFFFF"
  }
}
```

| 字段 | 要求 |
| --- | --- |
| `schema` | 必填，整数 `1`，表示文件格式版本 |
| `id` | 必填，字符串。仅允许小写英文字母、数字、短横线和下划线。保留 `default` |
| `name` | 必填，1～80 个字符，不能全为空白 |
| `version`、`author`、`description` | 可选字符串，仅用作卡片文字 |
| `light`、`dark` | 可选对象，分别覆盖对应模式下的颜色。值为 `#RRGGBB`，十六进制字母大小写均可 |
| `appearance.radius` | 4～16 的数字，单位 px。省略时保留现有基础圆角 `0.5rem`，其他尺寸由公共样式计算 |
| `appearance.font` | `system` 原系统字体、`sans` 无衬线、`serif` 衬线、`mono` 等宽 |
| `appearance.shadow` | `default` 原卡片阴影、`none` 无、`soft` 柔和、`medium` 中等。仅作用于公共卡片 |

至少填写一项颜色或公共外观。省略的字段继承当前面板的内置样式。切换时会整份替换覆盖项，不继承上一个主题的颜色。字体和圆角对浅深模式共同生效。专用编辑器、仪表盘图表和部分状态标签保留自身样式。

每个文件最多 16 KB，最多 10 个自定义主题。整库按设置层实际编码上限 32 KB（32,768 字节），包括元数据和启用 ID。上传时按最长可用 ID（含 `default`）预留切换空间。超出时可精简描述、删除未用颜色或移除不用的主题。只保存通过校验的声明，不发布原文件，不支持任意 CSS、脚本、模板和远程字体。

### 允许的 33 个颜色键

浅色和深色各自使用下表。可逐项省略，文件内键名不带 `--`。所有颜色的具体写法见[完整 JSON](ocean-blue.json)。

| 位置 | 键名 |
| --- | --- |
| 页面、卡片和浮层 | `background`、`foreground`、`card`、`card-foreground`、`popover`、`popover-foreground` |
| 主次操作和强调 | `primary`、`primary-foreground`、`secondary`、`secondary-foreground`、`muted`、`muted-foreground`、`accent`、`accent-foreground`、`destructive`、`destructive-foreground` |
| 边框、输入和焦点 | `border`、`input`、`input-bg`、`ring` |
| 侧栏 | `sidebar`、`sidebar-foreground`、`sidebar-border`、`sidebar-accent`、`sidebar-accent-foreground` |
| 面板专用 | `xb-surface`、`xb-heading`、`xb-panel`、`xb-raised`、`xb-accent-soft`、`xb-border-accent`、`xb-accent`、`xb-scrollbar` |

## 临时默认与恢复

如果配色难以辨认，将实际后台地址的 `#` 之前加上 `?appearance=default`。以下是示例地址。

```text
https://example.com/实际后台路径?appearance=default#/config/theme
```

临时入口仍需正常登录，仅跳过本次加载的自定义样式。进入管理端主题标签后可主动恢复默认或启用其他主题。仅打开链接、上传、重读列表或重试不会改变站点外观。移除参数并重新加载，核对保存结果。

- 未启用的单项损坏时，列表标记并隔离该项，其他有效主题仍可用。启用项损坏或丢失时，重新加载回退内置外观。系统不会在读取时覆盖原配置。
- 主题库无法解析或集合结构损坏时，登录页使用内置样式，管理端阻止写入。先保存损坏记录的原始副本，核实有效备份，再只恢复 `v2_settings` 中名称为 `admin_appearance` 的记录。
- 直接恢复数据库后，先确认事务已提交，再在同一站点应用环境调用 `app(\App\Support\Setting::class)->flush()`。这会清除系统设置的永久缓存 `admin_settings` 及当前请求快照。正常使用 `admin_setting([...])` 保存会自动清理。缓存连接异常时先恢复连接，不要清空整个 Redis。
- 移除临时参数后重新加载后台，核对启用 ID、列表和实际样式，确认其他设置保持原值。

## 部署和接口

PHP、Blade 和 `public/assets/admin` 应作为一套部署。更新应用代码后按原部署方式重载常驻服务。日常切换外观无需重新构建或重载。无需新增迁移、目录挂载、独立缓存，也无需更新节点端或用户主题。

外观库存于 `admin_appearance` 一个设置键。未配置时使用系统默认，不预写数据。上传、启用、删除共用 `Cache::store('redis')` 下的 `admin_appearance:write` 写锁。多实例部署要让同一站点各实例访问同一主库，并共享 Redis 锁连接、库、缓存前缀和锁键。获取锁后重新读取主库。取锁失败时稍后重试，读取不等写锁。

以下路径相对于站点管理 API 前缀，仅管理员可用。

| 方法与路径 | 作用 |
| --- | --- |
| `GET /theme/appearance` | 返回启用 ID、有效卡片和隔离项标识。失效的启用 ID 返回 `null` |
| `POST /theme/appearance/upload` | 表单字段 `file` 上传单个 JSON |
| `POST /theme/appearance/activate` | 提交 `{"id":"ocean-blue"}` 或 `{"id":"default"}`，返回确认的 `active` 和 `css` |
| `POST /theme/appearance/delete` | 提交未启用的自定义主题 `id`，删除前请确认已有原文件 |

整版回退时一起恢复上一版本的 PHP、Blade 和管理端资源，保留数据库和备份。Xboard-u v2.5.2 会忽略新增的外观配置。
