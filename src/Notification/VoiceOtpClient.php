<?php

declare(strict_types=1);

namespace Internal\ServiceSdk\Notification;

use Internal\ServiceSdk\Exception\InternalServiceException;
use Internal\ServiceSdk\Exception\VoiceOtpException;
use Internal\ServiceSdk\Http\SignedHttpClient;
use Internal\ServiceSdk\Http\TransportInterface;

/** 通过通知服务投递一通埃塞英文验证码。调用方负责生成和验证验证码。 */
final class VoiceOtpClient
{
    private const FIELDS = [
        'id', 'call_id', 'version', 'phase', 'mode', 'outcome', 'dialed', 'answered', 'playback_status', 'reason',
    ];

    private SignedHttpClient $http;

    /** @param array{base_url?:string,url?:string,client_id?:string,secret?:string,timeout?:int} $config */
    public function __construct(
        array $config,
        ?TransportInterface $transport = null,
        ?callable $clock = null,
        ?callable $nonceFactory = null,
        ?callable $requestIdResolver = null
    ) {
        $this->http = new SignedHttpClient($config, $transport, $clock, $nonceFactory, $requestIdResolver);
    }

    public function isConfigured(): bool
    {
        return $this->http->isConfigured();
    }

    /** 若需跨进程恢复，应在发起请求前分配并保存编号。 */
    public static function newId(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * @param int|string $code 四至六位数字，字符串保留开头的零。
     * @return array<string,mixed> 受理成功不代表已接通或播放完成。
     */
    public function send(string $phone, $code, ?string $id = null): array
    {
        if (!preg_match('/^(?:\+?251|0)?[79][0-9]{8}$/D', $phone)
            || (!is_string($code) && !is_int($code)) || !preg_match('/^[0-9]{4,6}$/D', (string) $code)) {
            throw new InternalServiceException('invalid ET phone or voice OTP');
        }
        $body = json_encode(['phone' => $phone, 'code' => (string) $code], JSON_THROW_ON_ERROR);
        return $this->request('PUT', $id ?? self::newId(), $body);
    }

    /** @return array<string,mixed> */
    public function get(string $id): array
    {
        return $this->request('GET', $id);
    }

    /** @return array<string,mixed> */
    public function cancel(string $id): array
    {
        return $this->request('POST', $id);
    }

    /** @return array<string,mixed> */
    private function request(string $method, string $id, string $body = ''): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id) || !$this->isConfigured()) {
            throw new InternalServiceException('invalid voice OTP request ID or client configuration');
        }
        $path = '/v1/voice-otp/' . $id . ($method === 'POST' ? '/cancel' : '');
        try {
            $response = $this->http->request($method, $path, $body);
        } catch (\Throwable $error) {
            // 连接中断时对端可能已创建通话。只暴露原编号，禁止自动换号重试。
            throw new VoiceOtpException($id, 0, 'VOICE_OTP_UNKNOWN');
        }
        $status = $response->statusCode();
        $payload = $response->json();
        $result = $payload['data'] ?? null;
        $code = $payload['code'] ?? null;
        if ($status !== 200 || $code !== 'OK' || !is_array($result) || !$this->validResult($id, $result)) {
            $known = [
                'VALIDATION_ERROR', 'AUTHENTICATION_FAILED', 'FORBIDDEN', 'VOICE_DISABLED', 'VOICE_REQUEST_REJECTED',
                'CALL_NOT_FOUND', 'IDEMPOTENCY_CONFLICT', 'CALL_NOT_CANCELLABLE',
            ];
            $safe = $status >= 400 && $status < 500 && in_array($code, $known, true);
            throw new VoiceOtpException($id, $status, $safe ? $code : 'VOICE_OTP_UNKNOWN');
        }
        return array_intersect_key($result, array_flip(self::FIELDS));
    }

    /** @param array<string,mixed> $r */
    private function validResult(string $id, array $r): bool
    {
        if (array_diff(self::FIELDS, array_keys($r)) || $r['id'] !== $id || !is_string($r['call_id'])
            || !preg_match('/^vc_[a-f0-9]{32}$/D', $r['call_id']) || !is_int($r['version']) || $r['version'] < 1
            || !in_array($r['mode'], ['LIVE', 'STUB'], true)
            || !in_array($r['playback_status'], ['NOT_STARTED', 'PLAYING', 'COMPLETED', 'INTERRUPTED', 'FAILED', 'UNKNOWN'], true)
            || ($r['reason'] !== null && (!is_string($r['reason']) || !preg_match('/^[A-Z_]{1,64}$/D', $r['reason'])))
            || ($r['answered'] !== true && !in_array($r['playback_status'], ['NOT_STARTED', 'UNKNOWN'], true))) {
            return false;
        }
        // 等待、未知、未拨和未接分别保留，不把未知值转成 false。
        $phase = $r['phase'];
        if ($r['outcome'] === 'ANSWERED') {
            return $r['dialed'] === true && $r['answered'] === true && in_array($phase, ['ANSWERED', 'ENDED', 'UNKNOWN'], true);
        }
        if ($r['outcome'] === 'NOT_ANSWERED') {
            return $r['dialed'] === true && $r['answered'] === false && $phase === 'ENDED';
        }
        if ($r['answered'] !== null) {
            return false;
        }
        if ($r['outcome'] === 'UNKNOWN') {
            return $phase === 'UNKNOWN' && in_array($r['dialed'], [null, true], true);
        }
        if ($r['outcome'] === 'NOT_DIALED') {
            return $phase === 'NOT_DIALED' && $r['dialed'] === false;
        }
        return $r['outcome'] === 'PENDING' && in_array($phase, ['QUEUED', 'SUBMITTING', 'DIALING'], true)
            && $r['dialed'] === ($phase === 'DIALING' ? true : null);
    }
}
