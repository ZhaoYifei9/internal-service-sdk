# Internal Service SDK

仓库已从个人账号迁至 [new-NG/internal-service-sdk](https://github.com/new-NG/internal-service-sdk)，旧地址自动跳转。[Packagist 包名](https://packagist.org/packages/internal-services/service-sdk)不变。

- 固定九行 HMAC、Secret 加解密和携带 Toolbox Actor/Scopes 的 Signed HTTP 请求；
- data-mid 事件工厂、匿名投放统计、订单脱敏与回执判断，通知设备注册、[语音验证码](docs/voice-otp.md)及飞书 V2 告警；
- AJ 设备与事件 DTO、JSON 客户端和有限重试。可注入 TransportInterface，支持 Swoole 和 Guzzle。

供各国 PHP 7.4 及以上项目复用，不读环境变量，不访问 Redis 或数据库。调用方注入调度器、存储和配置，提供告警 ID 和载荷。Secret 禁止入库或记日志。

## 安装

安装观测与信贷评级从 `0.6.1` 起提供，贷款周期天数从 `0.6.2` 起提供。先确认接收端支持对应字段，再升级调用方。`^0.5` 需修改版本约束，已有锁文件时仅执行 `composer install` 不会升级，请一并提交更新后的 `composer.lock`。

```bash
composer require 'internal-services/service-sdk:^0.6.4'
```

## data-mid

信贷写入评级后用 `RiskLevelEvent::make($country, $app, $user, $sourceId, $ratedAt, $level, $reLoanLevel, $firstLoanScore, $reLoanScore)` 构造[评级事实](tests/fixtures/risk-level-v1.json)，再由异步队列调用 `DataMidClient::reportRiskLevel($event)`，需先部署接收端并授权对应国家的信贷 Client。使用业务 App、贷超账号、信贷评级行 ID 和落库 Unix 秒；首贷和复贷可单独为空。两项模型分可选，建议传入原始十进制字符串以保留精度，零分保留，缺失或非数值转为 `null`。不传测试分、手机号或证件。重试保持原事件，不触发营销。

匿名上报用 `AcquisitionEvent::make($country, $app, $package, $uuid, $fact)` 构造[独立载荷](tests/fixtures/acquisition-v1.json)，
由调用方在异步队列执行 `DataMidClient::reportAcquisition($event)`。先部署接收端，再升级本包和调用方。
打开传 `opened_at`（Unix 秒）、`platform` 与可选设备字段（整数版本会规范成字符串）；查号传 `checked_at`（Unix 秒）和布尔 `account_exists`。
不传手机号或账号，原包和业务包分开。按事件类型、国家、原包、规范化安装标识生成稳定 ID。
只认 HTTP/正文均 200、同 ID 且状态 accepted/duplicate 的回执；失败或异常由队列有限重试，不改变原业务事件校验。

```php
use Internal\ServiceSdk\DataMid\DataMidClient;
use Internal\ServiceSdk\DataMid\EventFactory;

$client = new DataMidClient([
    'base_url' => getenv('MID_GATEWAY'),
    'country_code' => getenv('COUNTRY_CODE'),
    'client_id' => getenv('MID_CLIENT_ID'),
    'secret' => getenv('MID_SECRET'),
    'timeout' => 10,
]);

$events = new EventFactory('NG');
$event = $events->applicationSubmitted('42', '5001', '业务手机号', 'ORDER-001', 'PRODUCT-01', 'Quick Loan');
$response = $client->reportEvent($event->payload());
$accepted = DataMidClient::isEventAccepted($response, $event->eventId());
```

`EventFactory` 生成协议字段、时间和去重键。`EventType`、`EventId`、`OrderContext` 可独立使用。
[订单状态和还款计划](tests/fixtures/order-term-v1.json)可带正整数 `loan_term_days`（1–4294967295）。仅在单位确认为天时向 `OrderContext::fromOrderRow()` 传 `loanTermDays`，不将期数或到期日换算为天数。
从 `0.6.3` 起，这两类事件支持[订单扩展字段 `extra_fields`](docs/order-extra-fields.md)。只发送调用方显式指定的扩展字段。
自定义 `event_id` 必须为 1–64 个 UTF-8 字符，禁止首尾空白和控制字符，保留原文。省略或传 `null` 才自动生成。
周期和扩展字段不改变事件 ID 或去重键。重试必须复用原 ID 和原始载荷，不能给旧事件补字段重发，否则可能被去重或判为冲突。非法 ID 或空批次会在发送前抛出 `InvalidArgumentException`。

`DataMidClient::reportEvent()` 和 `reportBatch()` 返回原始 `HttpResponse`。单条确认要求 HTTP 200、整数 `code=200`、
`data.event_id` 与请求一致且状态为 `queued`、`pending` 或 `duplicate`。受理只代表已落库，后续处理仍可能失败。
批处理断点仅在 `reportBatchResult($events)->isComplete(count($events))` 为真时推进。要同时满足 HTTP 200、
整数 `code=200`、整数 `accepted` 与请求条数一致、整数 `rejected=0` 和 `errors=[]`。回执异常时保留断点。
异步 `DataMidReporter::reportBatch()` 无返回值，部分失败通过注入的日志回调报告。需要逐条处理时使用低层接口。
接收端先支持[回执契约](tests/fixtures/data-mid-receipts.json)，再升级调用方。业务冲突应检查原事件，避免盲目重发。

data-mid 事件字典中的日期时间字段统一为 JSON 整数 Unix 秒。命名工厂会把内置可选字段的纯数字秒值规范为整数，并拒绝日期字符串、浮点数和毫秒时间戳。
`user.overdue.daily.batch_date` 只是国家当地业务日期，继续使用 `YYYY-MM-DD`。

`DataMidReporter` 仅在单事件确认后完成生产端去重，未确认时释放本次租约。
单事件遇到 data-mid 重启窗口常见的 `502/503/504` 时，默认按约 1 秒、3 秒、7 秒（各带 20% 抖动）有限重试；
同一次事件保持稳定 `event_id`，每次 HTTP 请求重新生成 HMAC Nonce 和签名。其他状态、低层 `reportEvent()` 与
批量接口不自动重试。调用方进程退出或长期故障需要调用方自己的持久化 Outbox 和补偿机制。

已有用户登录、历史接入或迁移补偿使用 `userAssetSynced()` 校准中台资产，不得补发 `user.registered`。其中
`app_id` 始终是规则与统计使用的业务逻辑 App，实际安装包通过 `package_app_id` 传递，供设备和短链路由使用。
`source_updated_at`、可选的 `registered_at` 与 `last_active_at` 必须是 Unix 秒时间戳；
国家项目用 `CallableDispatcher` 适配协程，以 `DedupStoreInterface` 适配 Redis；SDK 自身不依赖具体框架或缓存实现。
可通过 `DataMidReporter` 选项 `transient_retry_delays_ms` 覆盖等待序列，传空数组可关闭；测试可注入 Sleeper 与
Jitter，生产默认使用毫秒 `usleep`，在已启用协程 Hook 的 Hyperf 调用方中不会阻塞业务请求线程。

## 内部管理端请求

Toolbox/BFF 调用 data-mid、service-notification 或 service-short-link 管理端时，使用
`SignedHttpClient` 对实际发送的 Method、Path + Query 和原始 Body 字节签名，并通过
`InternalRequestContext` 传递已经由 Toolbox 鉴权的操作人和权限。SDK 不读取 Laravel Request、用户模型或
权限数据，也不会自行授予 Scope。

```php
use Internal\ServiceSdk\Auth\InternalRequestContext;
use Internal\ServiceSdk\Http\GuzzleHttpTransport;
use Internal\ServiceSdk\Http\QueryString;
use Internal\ServiceSdk\Http\SignedHttpClient;

$client = new SignedHttpClient([
    'base_url' => getenv('DATA_MID_BASE_URL'),
    'client_id' => getenv('DATA_MID_CLIENT_ID'),
    'secret' => getenv('DATA_MID_CLIENT_SECRET'),
    'timeout' => 10,
], new GuzzleHttpTransport());

$context = new InternalRequestContext(
    'operator-id',
    'operator@example.com',
    'mid.rules.read,mid.rules.edit',
    'request-id'
);
$path = QueryString::append('/admin/v1/rules', ['country_code' => 'NG']);
$response = $client->request('GET', $path, '', $context);
```

`Idempotency-Key` 等不属于九行 Canonical 的协议 Header 可以通过第五个参数传入；
`X-Internal-*` 和 `X-Request-Id` 禁止从附加 Header 覆盖。

入站将 Method、原始路径、Query、Body 和 Header 传入 `InboundHmacRequest`，用 `clientId()` 查 Secret 后交给 `InboundHmacVerifier::verify()`。
调用方实现 `NonceStoreInterface`（如 Redis `SET NX EX`），为 key 加服务前缀，存储故障时抛异常。验签不代替业务授权。
使用 `InternalHmacSecretCipher` 读写 `v1` 密文需要 `ext-openssl`，并沿用接收服务的 HKDF info 和 AAD。

## 通知设备注册

```php
use Internal\ServiceSdk\Notification\DeviceRegistration;
use Internal\ServiceSdk\Notification\NotificationDeviceClient;

$client = new NotificationDeviceClient([
    'base_url' => getenv('NOTIFICATION_SERVICE_URL'),
    'client_id' => getenv('NOTIFICATION_SERVICE_CLIENT_ID'),
    'secret' => getenv('NOTIFICATION_SERVICE_SECRET'),
    'timeout' => 5,
]);

$client->registerDevice(new DeviceRegistration(
    'install-uuid',
    'NG',
    '5001',
    DeviceRegistration::PLATFORM_ANDROID,
    '当前 Token（至少 20 字节）',
    '2026-07-24T12:00:00.000000+01:00',
    '可选 GAID'
));
```

`DeviceRegistration` 在发出请求前统一规范国家、平台和可选 AAID，并校验通知服务的完整字段、长度和
RFC 3339 时间契约。原有 `register($installUuid, $payload)` 作为低层兼容入口继续保留。

## toolbox 飞书告警

```php
use Internal\ServiceSdk\Toolbox\AlertCatalog;
use Internal\ServiceSdk\Toolbox\FeishuAlertClient;
use Internal\ServiceSdk\Toolbox\FeishuNotifier;

$client = new FeishuAlertClient([
    'base_url' => getenv('FEISHU_BASE_URL'),
    'app_name' => 'country-loan-api',
    'environment' => getenv('APP_ENV'),
    'timeout' => 10,
]);

$notifier = new FeishuNotifier($client, new AlertCatalog([
    'SYSTEM_ERROR' => [
        'id' => 'COUNTRY-SYSTEM-ERROR',
        'description' => '系统错误',
    ],
]));
$notifier->notify('SYSTEM_ERROR', [
    'message' => ['error' => 'example'],
], 1);
```

toolbox 返回 `code=0` 表示已发送，`code=200` 表示规则判定后跳过，两者都属于正常受理。V2 调用失败时，
`FeishuNotifier` 可自动调用旧自定义消息接口兜底，且不会把原始业务 Payload 复制到兜底内容。

## AJ 事件客户端

`AjClient` 统一 `/api/device/ma` 与 `/api/event` 的 JSON 请求、超时、响应解析和有限重试；协程项目可注入非阻塞
Sleeper。`AjEvent` 强制调用方显式传入 `clientVersion`，避免复制国家代码时沿用错误值。订单状态映射、首复贷、
风控判断、SQL、Redis 业务幂等和延迟任务仍属于业务项目。

## 请求上下文与测试

构造函数支持注入 Transport、时钟、Nonce 和 Request ID Resolver。Hyperf 项目可用 Resolver 传递当前请求 ID；
单元测试使用 Fake Transport 验证完整方法、URL、正文和签名，不需要启动公共服务。

默认 `SwooleHttpTransport` 需要 `ext-swoole`，显式注入 `GuzzleHttpTransport` 则需要 `guzzlehttp/guzzle`。

本地先执行 `composer install`，再执行 `composer test`。
