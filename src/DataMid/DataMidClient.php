<?php

declare(strict_types=1);

namespace Internal\ServiceSdk\DataMid;

use Internal\ServiceSdk\Http\HttpResponse;
use Internal\ServiceSdk\Http\SignedJsonClient;
use Internal\ServiceSdk\Http\TransportInterface;

final class DataMidClient
{
    private string $countryCode;

    private SignedJsonClient $http;

    /**
     * @param array{base_url?:string,url?:string,country_code?:string,client_id?:string,secret?:string,timeout?:int} $config
     */
    public function __construct(
        array $config,
        ?TransportInterface $transport = null,
        ?callable $clock = null,
        ?callable $nonceFactory = null,
        ?callable $requestIdResolver = null
    ) {
        $this->countryCode = strtoupper(trim((string) ($config['country_code'] ?? '')));
        $this->http = new SignedJsonClient(
            $config,
            $transport,
            $clock,
            $nonceFactory,
            $requestIdResolver
        );
    }

    public function isConfigured(): bool
    {
        return $this->countryCode !== '' && $this->http->isConfigured();
    }

    /** 仅在服务端确认本次安装事实已持久化或重复时返回成功，供异步队列决定重试。 */
    public function reportAcquisition(array $event, int $timeout = 5): bool
    {
        AcquisitionEvent::validate($event, $this->countryCode);
        return $this->reportFact('/report/acquisition', $event, $timeout);
    }

    /** 直接上报信贷库已保存的评级，不经过手机号事件和触达流程。 */
    public function reportRiskLevel(array $event, int $timeout = 5): bool
    {
        RiskLevelEvent::validate($event, $this->countryCode);
        return $this->reportFact('/report/risk-level', $event, $timeout);
    }

    /** 严格核对同步落库回执，不能将普通事件的排队成功当成统计事实已保存。 */
    private function reportFact(string $path, array $event, int $timeout): bool
    {
        $response = $this->http->request('POST', $path, $event, $timeout);
        $body = $response->json();

        return $response->statusCode() === 200
            && ($body['code'] ?? null) === 200
            && ($body['data']['event_id'] ?? null) === $event['event_id']
            && in_array($body['data']['status'] ?? null, ['accepted', 'duplicate'], true);
    }

    /** @param array<string, mixed> $event */
    public function reportEvent(array $event, ?int $timeout = null): HttpResponse
    {
        ReportInput::assertEventId($event['event_id'] ?? null);
        $event['country_code'] = $event['country_code'] ?? $this->countryCode;

        return $this->http->request('POST', '/report/event', $event, $timeout);
    }

    /** Confirm durable receipt of this exact event, independently of processing success. */
    public static function isEventAccepted(HttpResponse $response, string $eventId): bool
    {
        $body = $response->json();

        return $response->statusCode() === 200
            && ReportInput::validEventId($eventId)
            && ($body['code'] ?? null) === 200
            && ($body['data']['event_id'] ?? null) === $eventId
            && in_array($body['data']['status'] ?? null, ['queued', 'pending', 'duplicate'], true);
    }

    /** @param array<int, array<string, mixed>> $events */
    public function reportBatch(array $events, ?int $timeout = null): HttpResponse
    {
        ReportInput::assertBatch($events);
        foreach ($events as $index => $event) {
            $events[$index]['country_code'] = $event['country_code'] ?? $this->countryCode;
        }

        // A filtered PHP array can have gaps. Send a JSON list with zero-based error indexes.
        return $this->http->request('POST', '/report/batch', array_values($events), $timeout);
    }

    /** @param array<int, array<string, mixed>> $events */
    public function reportBatchResult(array $events, ?int $timeout = null): BatchReportResult
    {
        return BatchReportResult::fromHttpResponse($this->reportBatch($events, $timeout));
    }
}
