<?php

declare(strict_types=1);

namespace Internal\ServiceSdk\Tests;

use InvalidArgumentException;
use Internal\ServiceSdk\DataMid\DataMidClient;
use Internal\ServiceSdk\DataMid\DataMidReporter;
use Internal\ServiceSdk\DataMid\EventFactory;
use Internal\ServiceSdk\DataMid\InlineDispatcher;
use Internal\ServiceSdk\DataMid\ProducerDeduplicator;
use Internal\ServiceSdk\Http\HttpResponse;
use PHPUnit\Framework\TestCase;

final class DataMidReporterTest extends TestCase
{
    public function testNamedEventUsesSharedDispatchAndDedupLifecycle(): void
    {
        $transport = new FakeTransport([new HttpResponse(200, '{"code":"OK"}')]);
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
            new HttpResponse(200, '{"code":"OK"}'),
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
        $transport = new FakeTransport([new HttpResponse(200, '{"code":"OK"}')]);
        $reporter = $this->reporter($transport, new MemoryDedupStore());

        $reporter->userAssetSynced('42', '5001', 'test-phone', [
            'package_app_id' => '5002',
            'source_updated_at' => 1784851100,
            'sync_reason' => 'login',
        ]);

        $payload = json_decode($transport->requests[0]['body'], true);
        self::assertSame('user.asset.synced', $payload['event_type']);
        self::assertSame('5001', $payload['app_id']);
        self::assertSame('5002', $payload['data']['package_app_id']);
        self::assertSame('LOGIN', $payload['data']['sync_reason']);
    }

    public function testOverdueBatchReturnsOnlyCompleteAcceptance(): void
    {
        $transport = new FakeTransport([new HttpResponse(
            200,
            '{"data":{"accepted":1,"rejected":0}}'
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
