<?php

declare(strict_types=1);

namespace Internal\ServiceSdk\Tests;

use Internal\ServiceSdk\Auth\InternalHmacSigner;
use Internal\ServiceSdk\Exception\InternalServiceException;
use Internal\ServiceSdk\Exception\VoiceOtpException;
use Internal\ServiceSdk\Http\HttpResponse;
use Internal\ServiceSdk\Http\TransportInterface;
use Internal\ServiceSdk\Notification\VoiceOtpClient;
use PHPUnit\Framework\TestCase;

final class VoiceOtpClientTest extends TestCase
{
    private const CONFIG = ['base_url' => 'http://test.invalid', 'client_id' => 'test-otp', 'secret' => 'test-secret'];
    private const ID = '1234567890abcdef1234567890abcdef';

    public function testRoundTripAndSignedBytes(): void
    {
        $transport = new FakeTransport([
            $this->success(['phone' => 'private', 'code' => 'private']),
            $this->success(),
            $this->success(['phase' => 'NOT_DIALED', 'dialed' => false, 'outcome' => 'NOT_DIALED', 'reason' => 'CANCELLED']),
        ]);
        $client = new VoiceOtpClient(self::CONFIG, $transport);
        $phone = '09' . str_repeat('0', 8);
        $status = $client->send($phone, 1002, self::ID);
        self::assertSame('QUEUED', $status['phase']);
        self::assertCount(10, $status);
        self::assertArrayNotHasKey('code', $status);
        self::assertArrayNotHasKey('phone', $status);
        self::assertNull($client->get($status['id'])['answered']);
        self::assertFalse($client->cancel($status['id'])['dialed']);
        self::assertCount(3, $transport->requests);
        foreach (['PUT', 'GET', 'POST'] as $i => $method) {
            $r = $transport->requests[$i];
            $path = '/v1/voice-otp/' . self::ID . ($i === 2 ? '/cancel' : '');
            $body = $i === 0 ? json_encode(['phone' => $phone, 'code' => '1002']) : '';
            self::assertSame($method, $r['method']);
            self::assertSame('http://test.invalid' . $path, $r['url']);
            self::assertSame($body, $r['body']);
            $h = $r['headers'];
            self::assertArrayNotHasKey('X-Internal-Actor-Id', $h);
            self::assertSame(InternalHmacSigner::sign(
                'test-secret', $method, $path, $body, $h['X-Internal-Timestamp'], $h['X-Internal-Nonce'], 'test-otp'
            ), $h['X-Internal-Signature']);
        }
    }

    public function testMalformedAndUncertainReceiptsAreNotSuccess(): void
    {
        $transport = new FakeTransport([
            $this->success(['id' => str_repeat('0', 32)]),
            $this->success(['answered' => true]),
            $this->success(['phase' => 'RINGING']),
            $this->success(['mode' => 'SHADOW']),
            new HttpResponse(200, 'bad response'),
            new HttpResponse(503, '{"code":"1234","message":"private"}'),
            new HttpResponse(409, '{"code":"IDEMPOTENCY_CONFLICT"}'),
        ]);
        $client = new VoiceOtpClient(self::CONFIG, $transport);
        for ($i = 0; $i < 7; ++$i) {
            try {
                $client->send('7' . str_repeat('0', 8), '012345', self::ID);
                self::fail('invalid response');
            } catch (VoiceOtpException $e) {
                self::assertSame(self::ID, $e->id());
                self::assertSame($i === 6 ? 'IDEMPOTENCY_CONFLICT' : 'VOICE_OTP_UNKNOWN', $e->remoteCode());
                self::assertStringNotContainsString('1234', $e->getMessage());
                self::assertStringNotContainsString('private', $e->getMessage());
            }
        }
        self::assertCount(7, $transport->requests);
        self::assertStringContainsString('"code":"012345"', $transport->requests[0]['body']);
    }

    public function testTwoParameterCallExposesGeneratedIdAfterTransportLoss(): void
    {
        $transport = new class implements TransportInterface {
            public array $paths = [];

            public function request(string $method, string $url, string $body, array $headers, int $timeout): HttpResponse
            {
                $this->paths[] = $url;
                throw new \RuntimeException('sensitive response ' . $body);
            }
        };
        try {
            (new VoiceOtpClient(self::CONFIG, $transport))->send('9' . str_repeat('0', 8), 1234);
            self::fail('transport failure');
        } catch (VoiceOtpException $e) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $e->id());
            self::assertSame(['http://test.invalid/v1/voice-otp/' . $e->id()], $transport->paths);
            self::assertSame(0, $e->statusCode());
            self::assertNull($e->getPrevious());
            self::assertStringNotContainsString('1234', $e->getMessage());
        }
    }

    public function testInvalidDataNeverUsesTransport(): void
    {
        $transport = new FakeTransport();
        $client = new VoiceOtpClient(self::CONFIG, $transport);
        foreach ([true, '123', '1234567', '12e3', 1234.5, "1234\n", [], null] as $code) {
            try {
                $client->send('9' . str_repeat('0', 8), $code);
                self::fail('invalid OTP');
            } catch (InternalServiceException $e) {
                self::assertSame('invalid ET phone or voice OTP', $e->getMessage());
            }
        }
        self::assertCount(0, $transport->requests);
        $this->expectException(InternalServiceException::class);
        $client->get('../another');
    }

    public function testOtpFixturesAreSignedAsServiceRequests(): void
    {
        $vectors = json_decode(file_get_contents(__DIR__ . '/fixtures/voice-otp-hmac.json'), true, 32, JSON_THROW_ON_ERROR);
        self::assertCount(6, $vectors);
        foreach ($vectors as $v) {
            self::assertSame($v['signature'], InternalHmacSigner::sign(
                'test-secret', $v['method'], $v['path'], $v['body'], $v['timestamp'], $v['nonce'], $v['client']
            ));
        }
    }

    private function success(array $changes = []): HttpResponse
    {
        return new HttpResponse(200, json_encode(['code' => 'OK', 'data' => $changes + [
            'id' => self::ID, 'call_id' => 'vc_' . self::ID, 'version' => 1, 'phase' => 'QUEUED',
            'mode' => 'STUB', 'outcome' => 'PENDING', 'dialed' => null, 'answered' => null,
            'playback_status' => 'NOT_STARTED', 'reason' => null,
        ]], JSON_THROW_ON_ERROR));
    }
}
