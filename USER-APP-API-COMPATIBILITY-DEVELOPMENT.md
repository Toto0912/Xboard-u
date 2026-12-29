# Xboard-u 原生 User / App API 兼容性整改开发文档

- 日期：2026-12-29
- 目标分支：`codex/module-audit`
- 审查提交：`5e78ae9`
- 本地对照：`upstream/main`（`faec55b`）、`main`（`ee770ea`）
- 状态：C01/C03 已修复，C02/C04/C05 已完成契约验证（未发现需修改项），C06 兼容性回归测试已建立；本地专项及全量 PHPUnit 通过（见第 8 节），第三方 App 实机联调尚未进行。
- 范围：本次为本地源码、路由及 Git 差异审查，尚未进行完整第三方 App 联调。上述上游为本项目已配置的 Xboard-u 上游；若需声明兼容更早的 Xboard 母项目版本，应另行记录准确版本并补充契约测试。

## 1. 项目定位

Xboard-u 是 Xboard 的兼容增强版，而非要求第三方客户端重新适配的独立面板。

将开发范围拆为两个部分：

| 范围 | 原则 |
| --- | --- |
| 原生 User / App API（包括其依赖的 Guest、Passport、Client 公共接口） | 保持既有合法请求的兼容性，第三方客户端无需专门适配 Xboard-u |
| 自有二次开发、新增 API、Admin API | 根据实际需求决定接口、数据模型及业务流程；不强制与上游一致 |
| 节点端通信、插件 | 根据支持范围与版本单独评估，不作为本次 User / App 强制整改范围 |
| 数据库及内部实现 | 可以重构和加固，需保证升级安全、既有数据完整性 |
| 原生业务功能的重大升级 | 允许有明确记录的业务例外；佣金提现见第 3 节 |

兼容不等于保留漏洞、错误计算、越权、无效输入处理或所有历史错误行为。

## 2. 原生 API 契约

对照上述基线中的原生接口，遵循以下规则：

1. 保留 URL、HTTP 方法、认证方式和旧客户端依赖的请求字段。
2. 不将新字段无条件改为必填；未传增强参数时，按既有合法请求处理。
3. 保留已有成功响应的字段、类型、嵌套结构、金额单位、流量单位、时间单位、订单状态枚举；允许增加不冲突的字段。
4. 保留旧订阅客户标识、协议名称、订阅路径和相应文本/YAML 等输出格式；不能统一强制包装成 JSON。
5. 默认配置下保留原有登录等业务流程。若管理员明确启用额外安全功能，允许合理拒绝不满足条件的客户端，不得绕过安全验证；须说明兼容影响。
6. 新增能力优先采用独立接口、可选字段、配置开关或显式新模式。不要仅依据 URL 位于 V1 或 V2 判断是否属于自有接口。
7. 保持 API 鉴权、资金一致性、限流、事务和输入校验。错误响应必须真实表达失败，不能为兼容伪造成功。
8. 如需作出不兼容改变，先记录实际影响及替代入口，区分已确认的业务例外与待评估问题。

### 2.1 接口覆盖清单

以下为重点测试入口，完整清单以基线路由及部署配置为准，而不是仅以本表为准。

| 模块 | 原生重点接口（均以 /api/v1 为前缀） |
| --- | --- |
| 公共配置 | GET /guest/comm/config、GET /guest/plan/fetch |
| 登录注册 | POST /passport/auth/login、register、forget、loginWithMailLink；GET /passport/auth/token2Login |
| 邮件验证 | POST /passport/comm/sendEmailVerify |
| 用户与会话 | GET /user/info、getSubscribe、getStat、checkLogin、getActiveSession；POST /user/changePassword、update、getQuickLoginUrl、removeActiveSession；GET /user/resetSecurity |
| 套餐、订单 | GET /user/plan/fetch；POST /user/order/save、checkout、cancel；GET /user/order/fetch、detail、check、getPaymentMethod |
| 支付配置/回调 | POST /user/comm/getStripePublicKey（原接口保留）；GET /user/comm/config；GET/POST /guest/payment/notify/{method}/{uuid} |
| 订阅、App | GET /client/subscribe、/client/app/getConfig、/client/app/getVersion；另包括站点自定义公开订阅路径 |
| 节点、统计 | GET /user/server/fetch、/user/stat/getTrafficLog |
| 邀请、工单与其他 | GET /user/invite/save、fetch、details；GET /user/ticket/fetch；POST /user/ticket/save、reply、close、withdraw、/user/transfer；以及原有公告、优惠券、礼品卡、知识库、Telegram 接口 |

表中同一组缩写沿用前面完整路径的共同前缀，例如 register 指 /passport/auth/register。V2 中上游原有的公共入口也应纳入基线差异检查。支付方式的实际启用范围仍由项目配置决定，不要求为了兼容新增未使用的支付渠道。

## 3. 已确认的佣金业务例外（不要求恢复旧提现）

保留 Xboard 原生佣金查询、提现和划转的 API 入口。业务操作可以因新版业务规则而失败；不要求重新维护旧工单提现流程。

| 原生接口 | 当前实现 / 保留要求 |
| --- | --- |
| GET /api/v1/user/invite/fetch | 保留原有返佣查询结构及金额单位 |
| POST /api/v1/user/ticket/withdraw | 保留原路径、方法和旧请求字段；当前返回 HTTP 410 + 业务错误，允许维持 |
| POST /api/v1/user/transfer | 保留原路径、`transfer_amount` 请求字段和正常成功返回；按实际业务条件执行或真实失败 |

### 3.1 旧提现入口

文件：`app/Http/Controllers/V1/User/TicketController.php`，方法 `withdraw()`。

当前实际响应：HTTP 410、`status: fail`，`error.code: WITHDRAWAL_ENDPOINT_DEPRECATED`，提示“佣金提现功能已升级，请登录网页端提交提现申请。”（已按本节要求修正）。

要求：

- 保留旧接口，不返回 404 或伪造成功；
- 提示明确改为“佣金提现功能已升级，请登录网页端提交提现申请。”（如已有等效提示，可保留）；
- 不自动创建旧提现工单，不隐式扣减佣金，不将旧请求直接转换为新版提款申请；
- 网页端使用现有独立提现流程（`/user/withdrawal/create`、`fetch`、`detail`、`cancel`、`reply`），保留申请、审核、打款与结果反馈；
- 不要求第三方 App 额外适配新版提现功能。

此项为已批准的业务例外，**C03 不再属于必须恢复旧业务的兼容问题**；只检查提示与无资金副作用。

### 3.2 佣金划转

文件：`app/Http/Controllers/V1/User/UserController.php` 的 `transfer()`，及 `app/Http/Requests/User/UserTransfer.php`。

当前实现允许符合条件的用户将佣金转入普通余额，维护两类流水；余额不足、超出范围等情况正常失败。保留这一能力与安全校验，不能因为旧客户端兼容而取消资金保护，也不需要将全部划转无条件关闭。若后续另行决定限制划转方式，仍须保留旧入口及明确失败响应。网页端要求针对提现，不等于本次强制关闭划转。

## 4. 整改任务清单

| ID | 模块 | 类型 | 优先级 | 状态 |
| --- | --- | --- | --- | --- |
| C01 | 订阅协议筛选 | 已确认行为差异，针对性整改 | P1 | 已修复并验证（恢复空允许列表不过滤兜底） |
| C02 | 登录、人机验证、邮件验证码 | 默认兼容性回归；有问题才改 | P1 | 已验证，未发现需修改项 |
| C03 | 佣金提现、划转 | 已批准业务例外，保留 API | 不恢复旧业务 | 提示文案已修正；已测试（410 结构、无副作用、划转双流水） |
| C04 | 用户支付 | 契约与历史参数回归；有问题才改 | P1 | 已验证，未发现需修改项 |
| C05 | 套餐和订单 | 合法历史数据、周期及续费回归 | P1 | 已验证，未发现需修改项 |
| C06 | API 兼容性测试 | 建立独立回归测试 | P1 | 已建立 `tests/Feature/Compatibility/`（24 tests） |

### C01 订阅协议筛选

文件：`app/Http/Controllers/V1/Client/ClientController.php` 的 `parseRequestedTypes()`、`filterServers()`。

差异：旧版在解析出的允许协议列表为空时不按协议过滤；现版无条件执行严格 `in_array()`，导致传入全部未知协议时没有节点。未传 types 或 types=all 通常仍得到合法类型集合。

整改：原生订阅接口恢复历史兜底语义；保留有效协议/关键词筛选及用户节点权限。若自有功能确实依赖严格空结果，另加明确可选模式（具体字段名待开发确认），不改变默认原生行为。保留上游默认关闭的 IP/Token 订阅限流及安全控制。

验收：省略 types、all、单个支持类型、多个类型、混合支持/未知类型、全部未知类型、关键词筛选；旧路径和自定义公开订阅路径输出保持可用。分别测试空/过期/封禁账号和无权订阅，禁止恢复未授权节点。测试启用限流时的 429 及默认关闭时的兼容。

### C02 登录、人机验证及邮件验证码

文件：
- `app/Http/Controllers/V1/Passport/AuthController.php`
- `app/Http/Controllers/V1/Passport/CommController.php`
- `app/Http/Controllers/V1/Guest/CommController.php`
- `app/Http/Requests/Passport/CommSendEmailVerify.php`
- `app/Services/CaptchaService.php`、`app/Services/Auth/RegisterService.php`、`app/Services/AuthService.php`

当前状态：新验证码范围和 purpose 字段已经存在；purpose 可为空并按邮箱存在性推断用途。默认范围继续针对注册及找回密码，普通用户登录验证默认关闭（未显式配置时）。

要求：
- 旧 App 使用原有登录字段即可登录；保持 auth_data、token 等既有响应结构和鉴权。
- 不强制旧请求提交 purpose、新入口通行证或其他新增字段；保持注册/重置验证码用途隔离及邮箱存在性检查。
- 入口验证只用于设计规定的范围，不误拦旧 App；不能依据可以伪造的 UA 直接豁免已启用的安全验证。
- 显式开启用户登录验证码后，不支持验证码的旧客户端允许合理失败；管理员验证独立控制。
- 保留已确认的找回密码流程：发送验证码时按配置验证，重置密码提交不重复人机验证。
- 保留会话撤销、限流、行锁、邮件投递等安全修复。

验收：默认配置、各场景开关组合、未传 purpose 的已注册/未注册邮箱、显式 register/reset、邮箱重复、旧验证码/用途错误、正常/错误密码、邮件链接、快速登录及合法已登录会话。旧客户端无需新增字段即可完成原本允许的操作。

### C04 用户支付

文件：`app/Http/Controllers/V1/User/OrderController.php`、`app/Http/Controllers/V1/Guest/PaymentController.php`、`app/Services/PaymentService.php`。

当前状态：checkout 新增参数校验、支付名称规范化及可选 `frontend_origin`。未传 origin 时仍调用原返回地址逻辑。

要求：
- 核查旧 trade_no、method、coupon_code 的合法表示；支持原有整数 ID 及合法数字字符串，拒绝畸形参数。
- 保持旧支付方式列表现有字段及客户端可识别的支付标识。对于历史别名，优先内部规范化；若实测外部标识不兼容，再调整输出映射，不破坏当前渠道识别。
- 保持 checkout 的原有 type/data 结构、订单查询与取消逻辑；新增字段可选。
- 保留指定来源白名单、回调签名、并发锁、支付幂等、手续费边界和历史渠道名称快照，不放宽安全边界。
- 仅对当前已支持支付方式做实际验证，不新增 Stripe 等不纳入项目的渠道。

验收：旧请求不传新字段、数字字符串 method、可选券码、余额全额支付、普通支付、失败支付、重复回调、渠道别名、来源未提供/合法/非法；无资金重复扣减，订单状态正确。测试支付沙箱或模拟回调，不使用真实支付。

### C05 套餐及订单

文件：`app/Services/PlanService.php`、`app/Services/OrderService.php`、`app/Http/Controllers/V1/User/PlanController.php`、`app/Http/Controllers/V1/Guest/PlanController.php`、`app/Http/Controllers/V1/User/OrderController.php`、`app/Http/Resources/PlanResource.php`。

当前状态：强化了可售周期、权限组、续费条件、重置包资格、升级折抵与容量检查；原有周期映射仍存在。

要求：不把保护性校验一概撤销；对照基线确认合法的历史套餐及请求仍然可用。若旧数据迁移需要补齐配置，应提供检测/修复路径，不静默修改金额、权限、套餐期限或销售状态。对非法或不可售配置的拒绝不视为兼容问题。

验收：公开和用户套餐列表仍是客户端预期的列表结构；旧周期键及新周期键映射；有效套餐购买、续费、升级折抵、重置流量、一次性套餐；历史合法数据、月末和闰年；金额（分/元按对应原接口）、流量（按原接口单位）、订单状态及时间字段不变；异常数据不错误开通。

### C06 原生 API 兼容性回归测试

建议新增 `tests/Feature/Compatibility/`，测试数据使用隔离的测试数据库与模拟服务，不使用生产数据或配置。

- 从基线建立可审查的路由/契约清单，记录请求方法、参数、类型、默认值、鉴权、成功/失败结构及单位；既有响应字段按契约断言，允许新增不冲突字段。
- 测试请求应模拟不传 Xboard-u 新增字段的旧客户端，同时覆盖新版功能。
- 覆盖第 2.1 节所有类别，优先 C01–C05；直接打开 App 配置、版本接口及订阅文本输出而非只做 JSON 检查。
- 优先复用已有 `CaptchaScopeTest`、`LoginModuleAuditTest`、`WithdrawalModuleAuditTest`、`tests/Feature/Order/` 等测试和 fixture，避免重复搭建；新测试应专门验证对外契约。
- 对 C03 显式断言原提现接口存在、真实失败、无提现工单或扣款副作用；划转成功/失败均验证两个账户余额及流水。
- 可用 phpunit 或项目既有测试命令运行；建议新增测试后使用 `php artisan test tests/Feature/Compatibility` 专项验证，并执行受影响的现有全量回归。实际执行必须使用测试环境配置。
- 记录测试命令、结果、基线提交和失败项；真实第三方 App 联调作为最终补充，不得将静态审查当作实测通过。

## 5. 明确不需要为本次兼容整改回退的功能

- 管理端生成用户、随机初始密码、调账并发控制、分页、统计响应、密钥脱敏、订单操作限制。
- 新增佣金提现、佣金及资金流水、登录记录、会话退出等自有接口。
- 原有接口之外新增的插件图表、REALITY 探测等功能。
- 节点停用撤销协议、WebSocket 待补发、设备快照及流量批次机制：按受支持节点端协议另行验收，无需为 User / App 兼容而回退。
- 内部安全修复、事务与锁、邮件限流、缓存修复、订单金额保护、统计正确性修复。

以上仅表示不要求与上游 Admin 等接口相同，不代表其自身没有缺陷或可以破坏我们自有前端已经约定的接口。

## 6. 实施顺序及合并门槛

1. 建立基线契约和 C01–C06 对应的回归测试（C03 按例外测试）。
2. 处理 C01 已知差异，确认 C03 网页端提现提示；不恢复旧提现机制。
3. 执行 C02、C04、C05 测试，只修复真实的合法旧请求兼容问题；不做无关重构。
4. 执行受影响的回归测试，验证自有网页端增强功能未受影响。
5. 记录实际第三方客户端验证结果、仍有影响的配置和明确例外，再决定合并到 main。

最终验收：默认配置下，既有合法原生核心业务无需客户端适配；重大业务例外可理解、有替代入口且无错误资金操作。所有新增功能和关键安全修复继续有效。

## 7. 相关资料

- 仓库根目录 `DEVELOPMENT-TRACKER.md`、`BUGFIX-TRACKER.md`。
- 同级工作区 `UPDATE-2026-12-28-codex-module-audit.md`、`USER-FRONTEND-API-V1-DEVELOPMENT-2026-12-28.md`。
- `docs/人机验证范围扩展设计与后端接口.md`、`docs/佣金余额流水接口开发文档.md`。
- 本文是专项兼容开发依据；此前审查中将 Admin 变更列为强制 Xboard 兼容问题的建议，以本文新范围为准。

## 8. 实施与验证记录（2026-12-29，本地测试环境）

- 代码修改：
  - C01 `app/Http/Controllers/V1/Client/ClientController.php` `filterServers()`：仅当解析出的允许协议列表非空时才按协议过滤，恢复全部未知协议时的历史兜底；有效协议/关键词筛选与用户节点权限不变。同步更新 `tests/Feature/Admin/SubscriptionResponseHeadersTest.php` 中与文档契约冲突的 `test_unsupported_explicit_types_return_no_nodes`（改为 `test_unknown_explicit_types_fall_back_to_no_type_filter`）。注意：此项与旧审查报告 BUG-017（视“显式请求不存在协议返回所有协议”为缺陷）结论相反，按本文第 2 节原生兼容基线及用户确认的 C01 要求执行。
  - C03 `app/Http/Controllers/V1/User/TicketController.php` `withdraw()`：提示文案统一为“佣金提现功能已升级，请登录网页端提交提现申请。”，仍返回 HTTP 410 + `WITHDRAWAL_ENDPOINT_DEPRECATED`，不建工单、不扣佣金。
- 新增兼容性测试 `tests/Feature/Compatibility/`（6 个文件，24 tests / 483 assertions）：
  - `RouteContractTest`：约 50 条原生 Guest/Passport/User/Client/Payment notify/V2 Passport 路由方法/URI 注册与公开 `/{token}` 订阅路由存在。
  - `SubscriptionCompatibilityTest`（C01）：旧路径与 `/api/v1/client/subscribe` 下省略 types、all、单/多类型、支持+未知混合、全未知（逗号/竖线）、关键词筛选、类型+排除词；过期/封禁/非法 token 403；无权节点不外泄；默认限流关闭。
  - `AuthPassportCompatibilityTest`（C02）：旧字段登录返回 `token/auth_data/is_admin`、Bearer 会话、注册仅三键、重复注册 400、V2 登录；不传 purpose 按邮箱已注册/未注册推断 reset/register 及用途隔离；默认 `user_login` 验证码关闭、注册/找回开启、开启后登录需 `turnstile_token`；`token2Login` 裸 `{data}`、邮件链接发信。
  - `WithdrawalTransferCompatibilityTest`（C03）：旧提现 410、提示文案、无提现/工单/佣金流水副作用，缺参 422 仍无副作用；`/user/transfer` 成功、超额失败无流水、数字字符串可用、畸形值 422，双余额与双流水（`type=commission_transfer` / `transfer`）正确。
  - `OrderPaymentCompatibilityTest`（C04）：支付方式字段与 `EPay` 标识；旧 `month_price` 下单金额 1000 分；checkout 整数/数字字符串 method 返回裸 `{type:1,data}`、网关参数与回调地址、畸形 422、无效渠道 400 订单保持 pending；零元单 `{type:-1,data:true}` 转 processing；旧小写回调路径 `notify/epay/{uuid}` 验签入账及 `handling_amount`。
  - `PlanOrderCompatibilityTest`（C05）：公开/用户套餐列表 8 个旧价格键（分）与流量/设备/售旗标/模板变量；7 个旧周期键下单存储周期与金额、新购/续费（`TYPE_RENEWAL`）/重置（`TYPE_RESET_TRAFFIC`）类型；订单列表/详情/check 回显旧周期与 `plan.month_price`；取消订单；周期映射及非法周期/无效券/不可售周期 400/422 无副作用。
- 执行结果：
  - `php vendor/bin/phpunit tests/Feature/Compatibility --no-coverage` → **OK (24 tests, 483 assertions)**。
  - `php vendor/bin/phpunit --no-coverage` 全量 → **OK (758 tests, 8535 assertions, 2 skipped)**（原基线 734 tests / 8052 assertions）。
- 未覆盖/待补充：真实第三方 App 实机联调、真实 SMTP 与人机验证服务、真实支付沙箱/回调；如需声明兼容更早 Xboard 母项目版本，需另固定版本补充契约测试。

