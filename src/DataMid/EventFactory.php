<?php

declare(strict_types=1);

namespace Internal\ServiceSdk\DataMid;

use InvalidArgumentException;

/**
 * Builds the stable data-mid event envelope and documented event payloads.
 */
final class EventFactory
{
    /** 即使当前事件没带这些字段，也不能从扩展入口绕过原有校验。 */
    private const RESERVED_ORDER_FIELDS = [
        'event_type', 'country_code', 'app_id', 'user_id', 'phone', 'event_id', 'timestamp', 'data', 'extra_fields',
        'order_no', 'status', 'changed_at', 'scheduled_at', 'amount', 'due_at', 'loan_term_days',
        'product_id', 'product_name', 'bank_last4', 'disburse_amount', 'repayment_amount',
    ];

    /** 拦截常见敏感字段误传，不把 wallet_type 等业务分类当成收款账号。 */
    private const SENSITIVE_ORDER_KEY = '/(?:^|_)(?:'
        . '(?:bank|card|wallet|account)(?:$|_?(?:account|card|no|number|id|pan)(?:_|$))'
        . '|(?:phone|mobile|email|full_name|id_number|nid|passport|password|pin|otp|cvv|pan|token|secret|api_key)(?:_|$)'
        . ')/';

    private string $countryCode;

    /** @var callable */
    private $clock;

    /** @var callable */
    private $nonceFactory;

    public function __construct(
        string $countryCode,
        ?callable $clock = null,
        ?callable $nonceFactory = null
    ) {
        $this->countryCode = strtoupper(trim($countryCode));
        $this->clock = $clock ?? static function (): int {
            return time();
        };
        $this->nonceFactory = $nonceFactory ?? static function (): string {
            return bin2hex(random_bytes(16));
        };
    }

    public function countryCode(): string
    {
        return $this->countryCode;
    }

    /** @param array<string, mixed> $data */
    public function custom(
        string $eventType,
        string $userId,
        string $appId,
        string $phone,
        array $data = [],
        ?string $eventId = null,
        ?string $dedupKey = null,
        ?int $occurredAt = null
    ): PreparedEvent {
        $occurredAt = $occurredAt ?? $this->now();
        if ($eventId === null) {
            $eventId = EventId::business(
                $this->countryCode,
                $appId,
                $userId,
                $eventType,
                [$occurredAt, (string) ($this->nonceFactory)()]
            );
        }

        ReportInput::assertEventId($eventId);

        return new PreparedEvent([
            'event_type' => $eventType,
            'country_code' => $this->countryCode,
            'app_id' => $appId,
            'user_id' => $userId,
            'phone' => $phone,
            'event_id' => $eventId,
            'timestamp' => $occurredAt,
            'data' => $data,
        ], $dedupKey ?? $eventId);
    }

    /** @param array<string, mixed> $data */
    public function userRegistered(string $userId, string $appId, array $data): PreparedEvent
    {
        $data = $this->normalizeTimestampFields($data, ['registered_at']);
        $eventId = EventId::business(
            $this->countryCode,
            $appId,
            $userId,
            EventType::USER_REGISTERED
        );

        return $this->custom(
            EventType::USER_REGISTERED,
            $userId,
            $appId,
            (string) ($data['phone'] ?? ''),
            $data,
            $eventId
        );
    }

    /**
     * Idempotently synchronizes an existing business user without declaring a
     * new registration. The logical app stays in the envelope; the installed
     * package is carried separately in package_app_id.
     *
     * @param array<string, mixed> $data
     */
    public function userAssetSynced(
        string $userId,
        string $appId,
        string $phone,
        array $data = []
    ): PreparedEvent {
        $sourceUpdatedAt = array_key_exists('source_updated_at', $data)
            ? $this->unixSeconds($data['source_updated_at'], 'source_updated_at')
            : $this->now();
        $syncReason = strtoupper(trim((string) ($data['sync_reason'] ?? 'LOGIN')));
        $packageAppId = trim((string) ($data['package_app_id'] ?? $appId));
        $payload = array_merge($this->normalizeTimestampFields($data, [
            'registered_at',
            'last_active_at',
        ]), [
            'phone' => $phone,
            'package_app_id' => $packageAppId !== '' ? $packageAppId : $appId,
            'source_updated_at' => $sourceUpdatedAt,
            'sync_reason' => $syncReason !== '' ? $syncReason : 'LOGIN',
        ]);
        $eventId = EventId::business(
            $this->countryCode,
            $appId,
            $userId,
            EventType::USER_ASSET_SYNCED,
            [
                $sourceUpdatedAt,
                $payload['sync_reason'],
                $payload['package_app_id'],
                (string) ($payload['device_id'] ?? $payload['install_uuid'] ?? ''),
            ]
        );

        return $this->custom(
            EventType::USER_ASSET_SYNCED,
            $userId,
            $appId,
            $phone,
            $payload,
            $eventId,
            null,
            $sourceUpdatedAt
        );
    }

    /** @param array<string, mixed> $data */
    public function registrationStarted(string $appId, string $phone, array $data = []): PreparedEvent
    {
        $occurredAt = $this->now();
        $eventId = EventId::business(
            $this->countryCode,
            $appId,
            '',
            EventType::LEAD_REGISTRATION_STARTED,
            [hash('sha256', $phone), date('Y-m-d', $occurredAt)]
        );

        return $this->custom(
            EventType::LEAD_REGISTRATION_STARTED,
            '',
            $appId,
            $phone,
            array_merge($data, [
                'started_at' => $occurredAt,
                'source' => 'OTP_REGISTER',
            ]),
            $eventId,
            null,
            $occurredAt
        );
    }

    public function lifecycleChanged(
        string $userId,
        string $appId,
        string $phone,
        string $stage,
        ?string $orderId = null,
        ?string $settlementType = null,
        int $changedAt = 0
    ): PreparedEvent {
        $changedAt = $changedAt ?: $this->now();
        $normalizedStage = strtoupper($stage);
        $data = [
            'lifecycle_stage' => $stage,
            'changed_at' => $changedAt,
        ];
        if ($orderId) {
            $data['order_no'] = $orderId;
        }
        if ($stage === 'SETTLED' && $settlementType !== null) {
            $data['settlement_type'] = strtoupper($settlementType);
        }

        $eventId = $orderId === null
            ? null
            : EventId::business(
                $this->countryCode,
                $appId,
                $userId,
                EventType::USER_LIFECYCLE_CHANGED,
                [$orderId, $normalizedStage, $changedAt]
            );

        return $this->custom(
            EventType::USER_LIFECYCLE_CHANGED,
            $userId,
            $appId,
            $phone,
            $data,
            $eventId,
            null,
            $changedAt
        );
    }

    public function overdueDaily(
        string $userId,
        string $appId,
        string $phone,
        string $orderNo,
        int $currentDays,
        int $maxDays = 0,
        string $batchDate = '',
        ?int $occurredAt = null
    ): PreparedEvent {
        $occurredAt = $occurredAt ?? $this->now();
        $batchDate = $batchDate !== '' ? $batchDate : date('Y-m-d', $occurredAt);
        $eventId = EventId::business(
            $this->countryCode,
            $appId,
            $userId,
            EventType::USER_OVERDUE_DAILY,
            [$orderNo, $batchDate]
        );

        return $this->custom(
            EventType::USER_OVERDUE_DAILY,
            $userId,
            $appId,
            $phone,
            [
                'order_no' => $orderNo,
                'current_overdue_days' => $currentDays,
                'max_overdue_days' => $maxDays,
                'batch_date' => $batchDate,
            ],
            $eventId,
            null,
            $occurredAt
        );
    }

    public function userActive(
        string $userId,
        string $appId,
        string $phone,
        int $interval
    ): PreparedEvent {
        $activeAt = $this->now();
        $eventId = EventId::active(
            $this->countryCode,
            $appId,
            $userId,
            $activeAt,
            $interval
        );

        return $this->custom(
            EventType::USER_ACTIVE,
            $userId,
            $appId,
            $phone,
            ['active_at' => $activeAt],
            $eventId,
            EventId::activeDedupKey($this->countryCode, $appId, $userId),
            $activeAt
        );
    }

    public function identityDeviceObserved(
        string $userId,
        string $appId,
        string $phone,
        string $installUuid,
        string $platform,
        string $gaid = '',
        string $installSource = ''
    ): PreparedEvent {
        $observedAt = $this->now();
        $platform = strtoupper($platform);
        $eventId = EventId::business(
            $this->countryCode,
            $appId,
            $userId,
            EventType::IDENTITY_DEVICE_OBSERVED,
            [
                $installUuid,
                $platform,
                $gaid,
                $installSource,
                (int) floor($observedAt / 60),
            ]
        );

        return $this->custom(
            EventType::IDENTITY_DEVICE_OBSERVED,
            $userId,
            $appId,
            $phone,
            [
                'install_uuid' => $installUuid,
                'platform' => $platform,
                'gaid' => $gaid,
                'install_source' => $installSource,
                'observed_at' => $observedAt,
            ],
            $eventId,
            null,
            $observedAt
        );
    }

    /** @param array<string, mixed> $profileData */
    public function profileUpdated(
        string $userId,
        string $appId,
        string $phone,
        array $profileData,
        int $windowSeconds
    ): PreparedEvent {
        $reportedAt = $this->now();
        $eventId = EventId::snapshot(
            $this->countryCode,
            $appId,
            $userId,
            EventType::USER_PROFILE_UPDATED,
            $profileData,
            $reportedAt,
            $windowSeconds
        );

        return $this->custom(
            EventType::USER_PROFILE_UPDATED,
            $userId,
            $appId,
            $phone,
            $profileData,
            $eventId,
            null,
            $reportedAt
        );
    }

    public function profileCompleted(string $userId, string $appId, string $phone): PreparedEvent
    {
        $completedAt = $this->now();
        $eventId = EventId::business(
            $this->countryCode,
            $appId,
            $userId,
            EventType::USER_PROFILE_COMPLETED
        );

        return $this->custom(
            EventType::USER_PROFILE_COMPLETED,
            $userId,
            $appId,
            $phone,
            ['completed_at' => $completedAt],
            $eventId,
            null,
            $completedAt
        );
    }

    /** 申请时只接受约定天数和显式扩展，不能将还款或放款快照当作申请事实。 */
    public function applicationSubmitted(
        string $userId,
        string $appId,
        string $phone,
        string $orderNo,
        string $productId = '',
        string $productName = '',
        array $orderContext = []
    ): PreparedEvent {
        $submittedAt = $this->now();
        $eventId = EventId::business(
            $this->countryCode,
            $appId,
            $userId,
            EventType::LOAN_APPLICATION_SUBMITTED,
            [$orderNo]
        );

        return $this->custom(
            EventType::LOAN_APPLICATION_SUBMITTED,
            $userId,
            $appId,
            $phone,
            $this->orderData([
                'order_no' => $orderNo,
                'product_id' => $productId,
                'product_name' => $productName,
                'submitted_at' => $submittedAt,
            ], array_intersect_key($orderContext, ['loan_term_days' => true, 'extra_fields' => true])),
            $eventId,
            null,
            $submittedAt
        );
    }

    /** @param array<string, mixed> $orderContext */
    public function applicationStatusChanged(
        string $userId,
        string $appId,
        string $phone,
        string $orderNo,
        string $status,
        int $changedAt = 0,
        array $orderContext = []
    ): PreparedEvent {
        $changedAt = $changedAt ?: $this->now();
        $status = strtoupper($status);
        $eventId = EventId::business(
            $this->countryCode,
            $appId,
            $userId,
            EventType::LOAN_APPLICATION_STATUS_CHANGED,
            [$orderNo, $status, $changedAt]
        );

        return $this->custom(
            EventType::LOAN_APPLICATION_STATUS_CHANGED,
            $userId,
            $appId,
            $phone,
            $this->orderData([
                'order_no' => $orderNo,
                'status' => $status,
                'changed_at' => $changedAt,
            ], $orderContext),
            $eventId,
            null,
            $changedAt
        );
    }

    /** @param array<string, mixed> $orderContext */
    public function repaymentScheduled(
        string $userId,
        string $appId,
        string $phone,
        string $orderNo,
        int $dueAt,
        float $amount = 0,
        array $orderContext = []
    ): PreparedEvent {
        $scheduledAt = $this->now();
        $eventId = EventId::business(
            $this->countryCode,
            $appId,
            $userId,
            EventType::LOAN_REPAYMENT_SCHEDULED,
            [$orderNo, $dueAt, number_format($amount, 2, '.', '')]
        );

        return $this->custom(
            EventType::LOAN_REPAYMENT_SCHEDULED,
            $userId,
            $appId,
            $phone,
            $this->orderData([
                'order_no' => $orderNo,
                'due_at' => $dueAt,
                'amount' => $amount,
                'scheduled_at' => $scheduledAt,
            ], $orderContext),
            $eventId,
            null,
            $scheduledAt
        );
    }

    /**
     * 只展开业务方显式选择的订单扩展字段，不放宽数据库行或普通上下文的白名单。
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function orderData(array $base, array $context): array
    {
        $data = array_merge($base, OrderContext::normalize($context));
        $extra = $context['extra_fields'] ?? [];
        if (!is_array($extra)) {
            throw new InvalidArgumentException('Order extra_fields must be a field map');
        }
        foreach ($extra as $key => $value) {
            // 异常不回显未经信任的字段名或值。
            if (!is_string($key) || strlen($key) > 80 || !preg_match('/\A[a-z][a-z0-9]*(?:_[a-z0-9]+)*\z/', $key)
                || array_key_exists($key, $data) || in_array($key, self::RESERVED_ORDER_FIELDS, true)
                || preg_match(self::SENSITIVE_ORDER_KEY, $key)) {
                throw new InvalidArgumentException('Invalid or protected order extra_fields key');
            }
            if ($value === null) {
                continue;
            }
            if (!is_scalar($value) || (is_float($value) && !is_finite($value))
                || (is_string($value) && !preg_match('//u', $value))) {
                throw new InvalidArgumentException('Order extra_fields values must be JSON scalars');
            }
            $data[$key] = $value;
        }
        return $data;
    }

    public function whatsappUpdated(
        string $userId,
        string $appId,
        string $phone,
        string $whatsappStatus,
        string $whatsappNumber,
        int $windowSeconds
    ): PreparedEvent {
        $reportedAt = $this->now();
        $data = [
            'whatsapp_status' => $whatsappStatus,
            'whatsapp_number' => $whatsappNumber,
        ];
        $eventId = EventId::snapshot(
            $this->countryCode,
            $appId,
            $userId,
            EventType::USER_WHATSAPP_UPDATED,
            $data,
            $reportedAt,
            $windowSeconds
        );

        return $this->custom(
            EventType::USER_WHATSAPP_UPDATED,
            $userId,
            $appId,
            $phone,
            $data,
            $eventId,
            null,
            $reportedAt
        );
    }

    public function deregistered(
        string $userId,
        string $appId,
        string $phone,
        int $reasonType = 0,
        string $reasonText = ''
    ): PreparedEvent {
        $deregisteredAt = $this->now();
        $eventId = EventId::business(
            $this->countryCode,
            $appId,
            $userId,
            EventType::USER_DEREGISTERED
        );

        return $this->custom(
            EventType::USER_DEREGISTERED,
            $userId,
            $appId,
            $phone,
            [
                'deregistered_at' => $deregisteredAt,
                'reason_type' => $reasonType,
                'reason_text' => $reasonText,
            ],
            $eventId,
            null,
            $deregisteredAt
        );
    }

    private function now(): int
    {
        return (int) ($this->clock)();
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $fields
     * @return array<string, mixed>
     */
    private function normalizeTimestampFields(array $data, array $fields): array
    {
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = $this->unixSeconds($data[$field], $field);
            }
        }

        return $data;
    }

    /** @param mixed $value */
    private function unixSeconds($value, string $field): int
    {
        if (is_int($value)) {
            $timestamp = $value;
        } elseif (is_string($value) && preg_match('/\A[0-9]+\z/', $value) === 1) {
            $timestamp = (int) $value;
        } else {
            throw new InvalidArgumentException("{$field} must be a Unix seconds timestamp");
        }

        if ($timestamp <= 0 || $timestamp > 253402300799) {
            throw new InvalidArgumentException("{$field} must be a Unix seconds timestamp");
        }

        return $timestamp;
    }
}
