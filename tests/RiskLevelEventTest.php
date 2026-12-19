<?php

declare(strict_types=1);

namespace Internal\ServiceSdk\Tests;

use Internal\ServiceSdk\DataMid\DataMidClient;
use Internal\ServiceSdk\DataMid\RiskLevelEvent;
use Internal\ServiceSdk\Http\HttpResponse;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class RiskLevelEventTest extends TestCase
{
    public function testCreditFactsOnlyAcceptMatchingDurableReceipts(): void
    {
        $event = RiskLevelEvent::make('et', '602', '73', '607', 1797566410, ' b ', 'a+');
        self::assertSame(json_decode(file_get_contents(__DIR__ . '/fixtures/risk-level-v1.json'), true), $event);
        $id = $event['event_id'];
        $transport = new FakeTransport(array_map(static function (array $case): HttpResponse {
            [$http, $code, $id, $status] = $case;
            return new HttpResponse($http, json_encode(['code' => $code, 'data' => ['event_id' => $id, 'status' => $status]]));
        }, [
            [200, 200, $id, 'accepted'], [200, 200, $id, 'duplicate'], [500, 200, $id, 'accepted'],
            [200, 409, $id, 'accepted'], [200, 200, 'wrong', 'accepted'], [200, 200, $id, 'queued'],
        ]));
        $client = new DataMidClient([
            'base_url' => 'http://data-mid:9801', 'country_code' => 'ET',
            'client_id' => 'test-client', 'secret' => 'test-only',
        ], $transport);
        foreach ([true, true, false, false, false, false] as $ok) {
            self::assertSame($ok, $client->reportRiskLevel($event, 3));
        }
        $request = $transport->requests[0];
        self::assertSame('POST', $request['method']);
        self::assertSame('http://data-mid:9801/report/risk-level', $request['url']);
        self::assertSame(3, $request['timeout']);
        self::assertSame($event, json_decode($request['body'], true));
        self::assertNotEmpty($request['headers']['X-Internal-Signature']);
        foreach ([
            ['phone' => 'forbidden'], ['score' => 10], ['event_id' => 'wrong'], ['app_id' => '000'],
            ['source_id' => '608'], ['country_code' => 'ZA'], ['user_id' => true], ['rated_at' => 1797566410000],
            ['level' => 'D/'], ['level' => '', 're_loan_level' => ''], ['re_loan_level' => null],
        ] as $invalid) {
            try {
                $client->reportRiskLevel($invalid + $event);
                self::fail('Invalid credit event');
            } catch (InvalidArgumentException $e) {
                self::assertCount(6, $transport->requests);
            }
        }
    }

    public function testGradeKindsAreIndependentAndSourcesDoNotCollide(): void
    {
        $ids = [];
        foreach (['BD', 'GH', 'NG', 'ET', 'ZA'] as $country) {
            $first = RiskLevelEvent::make($country, '602', '73', '607', 1797566410, 'A1', '');
            $repeat = RiskLevelEvent::make($country, '602', '73', '608', 1797566410, '', 'B');
            self::assertSame('', $first['re_loan_level']);
            self::assertSame('', $repeat['level']);
            $ids[] = $first['event_id'];
            $ids[] = $repeat['event_id'];
        }
        self::assertCount(10, array_unique($ids));
    }
}
