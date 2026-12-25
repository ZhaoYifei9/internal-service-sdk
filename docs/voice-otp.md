# 埃塞语音验证码

本功能从 `0.6.4` 起提供。按[安装说明](../README.md#安装)升级后，用 `composer show internal-services/service-sdk` 确认实际版本。

先部署[通知接口](https://github.com/new-NG/service-notification/blob/master/docs/integration.md#语音验证码)并取得服务权限。构造参数沿用[通知设备客户端](../README.md#通知设备注册)的 base_url、client_id、secret、timeout 和可选 TransportInterface。

```php
use Internal\ServiceSdk\Notification\VoiceOtpClient;

$client = new VoiceOtpClient($config, $transport);
$id = VoiceOtpClient::newId();
// 需要跨进程恢复时，先按本次发送意图保存 $id，再向通知服务发起请求。
$status = $client->send($phone, $code, $id);
```

只传 `send($phone, $code)` 也可自动生成编号，成功时使用返回的 `id`。选择 `get($id)` 查单，尚未交给线路时可尝试 `cancel($id)`。语音验证码权限独立于通知设备登记。响应和错误码见[通知 OpenAPI](https://github.com/new-NG/service-notification/blob/master/openapi.yaml)，原始字节见[测试向量](../tests/fixtures/voice-otp-hmac.json)。

传输失败或服务拒绝会抛出 `Internal\ServiceSdk\Exception\VoiceOtpException`，调用 `id()`、`statusCode()`、`remoteCode()` 获取原编号及失败类型。结果不确定时只查询原编号，不以新编号自动重拨。入参或本地配置无效时抛出 `InternalServiceException`。响应只描述电话进度，验码仍由业务方完成。禁止把验证码、完整号码或密钥写入请求编号、日志、追踪和告警。
