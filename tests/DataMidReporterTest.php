<?php

declare(strict_types=1);

namespace Internal\ServiceSdk\Tests;

use InvalidArgumentException;
use Internal\ServiceSdk\DataMid\DataMidClient;
use Internal\ServiceSdk\DataMid\DataMidReporter;
use Internal\ServiceSdk\DataMid\EventFactory;
use Internal\ServiceSdk\DataMid\EventId;
use Internal\ServiceSdk\DataMid\EventType;
use Internal\ServiceSdk\DataMid\InlineDispatcher;
use Internal\ServiceSdk\DataMid\ProducerDeduplicator;
use Internal\ServiceSdk\Http\HttpResponse;
use PHPUnit\Framework\TestCase;

final class DataMidReporterTest extends TestCase
{
    public function testNamedEventUsesSharedDispatchAndDedupLifecycle(): void
    {
        $id = EventId::business('NG', '5001', '42', EventType::USER_REGISTERED);
        $transport = new FakeTransport([$this->accepted($id)]);
        $store = new MemoryDedupStore();
        $reporter = $this->reporter($transport, $store);

        $reporter->userRegistered('42', '5001', [
            'phone' => 'test-phone',
            'source' => 'app',
        ]);

        self::assertCount(1, $transport->requests);
        $payload = json_decode($transport->requests[0]['body'], true);
        self::assertSame('user.registered', $payload['event_type']);
        self::assertSame('NG', $payload['country_code']);
        self::assertCount(1, $store->values);
        self::assertSame('done', reset($store->values)[0]);
        self::assertSame(600, reset($store->values)[1]);
    }

    public function testSubmissionPassesTermAndExplicitFieldsWithoutChangingDeduplication(): void
    {
        $id = EventId::business('NG', '5001', '42', EventType::LOAN_APPLICATION_SUBMITTED, ['A']);
        $transport = new FakeTransport([$this->accepted($id)]);
        $reporter = $this->reporter($transport, new MemoryDedupStore());
        $reporter->applicationSubmitted('42', '5001', 'test-phone', 'A', 'P1', 'Loan', [
            'loan_term_days' => '14', 'extra_fields' => ['installment_count' => 2],
        ]);
        $reporter->applicationSubmitted('42', '5001', 'test-phone', 'A', 'P1', 'Loan');
        self::assertCount(1, $transport->requests);
        $event = json_decode($transport->requests[0]['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($id, $event['event_id']);
        self::assertSame(14, $event['data']['loan_term_days']);
        self::assertSame(2, $event['data']['installment_count']);
        self::assertArrayNotHasKey('extra_fields', $event['data']);
    }

    public function testOrderExtrasSurviveTransportRetryWithoutStartingANewEvent(): void
    {
        $id = EventId::business('NG', '5001', '42', EventType::LOAN_APPLICATION_STATUS_CHANGED, ['A', 'CURRENT', 1784851200]);
        $transport = new FakeTransport([new HttpResponse(503), $this->accepted($id)]);
        $store = new MemoryDedupStore();
        $logs = [];
        $reporter = $this->reporter($transport, $store, $logs, ['transient_retry_delays_ms' => [1]]);
        $context = ['extra_fields' => ['installment_count' => 3]];
        $reporter->applicationStatusChanged('42', '5001', 'test-phone', 'A', 'current', 1784851200, $context);
        $reporter->applicationStatusChanged('42', '5001', 'test-phone', 'A', 'current', 1784851200, $context);

        self::assertCount(2, $transport->requests);
        self::assertSame($transport->requests[0]['body'], $transport->requests[1]['body']);
        $payload = json_decode($transport->requests[0]['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($id, $payload['event_id']);
        self::assertSame(3, $payload['data']['installment_count']);
        self::assertArrayNotHasKey('extra_fields', $payload['data']);
    }

    public function testRejectedEventReleasesLeaseAndLogsContext(): void
    {
        $transport = new FakeTransport([new HttpResponse(422, '{"error":"invalid"}')]);
        $store = new MemoryDedupStore();
        $logs = [];
        $reporter = $this->reporter($transport, $store, $logs);

        $reporter->profileCompleted('42', '5001', 'test-phone');

        self::assertCount(1, $transport->requests);
        self::assertSame([], $store->values);
        self::assertSame('Event report rejected', $logs[0]['message']);
        self::assertSame(422, $logs[0]['context']['status']);
    }

    public function testTransientGatewayFailuresRetryWithStableEventAndFreshSignatures(): void
    {
        $transport = new FakeTransport([
            new HttpResponse(502, '{"error":"restarting"}'),
            new HttpResponse(503, '{"error":"starting"}'),
            $this->accepted(EventId::business('NG', '5001', '42', EventType::USER_PROFILE_COMPLETED), 'duplicate'),
        ]);
        $store = new MemoryDedupStore();
        $logs = [];
        $sleeps = [];
        $reporter = $this->reporter(
            $transport,
            $store,
            $logs,
            ['transient_retry_delays_ms' => [1000, 3000, 7000]],
            static function (int $delayMs) use (&$sleeps): void {
                $sleeps[] = $delayMs;
            },
            static function (int $delayMs): int {
                return $delayMs;
            }
        );

        $reporter->profileCompleted('42', '5001', 'test-phone');

        self::assertCount(3, $transport->requests);
        self::assertSame([1000, 3000], $sleeps);
        self::assertSame(
            array_fill(0, 2, 'Transient event report retry scheduled'),
            array_column(array_slice($logs, 0, 2), 'message')
        );
        self::assertSame([502, 503], array_column(array_column(array_slice($logs, 0, 2), 'context'), 'status'));
        self::assertCount(1, $store->values);
        self::assertSame('done', reset($store->values)[0]);

        $payloads = array_map(static function (array $request): array {
            return json_decode($request['body'], true);
        }, $transport->requests);
        self::assertCount(1, array_unique(array_column($payloads, 'event_id')));
        self::assertCount(3, array_unique(array_map(static function (array $request): string {
            return $request['headers']['X-Internal-Nonce'];
        }, $transport->requests)));
        self::assertCount(3, array_unique(array_map(static function (array $request): string {
            return $request['headers']['X-Internal-Signature'];
        }, $transport->requests)));
    }

    public function testExhaustedTransientGatewayRetriesReleaseLease(): void
    {
        $transport = new FakeTransport(array_fill(0, 4, new HttpResponse(504, '{"error":"starting"}')));
        $store = new MemoryDedupStore();
        $logs = [];
        $sleeps = [];
        $reporter = $this->reporter(
            $transport,
            $store,
            $logs,
            ['transient_retry_delays_ms' => [1, 3, 7]],
            static function (int $delayMs) use (&$sleeps): void {
                $sleeps[] = $delayMs;
            },
            static function (int $delayMs): int {
                return $delayMs;
            }
        );

        $reporter->profileCompleted('42', '5001', 'test-phone');

        self::assertCount(4, $transport->requests);
        self::assertSame([1, 3, 7], $sleeps);
        self::assertSame([], $store->values);
        self::assertSame('Event report rejected', $logs[3]['message']);
        self::assertSame(504, $logs[3]['context']['status']);
    }

    public function testUserAssetSyncUsesNamedSdkContract(): void
    {
        $id = EventId::business('NG', '5001', '42', EventType::USER_ASSET_SYNCED, [1784851100, 'LOGIN', '5002', '']);
        $transport = new FakeTransport([$this->accepted($id)]);
        $store = new MemoryDedupStore();
        $reporter = $this->reporter($transport, $store);

        $reporter->userAssetSynced('42', '5001', 'test-phone', [
            'package_app_id' => '5002',
            'source_updated_at' => 1784851100,
            'sync_reason' => 'login',
        ]);

        $payload = json_decode($transport->requests[0]['body'], true);
        self::assertSame('done', reset($store->values)[0]);
        self::assertSame('user.asset.synced', $payload['event_type']);
        self::assertSame('5001', $payload['app_id']);
        self::assertSame('5002', $payload['data']['package_app_id']);
        self::assertSame('LOGIN', $payload['data']['sync_reason']);
    }

    public function testOverdueBatchReturnsOnlyCompleteAcceptance(): void
    {
        $transport = new FakeTransport([new HttpResponse(
            200,
            '{"code":200,"data":{"accepted":1,"rejected":0,"errors":[]}}'
        )]);
        $reporter = $this->reporter($transport, new MemoryDedupStore());

        $ok = $reporter->overdueDailyBatchSync([[
            'user_id' => '42',
            'app_id' => '5001',
            'phone' => 'test-phone',
            'order_no' => 'ORDER-1',
            'current_overdue_days' => 2,
            'max_overdue_days' => 3,
        ]], '2026-07-24');

        self::assertTrue($ok);
        self::assertSame(7, $transport->requests[0]['timeout']);
    }

    public function testBatchGatewayFailureIsNotRetried(): void
    {
        $transport = new FakeTransport([new HttpResponse(503, '{"error":"restarting"}')]);
        $reporter = $this->reporter($transport, new MemoryDedupStore());

        $ok = $reporter->overdueDailyBatchSync([[
            'user_id' => '42',
            'app_id' => '5001',
            'phone' => 'test-phone',
            'order_no' => 'ORDER-1',
            'current_overdue_days' => 2,
            'max_overdue_days' => 3,
        ]], '2026-07-24');

        self::assertFalse($ok);
        self::assertCount(1, $transport->requests);
    }

    public function testInvalidAsyncBatchIsRejectedBeforeDispatch(): void
    {
        $reporter = $this->reporter(new FakeTransport(), new MemoryDedupStore());

        $this->expectException(InvalidArgumentException::class);
        $reporter->reportBatch([['event_type' => 'custom']]);
    }

    public function testOnlyConfirmedSingleReceiptsSuppressFurtherAttempts(): void
    {
        $fixtures = $this->receipts();
        foreach ($fixtures->single as $name => $case) {
            $response = new HttpResponse($case->http, json_encode($case->body, JSON_THROW_ON_ERROR));
            $transport = new FakeTransport([$response, $this->accepted($fixtures->event_id)]);
            $store = new MemoryDedupStore();
            $reporter = $this->reporter($transport, $store);
            $reporter->report('custom', '42', '5001', 'test-phone', [], $fixtures->event_id, 600);
            self::assertSame($case->confirmed, $store->values !== [], $name);
            $reporter->report('custom', '42', '5001', 'test-phone', [], $fixtures->event_id, 600);
            self::assertCount($case->confirmed ? 1 : 2, $transport->requests, $name);
            self::assertSame('done', reset($store->values)[0], $name);
        }
    }

    public function testMalformedAndRejectedResponsesReleaseTheLeaseWithoutLoggingPayloads(): void
    {
        foreach (['not-json', '{}', '{"code":400,"message":"private"}', '{"code":200,"data":false}'] as $body) {
            $transport = new FakeTransport([new HttpResponse(200, $body)]);
            $store = new MemoryDedupStore();
            $logs = [];
            $this->reporter($transport, $store, $logs)->report('custom', '42', '5001', 'test-phone', [], 'private-id', 600);
            self::assertSame([], $store->values);
            self::assertCount(1, $transport->requests);
            self::assertSame('error', $logs[0]['level']);
            self::assertStringNotContainsString('private', json_encode($logs));
        }
    }

    public function testFailedRetryReleasesLeaseAndRedactsErrorDetails(): void
    {
        $transport = new FakeTransport([new HttpResponse(503)]);
        $store = new MemoryDedupStore();
        $logs = [];
        $reporter = $this->reporter($transport, $store, $logs, [], static function (): void {
            throw new \RuntimeException('private details');
        });

        $reporter->report('custom', '42', '5001', 'test-phone', [], 'private-id', 600);
        self::assertSame([], $store->values);
        self::assertCount(1, $transport->requests);
        self::assertSame(\RuntimeException::class, $logs[1]['context']['exception']);
        self::assertStringNotContainsString('private', json_encode($logs));
    }

    public function testAsyncAndCheckpointBatchesShareStrictConfirmationAndNeverRetry(): void
    {
        $fixtures = $this->receipts();
        $events = [
            ['phone' => 'test-phone', 'event_id' => 'event-1', 'order_no' => 'A'],
            ['phone' => 'test-phone', 'event_id' => 'event-2', 'order_no' => 'B'],
        ];
        self::assertSame($fixtures->batch_count, count($events));
        foreach ($fixtures->batch as $name => $case) {
            $response = new HttpResponse($case->http, json_encode($case->body, JSON_THROW_ON_ERROR));
            $transport = new FakeTransport([$response, $response]);
            $logs = [];
            $reporter = $this->reporter($transport, new MemoryDedupStore(), $logs);
            $reporter->reportBatch($events);
            self::assertCount($case->confirmed ? 0 : 1, $logs, $name);
            self::assertSame($case->confirmed, $reporter->overdueDailyBatchSync($events, '2026-07-24'), $name);
            self::assertCount(2, $transport->requests, $name);
            self::assertSame([10, 7], array_column($transport->requests, 'timeout'));
            if ($name === 'partial') {
                self::assertSame(1, $logs[0]['context']['rejected']);
                self::assertSame('error', $logs[0]['level']);
                self::assertStringNotContainsString('conflict', json_encode($logs));
                self::assertStringNotContainsString('test-phone', json_encode($logs));
            }
        }
    }

    public function testInvalidIdIsRejectedBeforeTakingALeaseOrDispatching(): void
    {
        $transport = new FakeTransport();
        $store = new MemoryDedupStore();
        $reporter = $this->reporter($transport, $store);
        $id = str_repeat('x', 65);
        try {
            $reporter->report('custom', '42', '5001', 'test-phone', [], $id, 600);
            self::fail('Invalid custom event was dispatched');
        } catch (InvalidArgumentException $e) {
            self::assertSame([], $store->values);
        }
        try {
            $reporter->reportBatch([['event_id' => $id, 'phone' => 'test-phone']]);
            self::fail('Invalid batch was dispatched');
        } catch (InvalidArgumentException $e) {
            self::assertSame([], $transport->requests);
        }
    }

    private function receipts(): object
    {
        return json_decode(file_get_contents(__DIR__ . '/fixtures/data-mid-receipts.json'), false, 512, JSON_THROW_ON_ERROR);
    }

    private function accepted(string $eventId, string $status = 'queued'): HttpResponse
    {
        return new HttpResponse(200, json_encode([
            'code' => 200, 'data' => ['event_id' => $eventId, 'status' => $status],
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<int, array<string, mixed>> $logs
     */
    private function reporter(
        FakeTransport $transport,
        MemoryDedupStore $store,
        array &$logs = [],
        array $options = [],
        ?callable $sleeper = null,
        ?callable $retryJitter = null
    ): DataMidReporter
    {
        $nonce = 0;
        $client = new DataMidClient([
            'base_url' => 'http://data-mid',
            'country_code' => 'ng',
            'client_id' => 'country-api',
            'secret' => 'test-secret',
        ], $transport, static function (): int {
            return 1784851200;
        }, static function () use (&$nonce): string {
            ++$nonce;
            return 'request-nonce-' . $nonce;
        });
        $factory = new EventFactory('ng', static function (): int {
            return 1784851200;
        }, static function (): string {
            return 'nonce';
        });
        $deduplicator = new ProducerDeduplicator(
            $store,
            120,
            'test:',
            static function (): string {
                return 'lease';
            }
        );

        return new DataMidReporter(
            $client,
            $factory,
            $deduplicator,
            new InlineDispatcher(),
            array_merge(['dedup_ttl' => 600, 'batch_timeout' => 7], $options),
            static function (string $channel, string $message, string $level, array $context) use (&$logs): void {
                $logs[] = compact('channel', 'message', 'level', 'context');
            },
            $sleeper,
            $retryJitter
        );
    }
}
