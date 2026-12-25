# Changelog

## 0.6.5 - 2026-12-25

- 申请成功事件 `applicationSubmitted()` 可通过末尾可选上下文上报约定天数 `loan_term_days` 和[显式扩展字段](docs/order-extra-fields.md)。旧调用、事件 ID、重试与去重方式不变。先升级中台接收端，贷超只在申请成功时提供天数。

## 0.6.4 - 2026-12-25

- 新增 [VoiceOtpClient](docs/voice-otp.md)，提供埃塞语音验证码发送、原单查询和取消。保留 PHP 7.4 及现有传输和签名约定。

## 0.6.3 - 2026-12-25

- 订单状态和还款计划支持可选的 [`extra_fields`](docs/order-extra-fields.md)。业务方显式选取的普通字段写入 `data`，不改变现有方法签名、默认载荷、事件 ID、去重键或订单行白名单。无需修改旧调用。

## 0.6.2 - 2026-12-24

- 订单状态与还款计划支持[可选的贷款周期天数](README.md#data-mid) `loan_term_days`。不从期数推断天数，不改变事件 ID 和去重键，历史重试沿用原始载荷。处理数字字符串不再依赖 `ctype_digit`。
- 仓库迁至 [new-NG/internal-service-sdk](https://github.com/new-NG/internal-service-sdk)，同步更新 Packagist 仓库地址及 Composer 主页、源码和问题反馈链接。包名仍为 `internal-services/service-sdk`。

## 0.6.1 - 2026-12-19

- 增加信贷评级事实（首贷、复贷等级及各自可空的模型分）的构造、签名与同步回执核对，先部署接收端 `/report/risk-level`，再升级信贷调用方。
- 新增[匿名安装事实](README.md#data-mid)构造与签名上报，独立校验载荷和对应回执，不改变业务事件、鉴权和依赖。接收端须先支持 `/report/acquisition`。

## 0.6.0 - 2026-12-14

- data-mid 上报只在[回执契约](README.md#data-mid)明确确认后完成去重或推进断点。新增 `DataMidClient::isEventAccepted()`，低层接口仍返回原始响应。
- 单条回执缺失、业务失败或 ID 不符时释放生产端租约。同步和异步批量共同检查计数与错误列表，失败日志仅保留必要摘要。自动重试仍仅限高阶单条收到 502、503、504。
- 上报前拒绝非法 ID 和空批次。自定义事件若依赖空字符串生成 ID，应改为传 `null` 或省略 ID。先升级 data-mid 接收端，再更新调用方。九行 HMAC、PHP 最低版本和依赖保持不变。

## 0.5.0 - 2026-12-08

- 新增服务端 HMAC 验签和可注入的 Nonce 存储接口，沿用现有九行签名协议。重复请求或防重放存储不可用时拒绝请求；业务授权仍由接收服务负责。
- 新增可选的 Secret 加解密工具，兼容现有 `v1` 密文。仅使用此工具时需要 `ext-openssl`；现有客户端接口及 PHP 7.4 最低要求不变。

## 0.4.2 - 2026-08-20

- `DataMidReporter` 对单事件上报的 `502/503/504` 增加 1 秒、3 秒、7 秒带抖动的有限重试；同一事件保持稳定
  `event_id`，每次尝试重新生成 HMAC Nonce 与签名。其他 HTTP 状态、低层客户端、批量接口和 Transport 异常
  不自动重试；该能力只覆盖 data-mid 短暂重启，不替代调用方持久化 Outbox。
- 收紧 data-mid 日期时间 Payload：命名工厂统一输出 JSON 整数 Unix 秒时间戳，资产同步和注册的可选时间字段
  会规范纯数字秒值并拒绝日期字符串、浮点数及毫秒时间戳；逾期 `batch_date` 保持 `YYYY-MM-DD` 业务日期。

## 0.4.1 - 2026-08-06

- 增加 `user.asset.synced` 命名事件与高阶上报入口，幂等同步已有用户资产，并明确区分业务逻辑 `app_id` 与实际安装 `package_app_id`；该事件不表示新注册。

## 0.4.0 - 2026-07-24

- 增加 `DataMidReporter`、可注入调度器与生产端去重租约，统一命名事件、失败释放和批量结果判断。
- 增加飞书 `AlertCatalog`、`FeishuNotifier` 与结构化结果，统一 V2 告警和旧接口安全兜底。
- 增加 AJ 设备/事件 DTO 与可配置重试客户端；国家必须显式提供 `clientVersion`。
- 增加支持原始 Body、稳定 Query、Actor/Scopes、Request ID 和附加 Header 的 `SignedHttpClient`。
- 增加 `InternalRequestContext` 与 `QueryString`，统一 Toolbox/BFF 管理端代理的签名输入。
- 增加可选 `GuzzleHttpTransport`，并将 Swoole 从 Composer 强制依赖调整为按运行时选择。
- `SignedJsonClient` 改为复用 Signed HTTP 核心，保持现有 data-mid 与通知设备调用接口兼容。

## 0.3.1 - 2026-07-24

- 将规范仓库迁至 `ZhaoYifei9/internal-service-sdk`，准备通过 Packagist 公开分发。
- 安装方式收敛为标准 Composer 包，不再要求业务仓库配置 VCS 地址或 GitHub 凭证。
- 对公开历史和示例完成隐私清理，Git 元数据统一使用 GitHub noreply 邮箱。

## 0.3.0 - 2026-07-24

- 增加通知设备注册强类型契约，统一字段规范、平台常量及调用前校验。
- 增加 `registerDevice()` 高层入口，并保留 `register()` 低层兼容调用。

## 0.2.0 - 2026-07-24

- 将 data-mid 稳定事件类型和确定性事件 ID 生成器纳入 SDK。
- 增加事件工厂与 PreparedEvent，统一用户、设备、借款和逾期事件 Payload。
- 增加订单消息上下文白名单及银行卡末四位脱敏。
- 增加批量上报结果解析，统一完整接收判断和首条拒绝原因读取。

## 0.1.1 - 2026-07-24

- 兼容 toolbox 旧飞书接口成功时返回空响应。
- 包元数据与 PHP 命名空间保持组织中立。

## 0.1.0 - 2026-07-24

- 提供统一九行 Canonical Request HMAC-SHA256 签名。
- 提供 data-mid 单事件与批量事件 HTTP 客户端。
- 提供 service-notification 设备注册客户端。
- 提供 toolbox-service 飞书 V2 告警与自定义消息客户端。
- 提供可替换 Transport 和默认 Swoole 协程 HTTP 实现，兼容 PHP 7.4。
