<?php

declare(strict_types=1);

namespace Internal\ServiceSdk\DataMid;

use InvalidArgumentException;

/** 匿名安装事实独立于用户事件；只允许这两个入口，不携带手机号、账号或任意扩展载荷。 */
final class AcquisitionEvent
{
    public const OPEN = 'app.first_open';
    public const CHECK = 'auth.phone_checked';

    private const DEVICE = ['app_version', 'brand', 'model', 'os_version', 'sdk_version', 'language', 'timezone'];

    /** 只认安装标识，不用 GAID、FCM 或设备表主键替代。 */
    public static function make(string $country, string $app, string $package, string $uuid, array $fact): array
    {
        $country = strtoupper($country);
        $uuid = strtolower(trim($uuid));
        if (!preg_match('/^[A-Z]{2}$/D', $country) || !preg_match('/^[1-9][0-9]{0,7}$/D', $app)
            || !preg_match('/^[1-9][0-9]{0,7}$/D', $package)
            || !preg_match('/^[a-z0-9_-]{1,191}$/D', $uuid) || preg_match('/^[-_0]+$/D', $uuid)
            || in_array($uuid, ['null', 'undefined', 'unknown'], true)) {
            throw new InvalidArgumentException('Invalid acquisition identity');
        }
        $open = isset($fact['opened_at']);
        $type = $open ? self::OPEN : self::CHECK;
        $at = $fact[$open ? 'opened_at' : 'checked_at'] ?? null;
        $allowed = $open ? array_merge(['opened_at', 'platform'], self::DEVICE) : ['checked_at', 'account_exists'];
        if (array_diff(array_keys($fact), $allowed) || !is_int($at) || $at <= 0 || $at > 253402300799
            || ($open ? !in_array($fact['platform'] ?? null, ['ANDROID', 'IOS', 'H5'], true)
                : !is_bool($fact['account_exists'] ?? null))) {
            throw new InvalidArgumentException('Invalid acquisition fact');
        }
        if ($open) {
            foreach (self::DEVICE as $key) {
                $value = $fact[$key] ?? '';
                // 部分贷超直接传数字版 Android SDK 级别；线上 JSON 的设备字段统一为字符串。
                $value = is_int($value) || is_string($value) ? trim((string) $value) : '';
                $fact[$key] = preg_match('/^[^\p{C}]{0,64}$/uD', $value) ? $value : '';
            }
        }

        return [
            'event_id' => hash('sha256', implode("\n", [$type, $country, $package, $uuid])),
            'event_type' => $type, 'country_code' => $country, 'app_id' => $app,
            'package_app_id' => $package, 'install_uuid' => $uuid,
        ] + $fact;
    }

    /** 队列反序列化后再核对完整白名单，拒绝夹带用户事件字段或错用事件 ID。 */
    public static function validate(array $event, string $country): void
    {
        $keys = ['event_id', 'event_type', 'country_code', 'app_id', 'package_app_id', 'install_uuid'];
        foreach ($keys as $key) {
            if (!is_string($event[$key] ?? null)) {
                throw new InvalidArgumentException('Invalid acquisition envelope');
            }
        }
        $expected = self::make($country, $event['app_id'], $event['package_app_id'], $event['install_uuid'],
            array_diff_key($event, array_flip($keys)));
        ksort($expected);
        ksort($event);
        if ($expected !== $event) {
            throw new InvalidArgumentException('Inconsistent acquisition event');
        }
    }
}
