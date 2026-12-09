# internal-service-sdk 协作说明

- **运行边界**：本包为纯 PHP ≥ 7.4 零重型依赖公共 SDK，不得读取环境变量、访问 Redis 或数据库；调用方自行注入传输层、缓存与配置。严禁在代码、测试或文档中写入真实 Secret、Token 或客户资料。
- **九行 HMAC 唯一协议红线**：内部 HTTP 调用和 Webhook 统一使用 `X-Internal-*` 固定九行 Canonical Request（Method/Path/BodyHash/Timestamp/Nonce/Client/Actor/Name/Scopes）、单 Client Secret 与防重放接口。禁止增加 Key ID、服务自定义签名头、旧验签兼容或第二种 Canonical 算法。
- **契约同步**：任何协议或公开接口变化须同步更新共享测试向量、`README.md`、`CHANGELOG.md`（SemVer 发包记录）以及受影响的调用方与接收方。
- **文档与交付**：`README.md` 控制在 180 行 / 12000 字符内，遵循公共目录门禁；走分支与 PR 合并 `master`，提交前通过 `git diff --check` 与 `composer test`（及 PHP 7.4 兼容检查）。
