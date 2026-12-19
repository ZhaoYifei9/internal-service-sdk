<?php

declare(strict_types=1);

namespace Internal\ServiceSdk\DataMid;

use InvalidArgumentException;

/** 信贷评级只用于投放统计；不接受手机号、证件、分数或可扩展业务载荷。 */
final class RiskLevelEvent
{
    public const TYPE = 'user.risk_level.updated';

    /** 以一国信贷库的评级行标识重试；同一行的首贷和复贷结果一次发送。 */
    public static function make(
        string $country,
        string $app,
        string $user,
        string $sourceId,
        int $ratedAt,
        string $level,
        string $reLoanLevel
    ): array {
        $country = strtoupper($country);
        if (!in_array($country, ['BD', 'ET', 'GH', 'NG', 'ZA'], true)
            || !preg_match('/^[1-9][0-9]{0,7}$/D', $app)
            || !preg_match('/^[1-9][0-9]{0,19}$/D', $user)
            || !preg_match('/^[1-9][0-9]{0,19}$/D', $sourceId)
            || $ratedAt <= 0 || $ratedAt > 253402300799) {
            throw new InvalidArgumentException('Invalid credit rating identity');
        }
        $level = strtoupper(trim($level));
        $reLoanLevel = strtoupper(trim($reLoanLevel));
        if ($level === '' && $reLoanLevel === '') {
            throw new InvalidArgumentException('Empty credit rating');
        }
        foreach ([$level, $reLoanLevel] as $grade) {
            if ($grade !== '' && !preg_match('/^[A-Z][A-Z0-9+-]{0,7}$/D', $grade)) {
                throw new InvalidArgumentException('Invalid credit rating');
            }
        }

        return [
            'event_id' => hash('sha256', implode("\n", [self::TYPE, $country, $sourceId])),
            'event_type' => self::TYPE, 'country_code' => $country, 'app_id' => $app,
            'user_id' => $user, 'source_id' => $sourceId, 'rated_at' => $ratedAt,
            'level' => $level, 're_loan_level' => $reLoanLevel,
        ];
    }

    /** 队列重试使用原始事件，不能用当前时间重建，也不接受跨国、额外或非规范字段。 */
    public static function validate(array $event, string $country): void
    {
        foreach (['app_id', 'user_id', 'source_id', 'level', 're_loan_level'] as $key) {
            if (!is_string($event[$key] ?? null)) {
                throw new InvalidArgumentException('Invalid credit rating envelope');
            }
        }
        if (!is_int($event['rated_at'] ?? null)) {
            throw new InvalidArgumentException('Invalid credit rating time');
        }
        $expected = self::make($country, $event['app_id'], $event['user_id'], $event['source_id'],
            $event['rated_at'], $event['level'], $event['re_loan_level']);
        ksort($event);
        ksort($expected);
        if ($event !== $expected) {
            throw new InvalidArgumentException('Inconsistent credit rating event');
        }
    }
}
