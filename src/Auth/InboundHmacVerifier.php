<?php

declare(strict_types=1);

namespace Internal\ServiceSdk\Auth;

use Closure;
use InvalidArgumentException;
use Throwable;

final class InboundHmacVerifier
{
    private NonceStoreInterface $nonceStore;
    private int $signatureTtl;
    private Closure $clock;

    public function __construct(NonceStoreInterface $nonceStore, int $signatureTtl = 300, ?callable $clock = null)
    {
        if ($signatureTtl < 0 || $signatureTtl > intdiv(PHP_INT_MAX - 1, 2)) {
            throw new InvalidArgumentException('Invalid internal signature TTL');
        }
        $this->nonceStore = $nonceStore;
        $this->signatureTtl = $signatureTtl;
        $this->clock = Closure::fromCallable($clock ?? 'time');
    }

    public function verify(InboundHmacRequest $request, string $secret): VerifiedInboundRequest
    {
        $clientId = $request->clientId();
        $timestamp = $request->header('X-Internal-Timestamp');
        $nonce = $request->header('X-Internal-Nonce');
        $signature = strtolower($request->header('X-Internal-Signature'));
        $actorId = $request->header('X-Internal-Actor-Id');
        $actorName = $request->header('X-Internal-Actor-Name');
        $scopes = $request->header('X-Internal-Scopes');
        $method = $request->method();
        $pathAndQuery = $request->pathAndQuery();

        if ($clientId === '' || $timestamp === '' || $nonce === '' || $signature === '') {
            throw new InboundHmacException('Missing internal authentication headers', InboundHmacException::MISSING_HEADERS);
        }
        if ($secret === '') {
            throw new InboundHmacException('Missing internal client secret', InboundHmacException::MISSING_SECRET);
        }
        if (!preg_match('/^[0-9]+$/D', $timestamp)) {
            throw new InboundHmacException('Invalid internal timestamp', InboundHmacException::INVALID_TIMESTAMP);
        }
        if (abs(($this->clock)() - (int) $timestamp) > $this->signatureTtl) {
            throw new InboundHmacException('Internal timestamp outside signature window', InboundHmacException::EXPIRED_TIMESTAMP);
        }
        if (!preg_match('/^[A-Za-z0-9_-]{16,128}$/D', $nonce)) {
            throw new InboundHmacException('Invalid internal nonce', InboundHmacException::INVALID_NONCE);
        }
        if (!preg_match('/^[a-f0-9]{64}$/D', $signature)) {
            throw new InboundHmacException('Invalid internal signature format', InboundHmacException::INVALID_SIGNATURE);
        }
        if (strlen($actorId) > 80 || strlen($actorName) > 120 || strlen($scopes) > 4096
            || strpbrk($method . $pathAndQuery . $clientId . $actorId . $actorName . $scopes, "\r\n") !== false
        ) {
            throw new InboundHmacException('Invalid internal request context', InboundHmacException::INVALID_CONTEXT);
        }

        $expected = InternalHmacSigner::sign(
            $secret, $method, $pathAndQuery, $request->body(),
            $timestamp, $nonce, $clientId, $actorId, $actorName, $scopes
        );
        if (!hash_equals($expected, $signature)) {
            throw new InboundHmacException('Internal signature mismatch', InboundHmacException::SIGNATURE_MISMATCH);
        }

        $key = hash('sha256', $clientId) . ':' . hash('sha256', $nonce);
        // Both ends of the signature window are inclusive.
        try {
            $accepted = $this->nonceStore->acquire($key, 2 * $this->signatureTtl + 1);
        } catch (Throwable $exception) {
            throw new InboundHmacException(
                'Internal replay protection unavailable',
                InboundHmacException::REPLAY_PROTECTION_UNAVAILABLE,
                $exception
            );
        }
        if (!$accepted) {
            throw new InboundHmacException('Internal request replayed', InboundHmacException::REPLAYED_NONCE);
        }

        $scopes = array_values(array_unique(array_filter(array_map('trim', explode(',', $scopes)))));
        return new VerifiedInboundRequest($clientId, $actorId, $actorName, $scopes);
    }
}
