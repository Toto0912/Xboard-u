# Xboard-u 缺陷修复与进度跟踪

> 后续统一进度请见 [DEVELOPMENT-TRACKER.md](DEVELOPMENT-TRACKER.md)。本文保留历史证据，不重复维护实施状态。

审查基线：`31e1745`（2026-12-28）。按编号顺序实施，优先安全和邮件稳定性，再处理登录体验、统计及维护。仅后端，保持原有 API 路径及响应结构；本地完成后再由用户决定发布。

状态：待处理 / 修改中 / 已修改待验证 / 本地回归通过 / 暂缓。本地回归通过不代表已部署或生产环境验证。

**当前进度：15 / 15 已实施，本地全量回归通过；等待发布。**

| 编号 | 优先级 | 问题 | 处理与验收标准 | 状态 |
|---|---|---|---|---|
| BUG-01 | P1 | 管理端与用户端 CAPTCHA 交叉 | 独立会话授权；开启管理验证时未验证的历史会话或用户会话不能访问管理 API；V2 普通用户仍可登录但必须遵守用户验证 | 本地回归通过 |
| BUG-02 | P1 | 过期/被替换验证码及登录邮件仍发出 | 发送前验证挑战有效性，先保存挑战再入队；旧验证码队列兼容 | 本地回归通过 |
| BUG-03 | P1 | 关闭注册或邮箱不符合注册条件仍发验证码 | 统一可提前检查的注册条件，找回密码不受注册关闭影响 | 本地回归通过 |
| BUG-04 | P1 | 邮件发送缺少跨邮箱/IP/全站限制 | 邮箱、IP、全站原子限流；可配置额度；正常请求兼容 | 本地回归通过 |
| BUG-05 | P1 | 系统设置旧缓存永久回填 | 版本化缓存、有限 TTL，批量写入一致性 | 本地回归通过 |
| BUG-06 | P2 | 提醒邮件统计不实 | 实际入队后计数；重复提醒原子去重；区分入队与投递 | 本地回归通过 |
| BUG-07 | P2 | 邮件失败立即重试 | 延时重试、永久错误停止、失效挑战跳过 | 本地回归通过 |
| BUG-08 | P2 | 登录时间不一致 | 所有成功登录统一更新 last_login_at | 本地回归通过 |
| BUG-09 | P3 | 登录历史并发误删 | 安全按最新 20 条及 180 天清理 | 本地回归通过 |
| BUG-10 | P2 | 在线人数与设备统计口径不一致 | 同一设备活跃口径统计 | 本地回归通过 |
| BUG-11 | P2 | 总流量随历史清理减少 | 历史流量汇总与保留策略；不能恢复已经删除的数据 | 本地回归通过 |
| BUG-12 | P2 | 佣金到账与实际打款混淆 | 保留旧字段含义，新增实际打款统计 | 本地回归通过 |
| BUG-13 | P2 | IP 并发注册越过配额 | 原子预留、失败归还，限制成功注册次数 | 本地回归通过 |
| BUG-14 | P3 | 邮件日志、失败作业、过期令牌缺少清理 | 定时清理，保留可配置期限 | 本地回归通过 |
| BUG-15 | P3 | 邮件失败诊断信息不足 | 安全错误阶段/分类、重试与最终状态，禁止记录验证码和 SMTP 密钥 | 本地回归通过 |

## 执行记录

- 2026-12-28：建立清单，尚未部署。

- BUG-01：V1 用户端会话不附加管理 CAPTCHA 证明；V2 按真实角色验证，已开启管理 CAPTCHA 时旧 Token 需重新通过管理端登录。关闭管理验证时保留旧 Token 行为。

- BUG-02：先存储验证码及随机挑战 ID 后入队；每次发送检查缓存是否为当前挑战。新邮件登录任务检查当前链接、账户及密码状态；升级前旧邮件登录任务从旧链接中解析票据并检查有效性。

- BUG-03：注册与注册验证码申请共用注册开启、邮箱后缀、别名和 IP 配额检查；邀请码、注册密码等需提交注册时检查。

- BUG-04：验证码和邮件登录共享额度，默认每邮箱每日 10、每 IP 每小时 20、全站每小时 1000；各项可通过管理配置 API 设置，0 表示关闭该维度，既有 60 秒冷却保持。

- BUG-05：Redis 配置按随机代次缓存 300 秒，保存后切换代次；批量保存使用事务，管理配置 API 一次提交全部普通配置。历史永久缓存不再读取。

- BUG-06：提醒函数返回实际入队结果；流量与过期提醒均原子去重，入队异常释放标识；命令统计明确为入队而非送达。保留 80% 至不足 100% 的原提醒范围。

- BUG-07：失败重试间隔 15 秒、60 秒；SMTP 5xx 与明确模板/配置代码错误不再重试，未知缓存/数据库错误保留重试；挑战失效跳过。

- BUG-08：成功会话写登录记录时单调更新用户 last_login_at，涵盖快捷与邮件链接登录；旧登录流程保留。
- BUG-09：清理以第 20 条记录的时间和 ID 为边界，仅删除更旧记录，避免误删查询之后新增的记录。

- BUG-10：仪表盘通过数据库在线设备索引分批选取候选用户，按 Redis 5 分钟设备快照实际去重统计，取消流量时间过滤。节点上报后的 SQL 同步失败期间可能暂时遗漏候选用户（需后续重报）。

- BUG-11：新增 v2_stat_traffic_archive 迁移，每日全站汇总永久保留（每天仅一行），原节点明细继续保留两个月。清理时分批加锁、同事务累加归档并删除明细；统计及每日流量图合并实时和归档，以每日记录避免月度记录重复计数。上线前已删除的记录无法恢复；需要执行数据库迁移。

- BUG-12：统计接口新增实际打款（按 paid_at，单位分）、上月打款、待审核与待打款（含打款失败、尚未退回）；旧佣金结算字段不改含义。前端如需展示新指标需后续接入。

- BUG-13：沿用原 IP 计数键，改用 AttemptBudget 原子预留、创建失败释放；验证码申请只检查额度，不消耗注册配额。限制采用固定窗口（旧实现逐次延长窗口）。

- BUG-14：每日 03:40 清理邮件日志（90 天）、failed_jobs（30 天）、已过期 Token（过期后 1 天）；三项可通过配置 API 设置，0 表示关闭。部署后定时任务会删除超期数据，升级前应备份。

- BUG-15：新增邮件投递 ID、尝试序号、是否最终、失败阶段/安全分类字段；保留旧查询字段，新增 delivery_id / is_final 筛选。已失效任务不实际投递，写入应用日志，若之前已有失败尝试则关闭其重试状态，不计为已发送邮件。历史记录新增字段为空；需要执行数据库迁移。

## 验证记录

- PHP 8.5.14 / Laravel 13，修改过的 PHP 文件语法检查通过，`git diff --check` 通过。
- 新增专项回归 `BugfixTrackingTest`：5 项、20 个断言通过（失效验证码不投递、提醒去重、SMTP 永久错误分类与脱敏、流量归档及迟到数据累加、登录记录保留）。
- 第一轮扩展回归：61 项中 30 项完成，31 项因本地 Redis 服务停止（Connection refused）出错；待 Redis 启动后重跑。未将环境错误计为功能通过。
- 两项迁移尚未部署：`2026_12_28_000001_create_daily_traffic_archive.php`、`2026_12_28_000002_add_mail_delivery_tracking.php`。
- 仅本地修改，尚未提交、推送、打包或部署。

## ez-admin 管理端适配清单（前端已实现，待与后端联调）

已只读核对当前管理模板：`../xbu-ez-admin`。现有管理 API 路径及旧字段均保留，管理端无需同步发布即可继续使用已有功能。以下以 `/api/v2/{secure_path}` 为管理 API 前缀；不改变代理、加解密或管理员入口设置。

### A. 登录与人机验证（兼容性）

- 对应前端：`src/pages/SignInPage.tsx`、`src/api/config.ts`、`src/lib/api.ts`。
- `GET /api/v2/passport/captcha/config`、`POST /api/v2/passport/auth/login` 请求/响应结构保持不变，现有 Turnstile 密码登录无需改动。
- 开启管理员验证后，无管理 CAPTCHA 证明的旧 Token 请求管理接口将得到 HTTP 403、`message: "Unauthorized"`、`reason: "ADMIN_CAPTCHA_REQUIRED"`。已核对 ez-admin 的现有拦截器会自动退出并回到登录界面，不需要新增前端逻辑才能重新登录。
- 现有邮箱/快捷链接登录分支自动调用 `GET /api/v2/passport/auth/token2Login?verify=...`，没有等待人机验证，也没有提交 CAPTCHA Token。若管理端需要在验证开启时使用该登录方式，前端应等待配置读取完成和验证成功，再将对应提供商 token 随 verify 参数提交；不要提前自动兑换票据。当前密码登录不受此项影响。现有 ez-admin 登录页只支持 Turnstile，其他提供商如需使用，另行适配。

### B. 系统设置（新增 6 个可选数字设置）

- 读取：`GET /api/v2/{secure_path}/config/fetch?key=email`（`data.email`）
- 保存：`POST /api/v2/{secure_path}/config/save`，请求体为扁平字段，按现有保存方式提交。
- 对应前端：`src/api/config.ts` 的 `ConfigMappings.email`、`src/pages/SystemConfigPage.tsx` 邮件设置区。
- 旧版后端可能不返回新增字段。前端建议使用可选类型及默认值，并支持 0（关闭该维度）。

| 字段 | 类型 | 默认值 | 单位/用途 |
|---|---|---:|---|
| auth_mail_daily_per_email | integer | 10 | 每邮箱每天验证码/登录链接发送次数 |
| auth_mail_hourly_per_ip | integer | 20 | 每 IP 每小时认证邮件次数 |
| auth_mail_hourly_global | integer | 1000 | 全站每小时认证邮件次数 |
| mail_log_retention_days | integer | 90 | 邮件日志保留天数 |
| failed_jobs_retention_days | integer | 30 | 失败队列记录保留天数 |
| expired_token_retention_days | integer | 1 | Token 失效后保留天数 |

限流字段范围 0–1000000；保留天数字段 0–3650。0 为禁用。固定窗口额度共享验证码、找回密码、邮件链接登录，不限制管理员批量通知等非认证邮件。

### C. 邮件发送记录（新增状态与查询字段）

- 接口：`GET /api/v2/{secure_path}/mail/log/fetch`
- 对应前端：`src/api/mailLog.ts`、`src/pages/MailLogPage.tsx`。
- 原分页、邮件地址、标题、模板、error、时间及 success/failed 查询保持不变。新增字段均允许为空，历史记录为空。

| 响应字段 | 类型 | 用途 |
|---|---|---|
| delivery_id | string/null | 同一邮件任务的多次尝试共用 ID |
| attempt | integer/null | 当前尝试序号（从 1 开始） |
| is_final | boolean/null | 是否最终结果；历史记录未知 |
| error_stage | string/null | template / mailer / render / delivery |
| error_code | string/null | 安全的错误分类，如 smtp_550、transport_error |

新增查询条件：`delivery_id`、`is_final=1`（最终结果）、`is_final=0`（非最终尝试）。
推荐状态展示：error 为空＝发送成功；error 非空且 is_final 为 false＝等待重试/非最终尝试；error 非空且 is_final 为 true＝最终失败；is_final 为空＝历史失败记录。请不要把分页 total 当作唯一邮件任务数量；原接口仍按投递尝试记录分页。SMTP 接收成功并不保证最终收件箱送达。

### D. 仪表盘与佣金统计（可选展示）

- 现有在线用户/设备、今日/月度/累计流量字段无需修改，后端修正计算口径。历史累计流量从当前仍保留的数据库记录起累计，无法恢复已删除历史。
- 对应前端：`src/api/dashboard.ts`、`src/pages/CommissionManagePage.tsx`。三项金额卡片显示在 `user/commission` 佣金管理页，仪表盘不再显示。
- `GET /api/v2/{secure_path}/stat/getStats` 新增以下字段。所有金额单位为分，不能作为人数或申请数量使用。

| getStats 新字段 | getOverride 对应字段 | 含义 |
|---|---|---|
| currentMonthWithdrawalPaid | commission_month_withdrawal_paid | 本月实际打款金额 |
| lastMonthWithdrawalPaid | commission_last_month_withdrawal_paid | 上月实际打款金额 |
| withdrawalPendingReview | commission_withdrawal_pending_review | 待审核提现金额 |
| withdrawalPendingPayment | commission_withdrawal_pending_payment | 待打款金额，含打款失败尚未退回 |

旧字段 currentMonthCommissionPayout / lastMonthCommissionPayout 仍是佣金结算到账金额，建议 UI 使用“佣金结算”而不是“实际打款”。旧 commissionPendingTotal 是待结算订单数量，不应被新的待审核提现金额直接覆盖。

### E. 发布及复核

- 后端发布前备份数据库；镜像升级需执行两项新增迁移，重启所有队列/Horizon worker。历史归档迁移的 down 会删除已归档的历史数据，不应在归档后直接回滚该表。
- ez-admin 已适配上述前端项目：系统邮件限额/保留期设置、邮件投递诊断状态、登录链接的管理员人机验证及佣金管理页提现统计。新 API 字段使用可选类型，兼容未返回这些字段的旧后端。
- 前端构建通过后再与对应后端联调；前端改动尚未提交、推送或部署。

## 最终验证结果（2026-12-28）

- ServBay PHP 8.5.14，按用户确认启动本地 Redis；测试使用 SQLite 和专用 Redis 测试数据库及模拟邮件，不连接生产服务器。
- 初次全量回归发现一个历史测试仍要求旧的永久缓存方法；已更新其断言，并新增旧缓存迟到回填的回归测试。其后再次验证通过。
- 最新完整回归：`php vendor/bin/phpunit --colors=never --display-skipped`，**588 项，6743 个断言，586 项通过，2 项跳过，0 失败，0 错误**。跳过的是 PostgreSQL 专用 BIGINT/原生预处理流量测试，当前使用 SQLite；未将跳过项目计为通过。
- 专项覆盖：会话验证与旧 Token 自动重新登录、验证码过期/替换、注册条件、共享邮件限额、旧配置代次回填、流量提醒去重、SMTP 5xx 分类与脱敏、登录时间/记录数量、设备快照统计、流量归档及迟到增量、提现打款与待付款统计、IP 配额、数据清理。
- `git diff --check` 通过。实际 SMTP、MySQL/PostgreSQL 生产数据库迁移、高负载并发及现网前端联调仍需发布前环境验证。
- ez-admin 前端执行 `npm run typecheck`、`npm run build` 均通过；Vite 输出一个既有大 chunk 体积提示（Monaco Editor chunk 约 3.47 MB），不影响构建成功。
- 本地浏览器已加载并目视检查 `/#/sign-in`；页面布局正常，浏览器 console 无 error/warn。首次误用 `/login` 路由得到预期 404，改用项目实际路由 `/sign-in` 后正常显示。
- 页面运行需要 Xboard API：本机没有可用的后端 API，Vite 代理请求失败。登录页因此显示“无法读取管理端人机验证配置”，登录按钮保持禁用；这是无后端联调环境的预期保护行为。尚不能验证登录成功、设置保存、邮件日志及仪表盘的真实 API 数据交互，不能将本次页面目视检查记为端到端联调通过。
- 当前仅完成本地前端修改和构建/登录页检查；未提交、未推送、未打包、未部署。
- 后续 UI 调整：将“本月实际打款”“待审核提款申请”“待打款金额”三张金额卡片从仪表盘移至 `user/commission`，使用同一统计 API 与缓存键；处理提现后同步失效统计缓存。ez-admin 最新 `npm run typecheck`、`npm run build` 通过，页面 API 联调仍受后端不可用限制。
