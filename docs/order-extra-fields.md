# 订单上报：按需增加业务字段

适用于 `EventFactory` 和 `DataMidReporter` 的 `applicationSubmitted()`、`applicationStatusChanged()`、`repaymentScheduled()`。最后一个参数是可选的 `$orderContext`，原有调用保持不变。

申请事件要求 `0.6.5`，状态和计划的扩展入口要求 `0.6.3`。用 `composer show internal-services/service-sdk` 确认实际版本。先确认接收端能处理新字段，再更新并核对调用方的依赖锁。

## 示例：增加分期期数

假设业务已确认这笔贷款为 28 天、分 3 期。贷款天数仍走原有字段，分期期数由业务方单独指定。

```php
use Internal\ServiceSdk\DataMid\OrderContext;

// 原有写法不变；真实业务中用已核对单位的订单数据。
$context = OrderContext::fromOrderRow(['loanTermDays' => 28]);

// 只加这一行。没有扩展需求时直接省略。
$context['extra_fields'] = ['installment_count' => 3];

// 在原有申请成功调用上附加，不另发事件，不在状态变化、展期或还款时重复报周期。
$reporter->applicationSubmitted($userId, $appId, $phone, $orderNo, $productId, $productName, $context);
```

接收端读取 `data.installment_count`，和 `data.loan_term_days` 同级。不会收到 `data.extra_fields`。期数只是示例，不代表中台已配置该字段。申请事件的上下文仅取约定天数和显式扩展，产品信息沿用原参数，不携带到账额、到期日或收款账户。状态和还款计划可用自己的上下文另传所需扩展。

## 接入约定

- **先取标准字段，再加扩展**。`fromOrderRow()` 和 `normalize()` 只保留原有白名单。不要把扩展放在原始订单行里，也不要在添加扩展后再次调用这两个方法。普通上下文中直接添加的未知键仍会被过滤。
- **只选业务需要的非敏感字段**。禁止传整行记录、完整卡号、手机号、证件、密钥或凭据。SDK 拦截常见敏感字段名，但无法判断任意值的真实含义。银行卡仍通过原有 `bank_last4` 传末四位。
- **字段名**使用小写英文字母开头的下划线命名，允许数字，不超过 80 个字符，不允许连续或结尾下划线。不得复用事件公共字段、当前事件的内置字段、订单保留字段或 `extra_fields`。
- **值**支持 UTF-8 字符串、整数、有限浮点数和布尔值。保留 `0`、`false` 和空字符串；`null` 跳过。不要传嵌套结构。字段类型、单位由业务和中台约定，时间请传整数 Unix 秒。见[输入与输出示例](../tests/fixtures/order-extra-fields-v1.json)。
- **处理错误**：扩展格式错误、字段名受保护或值非法时，SDK 在发送前抛出 `InvalidArgumentException`，整条事件不发送。请在上报边界处理异常，不把敏感值写入日志。
- **中台使用**：SDK 只负责传递。要用于规则、订单资产或报表，按需要在中台配置事件字段或增加处理逻辑；不会自动建列。只对新事件启用，重试沿用原事件 ID 和原始载荷，不给已受理的事件追加字段重发。
