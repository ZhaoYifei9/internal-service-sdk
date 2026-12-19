<?php

declare(strict_types=1);

namespace Internal\ServiceSdk\Tests;

use Internal\ServiceSdk\DataMid\AcquisitionEvent;
use Internal\ServiceSdk\DataMid\DataMidClient;
use Internal\ServiceSdk\Http\HttpResponse;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AcquisitionEventTest extends TestCase
{
    public function testAnonymousReceiptsAreIndependentOfBusinessEvents(): void
    {
        [$open, $check] = $this->events();
        self::assertNotSame($open['event_id'], $check['event_id']);
        foreach ([$open, $check] as $event) {
            $id = $event['event_id'];
            $transport = new FakeTransport(array_map(static function (array $case): HttpResponse {
                [$http, $code, $id, $status] = $case;
                return new HttpResponse($http, json_encode(['code' => $code, 'data' => ['event_id' => $id, 'status' => $status]]));
            }, [
                [200, 200, $id, 'accepted'], [200, 200, $id, 'duplicate'], [500, 200, $id, 'accepted'],
                [200, 409, $id, 'accepted'], [200, 200, 'wrong', 'accepted'], [200, 200, $id, 'queued'],
            ]));
            $client = $this->client($transport);
            foreach ([true, true, false, false, false, false] as $accepted) {
                self::assertSame($accepted, $client->reportAcquisition($event));
            }
            $request = $transport->requests[0];
            self::assertSame('POST', $request['method']);
            self::assertSame('http://data-mid:9801/report/acquisition', $request['url']);
            self::assertSame($event, json_decode($request['body'], true));
            self::assertNotEmpty($request['headers']['X-Internal-Signature']);
            self::assertSame(5, $request['timeout']);
        }
    }

    public function testStableInstallIdAndClosedPayload(): void
    {
        [$open, $check] = $this->events();
        $retry = AcquisitionEvent::make('et', '602', '601', $open['install_uuid'], [
            'opened_at' => 1784347300, 'platform' => 'IOS', 'model' => str_repeat('X', 65),
            'sdk_version' => 31, 'os_version' => ' 12 ', 'language' => ['invalid'],
        ]);
        self::assertSame($open['event_id'], $retry['event_id']);
        self::assertSame('', $retry['model']);
        self::assertSame('31', $retry['sdk_version']);
        self::assertSame('12', $retry['os_version']);
        self::assertSame('', $retry['language']);
        $transport = new FakeTransport();
        $client = $this->client($transport);
        foreach ([
            $open + ['phone' => 'forbidden'], $check + ['otp' => 'forbidden'], $open + ['user_id' => 5],
            ['sdk_version' => 31] + $open, $check + ['model' => 'invalid'], ['account_exists' => 0] + $check, ['country_code' => 'BD'] + $check,
            ['event_type' => 'user.registered'] + $open, ['event_id' => 'other'] + $open,
            ['install_uuid' => '00000000-0000-0000-0000-000000000000'] + $open, ['opened_at' => 1784347200000] + $open,
        ] as $invalid) {
            try {
                $client->reportAcquisition($invalid);
                self::fail('Invalid anonymous payload');
            } catch (InvalidArgumentException $e) {
                self::assertSame([], $transport->requests);
            }
        }
    }

    private function events(): array
    {
        return json_decode(file_get_contents(__DIR__ . '/fixtures/acquisition-v1.json'), true, 8, JSON_THROW_ON_ERROR);
    }

    private function client(FakeTransport $transport): DataMidClient
    {
        return new DataMidClient([
            'base_url' => 'http://data-mid:9801', 'country_code' => 'ET',
            'client_id' => 'test-client', 'secret' => 'test-only',
        ], $transport);
    }
}
