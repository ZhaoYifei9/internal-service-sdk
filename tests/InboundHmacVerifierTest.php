<?php

declare(strict_types=1);

namespace Internal\ServiceSdk\Tests;

use Internal\ServiceSdk\Auth\InboundHmacException;
use Internal\ServiceSdk\Auth\InboundHmacRequest;
use Internal\ServiceSdk\Auth\InboundHmacVerifier;
use Internal\ServiceSdk\Auth\InternalHmacSigner;
use Internal\ServiceSdk\Auth\NonceStoreInterface;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class InboundHmacVerifierTest extends TestCase
{
    private const SECRET = 'test-secret';
    private const TIMESTAMP = '1784044800';
    private const NONCE = '0123456789abcdef0123456789abcdef';
    private const QUERY = 'b=%2F&a=1&a=2';
    private const BODY = '{"event":"created"}';

    public function testVerifiesSignedRequestThenRejectsItsReplay(): void
    {
        $context = [
            'X-Internal-Actor-Id' => '42',
            'X-Internal-Actor-Name' => 'Operator',
            'X-Internal-Scopes' => 'mid.write, mid.read,mid.write, 0, ,',
        ];
        $headers = self::headers((string) ((int) self::TIMESTAMP + 300), $context);
        $headers['x-INTERNAL-client-id'] = ' toolbox ';
        unset($headers['X-Internal-Client-Id']);
        $headers['X-Internal-Actor-Name'] = ' Operator ';
        $headers['X-Internal-Signature'] = strtoupper($headers['X-Internal-Signature']);
        $request = self::request($headers);
        $store = new FakeNonceStore();
        $verifier = self::verifier($store);

        $result = $verifier->verify($request, self::SECRET);

        self::assertSame('toolbox', $result->clientId());
        self::assertSame('42', $result->actorId());
        self::assertSame('Operator', $result->actorName());
        self::assertSame(['mid.write', 'mid.read'], $result->scopes());
        $this->expectException(InboundHmacException::class);
        $this->expectExceptionCode(InboundHmacException::REPLAYED_NONCE);
        try {
            $verifier->verify($request, self::SECRET);
        } finally {
            $expected = [hash('sha256', 'toolbox') . ':' . hash('sha256', self::NONCE), 601];
            self::assertSame([$expected, $expected], $store->calls);
        }
    }

    public function testAcceptsMissingOptionalHeadersAndAnEmptyQueryAtThePastBoundary(): void
    {
        $headers = self::headers((string) ((int) self::TIMESTAMP - 60), [], '');
        $store = new FakeNonceStore();

        $result = self::verifier($store, 60)->verify(self::request($headers, ''), self::SECRET);

        self::assertSame('', $result->actorId());
        self::assertSame('', $result->actorName());
        self::assertSame([], $result->scopes());
        self::assertSame([121], array_column($store->calls, 1));
    }

    /** @dataProvider invalidRequests */
    public function testRejectsInvalidRequestsBeforeUsingNonceStore(array $overrides, int $code, string $secret = self::SECRET): void
    {
        $headers = array_filter(array_replace(self::headers(), $overrides), static fn (?string $value): bool => $value !== null);
        $store = new FakeNonceStore();

        $this->expectException(InboundHmacException::class);
        $this->expectExceptionCode($code);
        try {
            self::verifier($store)->verify(self::request($headers), $secret);
        } finally {
            self::assertSame([], $store->calls);
        }
    }

    public static function invalidRequests(): array
    {
        return [
            'client id missing' => [['X-Internal-Client-Id' => null], InboundHmacException::MISSING_HEADERS],
            'timestamp missing' => [['X-Internal-Timestamp' => null], InboundHmacException::MISSING_HEADERS],
            'nonce missing' => [['X-Internal-Nonce' => null], InboundHmacException::MISSING_HEADERS],
            'signature missing' => [['X-Internal-Signature' => null], InboundHmacException::MISSING_HEADERS],
            'secret empty' => [[], InboundHmacException::MISSING_SECRET, ''],
            'timestamp not digits' => [['X-Internal-Timestamp' => '1784044800.0'], InboundHmacException::INVALID_TIMESTAMP],
            'timestamp too old' => [['X-Internal-Timestamp' => '1784044499'], InboundHmacException::EXPIRED_TIMESTAMP],
            'timestamp too new' => [['X-Internal-Timestamp' => '1784045101'], InboundHmacException::EXPIRED_TIMESTAMP],
            'nonce short' => [['X-Internal-Nonce' => str_repeat('n', 15)], InboundHmacException::INVALID_NONCE],
            'nonce long' => [['X-Internal-Nonce' => str_repeat('n', 129)], InboundHmacException::INVALID_NONCE],
            'nonce characters' => [['X-Internal-Nonce' => self::NONCE . '!'], InboundHmacException::INVALID_NONCE],
            'signature length' => [['X-Internal-Signature' => str_repeat('a', 63)], InboundHmacException::INVALID_SIGNATURE],
            'signature characters' => [['X-Internal-Signature' => str_repeat('z', 64)], InboundHmacException::INVALID_SIGNATURE],
            'signature mismatch' => [[], InboundHmacException::SIGNATURE_MISMATCH, 'wrong-secret'],
            'actor id too long' => [['X-Internal-Actor-Id' => str_repeat('i', 81)], InboundHmacException::INVALID_CONTEXT],
            'actor name too long' => [['X-Internal-Actor-Name' => str_repeat('n', 121)], InboundHmacException::INVALID_CONTEXT],
            'actor name contains a newline' => [['X-Internal-Actor-Name' => "a\nb"], InboundHmacException::INVALID_CONTEXT],
            'scopes too long' => [['X-Internal-Scopes' => str_repeat('s', 4097)], InboundHmacException::INVALID_CONTEXT],
        ];
    }

    public function testFailsClosedWhenNonceStoreThrows(): void
    {
        $store = new FakeNonceStore();
        $store->unavailable = true;

        $this->expectException(InboundHmacException::class);
        $this->expectExceptionCode(InboundHmacException::REPLAY_PROTECTION_UNAVAILABLE);
        try {
            self::verifier($store)->verify(self::request(self::headers()), self::SECRET);
        } finally {
            self::assertCount(1, $store->calls);
        }
    }

    public function testUsesSystemClockAndAcceptsContextAtItsByteLimits(): void
    {
        $context = [
            'X-Internal-Actor-Id' => str_repeat('i', 80),
            'X-Internal-Actor-Name' => str_repeat('名', 40),
            'X-Internal-Scopes' => str_repeat('s', 4096),
        ];
        $request = self::request(self::headers((string) time(), $context));
        $store = new FakeNonceStore();

        $result = (new InboundHmacVerifier($store))->verify($request, self::SECRET);

        self::assertSame('toolbox', $request->clientId());
        self::assertSame([$context['X-Internal-Scopes']], $result->scopes());
        self::assertSame([601], array_column($store->calls, 1));
    }

    public function testRejectsInvalidSignatureTtl(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new InboundHmacVerifier(new FakeNonceStore(), -1);
    }

    private static function headers(string $timestamp = self::TIMESTAMP, array $context = [], string $query = self::QUERY): array
    {
        return $context + [
            'X-Internal-Client-Id' => 'toolbox',
            'X-Internal-Timestamp' => $timestamp,
            'X-Internal-Nonce' => self::NONCE,
            'X-Internal-Signature' => InternalHmacSigner::sign(
                self::SECRET, 'POST', '/events' . ($query === '' ? '' : '?' . $query), self::BODY, $timestamp,
                self::NONCE, 'toolbox', $context['X-Internal-Actor-Id'] ?? '', $context['X-Internal-Actor-Name'] ?? '',
                $context['X-Internal-Scopes'] ?? ''
            ),
        ];
    }

    private static function request(array $headers, string $query = self::QUERY): InboundHmacRequest
    {
        return new InboundHmacRequest('post', '/events', $query, self::BODY, $headers);
    }

    private static function verifier(NonceStoreInterface $store, int $ttl = 300): InboundHmacVerifier
    {
        return new InboundHmacVerifier($store, $ttl, static fn (): int => (int) self::TIMESTAMP);
    }
}
