<?php

declare(strict_types=1);

namespace Internal\ServiceSdk\Tests;

use Internal\ServiceSdk\DataMid\EventFactory;
use Internal\ServiceSdk\DataMid\EventId;
use Internal\ServiceSdk\DataMid\EventType;
use Internal\ServiceSdk\DataMid\OrderContext;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class EventFactoryTest extends TestCase
{
    public function testActiveEventUsesWindowIdAndRollingDedupKey(): void
    {
        $event = $this->factory()->userActive('1001', '5001', 'test-phone', 600);
        $payload = $event->payload();

        self::assertSame(EventType::USER_ACTIVE, $event->eventType());
        self::assertSame('NG', $payload['country_code']);
        self::assertSame(1784347200, $payload['timestamp']);
        self::assertSame(1784347200, $payload['data']['active_at']);
        self::assertSame(
            EventId::active('NG', '5001', '1001', 1784347200, 600),
            $event->eventId()
        );
        self::assertSame(
            EventId::activeDedupKey('NG', '5001', '1001'),
            $event->dedupKey()
        );
    }

    public function testApplicationStatusAllowsOnlyMessageOrderContext(): void
    {
        $event = $this->factory()->applicationStatusChanged(
            '1001',
            '5001',
            'test-phone',
            'ORDER-A',
            'settled',
            1784347100,
            [
                'product_name' => 'Quick Loan',
                'bank_last4' => '1234-5678-9012',
                'full_bank_account' => 'must-not-leave',
            ]
        );

        $data = $event->payload()['data'];
        self::assertSame('SETTLED', $data['status']);
        self::assertSame('Quick Loan', $data['product_name']);
        self::assertSame('9012', $data['bank_last4']);
        self::assertArrayNotHasKey('full_bank_account', $data);
    }

    public function testLoanTermDoesNotChangeAnyOrderEventIdentity(): void
    {
        $factory = new EventFactory('ET', static function (): int { return 1784347200; });
        $order = ['1001', '601', 'test-phone', 'ORDER-A'];
        $events = [];
        foreach ([['term' => 28], ['loanTermDays' => '28']] as $row) {
            $context = OrderContext::fromOrderRow($row);
            $events[] = [
                $factory->applicationStatusChanged(...array_merge($order, ['CURRENT', 1784347200, $context])),
                $factory->repaymentScheduled(...array_merge($order, [1786766400, 1500.0, $context])),
                $factory->applicationSubmitted(...array_merge($order, ['P1', 'Loan', $context])),
            ];
        }
        $expected = json_decode(file_get_contents(__DIR__ . '/fixtures/order-term-v1.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach ($events[0] as $index => $old) {
            $new = $events[1][$index];
            self::assertArrayNotHasKey('loan_term_days', $old->payload()['data']);
            self::assertSame($old->eventId(), $new->eventId());
            self::assertSame($old->dedupKey(), $new->dedupKey());
            self::assertSame($old->payload()['data'] + ['loan_term_days' => 28], $new->payload()['data']);
            $wire = json_encode($new->payload(), JSON_THROW_ON_ERROR);
            self::assertSame($expected[$index], json_decode($wire, true, 512, JSON_THROW_ON_ERROR));
        }
    }

    public function testSubmissionNeverUsesPaymentFactsOrOverridesSubmissionTime(): void
    {
        $factory = $this->factory();
        $legacy = $factory->applicationSubmitted('42', '5001', 'test-phone', 'A');
        $event = $factory->applicationSubmitted('42', '5001', 'test-phone', 'A', '', '', [
            'product_name' => 'ignored', 'loan_term_days' => 0, 'bank_last4' => '9012',
            'repayment_amount' => 100, 'disburse_amount' => 90, 'due_at' => 1784851200,
        ]);
        self::assertSame($legacy->payload(), $event->payload());

        $this->expectException(InvalidArgumentException::class);
        $factory->applicationSubmitted('42', '5001', 'test-phone', 'A', '', '', [
            'extra_fields' => ['submitted_at' => 1],
        ]);
    }

    public function testOrderExtraFieldsAreOptInAndDoNotChangeIdentity(): void
    {
        $case = json_decode(file_get_contents(__DIR__ . '/fixtures/order-extra-fields-v1.json'), true, 512, JSON_THROW_ON_ERROR);
        $context = OrderContext::fromOrderRow([
            'bankAccount' => 'test-account-9012',
            'loanTermDays' => 28,
            'extra_fields' => ['unrequested' => 'ignored'],
        ]);
        self::assertSame(['loan_term_days' => 28, 'bank_last4' => '9012'], $context);
        $context['unrequested'] = 'ignored';
        $events = function (array $fields) use ($context): array {
            $factory = $this->factory();
            return [
                $factory->applicationStatusChanged('1', '601', 'test-phone', 'A', 'current', 1784347200, $context + $fields),
                $factory->repaymentScheduled('1', '601', 'test-phone', 'A', 1786766400, 1500.0, $context + $fields),
            ];
        };
        $empty = $events(['extra_fields' => []]);
        $extended = $events(['extra_fields' => $case['extra_fields']]);
        foreach ($events([]) as $index => $old) {
            $expected = $old->payload();
            self::assertArrayNotHasKey('unrequested', $expected['data']);
            self::assertSame('9012', $expected['data']['bank_last4']);
            self::assertSame($expected, $empty[$index]->payload());
            $expected['data'] += $case['expected_data_additions'];
            self::assertSame($expected, $extended[$index]->payload());
            self::assertSame($old->dedupKey(), $extended[$index]->dedupKey());
        }
    }

    /** @dataProvider invalidOrderExtras */
    public function testRejectsUnsafeOrderExtras($extra): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->factory()->repaymentScheduled('1', '601', 'test-phone', 'A', 1786766400, 1500.0, ['extra_fields' => $extra]);
    }

    public static function invalidOrderExtras(): iterable
    {
        foreach (['event_id', 'user_id', 'order_no', 'status', 'due_at', 'amount', 'product_id', 'loan_term_days',
            'bank_last4', 'bankAccount', 'bankaccount', 'full_bank_account', 'card_number', 'wallet_no',
            'mobile', 'access_token', 'extra_fields',
            'nested.key', '', str_repeat('a', 81)] as $key) {
            yield $key . ' field' => [[$key => 'not-for-transport']];
        }
        yield 'not an array' => ['not-for-transport'];
        yield 'list' => [[1, 2]];
        yield 'nested input' => [['detail' => ['mobile' => 'not-for-transport']]];
        yield 'object' => [['detail' => new \stdClass()]];
        yield 'not finite' => [['rate' => INF]];
        yield 'invalid text' => [['label' => "\xff"]];
    }

    public function testLeadAndOverduePayloadsUseTheFactoryClock(): void
    {
        $factory = $this->factory();
        $lead = $factory->registrationStarted('5001', 'test-phone');
        $overdue = $factory->overdueDaily(
            '1001',
            '5001',
            'test-phone',
            'ORDER-A',
            3,
            5,
            '2026-07-24'
        );

        self::assertSame('OTP_REGISTER', $lead->payload()['data']['source']);
        self::assertSame(1784347200, $lead->payload()['data']['started_at']);
        self::assertSame('2026-07-24', $overdue->payload()['data']['batch_date']);
        self::assertSame(5, $overdue->payload()['data']['max_overdue_days']);
    }

    public function testNamedFactoriesCoverTheStableEventContract(): void
    {
        $factory = $this->factory();
        $events = [
            $factory->userRegistered('1001', '5001', ['phone' => 'test-phone']),
            $factory->userAssetSynced('1001', '5001', 'test-phone', [
                'package_app_id' => '5002',
                'sync_reason' => 'login',
                'source_updated_at' => 1784347100,
            ]),
            $factory->userActive('1001', '5001', 'test-phone', 600),
            $factory->profileUpdated('1001', '5001', 'test-phone', ['city' => 'Lagos'], 3600),
            $factory->profileCompleted('1001', '5001', 'test-phone'),
            $factory->whatsappUpdated('1001', '5001', 'test-phone', 'VALID', 'test-wa', 3600),
            $factory->deregistered('1001', '5001', 'test-phone', 1, 'reason'),
            $factory->lifecycleChanged('1001', '5001', 'test-phone', 'SETTLED', 'ORDER-A', 'NORMAL'),
            $factory->overdueDaily('1001', '5001', 'test-phone', 'ORDER-A', 3, 5, '2026-07-24'),
            $factory->identityDeviceObserved(
                '1001',
                '5001',
                'test-phone',
                'install-uuid',
                'android',
                'gaid',
                'organic'
            ),
            $factory->registrationStarted('5001', 'test-phone'),
            $factory->applicationSubmitted('1001', '5001', 'test-phone', 'ORDER-A'),
            $factory->applicationStatusChanged(
                '1001',
                '5001',
                'test-phone',
                'ORDER-A',
                'APPROVED',
                1784347100
            ),
            $factory->repaymentScheduled(
                '1001',
                '5001',
                'test-phone',
                'ORDER-A',
                1784952000,
                1500.0
            ),
        ];

        self::assertSame(EventType::all(), array_map(
            static function ($event): string {
                return $event->eventType();
            },
            $events
        ));
        foreach ($events as $event) {
            self::assertNotSame('', $event->eventId());
            self::assertSame('NG', $event->payload()['country_code']);
        }
    }

    public function testUserAssetSyncKeepsLogicalAndPackageAppsSeparate(): void
    {
        $event = $this->factory()->userAssetSynced('1001', '5001', 'test-phone', [
            'package_app_id' => '5002',
            'sync_reason' => 'login',
            'source_updated_at' => 1784347100,
            'device_id' => 'install-1',
        ]);
        $payload = $event->payload();

        self::assertSame(EventType::USER_ASSET_SYNCED, $payload['event_type']);
        self::assertSame('5001', $payload['app_id']);
        self::assertSame('5002', $payload['data']['package_app_id']);
        self::assertSame('LOGIN', $payload['data']['sync_reason']);
        self::assertSame(1784347100, $payload['timestamp']);
    }

    public function testOptionalAssetTimestampsAreNormalizedToUnixSeconds(): void
    {
        $registered = $this->factory()->userRegistered('1001', '5001', [
            'phone' => 'test-phone',
            'registered_at' => '1784347000',
        ])->payload();
        $synced = $this->factory()->userAssetSynced('1001', '5001', 'test-phone', [
            'package_app_id' => '5002',
            'source_updated_at' => '1784347100',
            'registered_at' => '1784347000',
            'last_active_at' => '1784347050',
            'sync_reason' => 'login',
        ])->payload();

        self::assertSame(1784347000, $registered['data']['registered_at']);
        self::assertSame(1784347100, $synced['data']['source_updated_at']);
        self::assertSame(1784347000, $synced['data']['registered_at']);
        self::assertSame(1784347050, $synced['data']['last_active_at']);
    }

    /** @dataProvider invalidTimestampValues */
    public function testOptionalAssetTimestampsRejectNonUnixSeconds($value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('registered_at must be a Unix seconds timestamp');

        $this->factory()->userRegistered('1001', '5001', [
            'phone' => 'test-phone',
            'registered_at' => $value,
        ]);
    }

    /** @return iterable<string,array{mixed}> */
    public static function invalidTimestampValues(): iterable
    {
        yield 'timezone-less string' => ['2026-08-06 10:00:00'];
        yield 'offset-aware string' => ['2026-08-06T10:00:00+00:00'];
        yield 'milliseconds' => [1784347000000];
        yield 'float' => [1784347000.0];
        yield 'zero' => [0];
    }

    private function factory(): EventFactory
    {
        return new EventFactory(
            'ng',
            static function (): int {
                return 1784347200;
            },
            static function (): string {
                return 'nonce-test';
            }
        );
    }
}
