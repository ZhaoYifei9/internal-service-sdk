<?php

declare(strict_types=1);

namespace Internal\ServiceSdk\Tests;

use Internal\ServiceSdk\Auth\InternalHmacSecretCipher;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class InternalHmacSecretCipherTest extends TestCase
{
    private const INFO = 'data-mid:internal-hmac-client:v1';

    // Captured from the three services' ciphers using 32 'd' bytes and 'caller-secret'.
    private const VECTORS = [
        'data-mid' => 'v1.IRN3J-Ud0KbOTlQM.nGSUMUv-Bi59Gqn_AU2ZjQ.2fHNwITbCFVo0VjZkw',
        'service-notification' => 'v1.c1reXR72RITl-i7Y.zqsFB3VH7FAaD0zIHA4_wg.MlCKbuAAXL7c9_R-WQ',
        'service-short-link' => 'v1.tJ7Yq7bolUCQxzDl.7j4SmgGF0ohQN857Sot7xw.iKcRkmSZkJUAsuaqtg',
    ];

    public function testDecryptsServiceVectors(): void
    {
        foreach (self::VECTORS as $service => $payload) {
            $cipher = new InternalHmacSecretCipher($this->rootKey(), $service . ':internal-hmac-client:v1');
            self::assertSame('caller-secret', $cipher->decrypt($payload), $service);
        }
    }

    public function testRoundTripUsesRandomizedAuthenticatedEncryption(): void
    {
        $cipher = new InternalHmacSecretCipher($this->rootKey(), self::INFO, 'custom-aad');
        $payload = $cipher->encrypt('caller-secret');

        self::assertMatchesRegularExpression('/^v1\.[A-Za-z0-9_-]{16}\.[A-Za-z0-9_-]{22}\.[A-Za-z0-9_-]+$/D', $payload);
        self::assertNotSame($payload, $cipher->encrypt('caller-secret'));
        self::assertSame('caller-secret', $cipher->decrypt($payload));
        self::assertSame('ef463420edc797e7', InternalHmacSecretCipher::fingerprint('caller-secret'));
    }

    /** @dataProvider invalidPayloads */
    public function testRejectsInvalidPayload(
        string $payload,
        string $info = self::INFO,
        string $aad = 'internal-hmac-client:v1'
    ): void {
        $cipher = new InternalHmacSecretCipher($this->rootKey(), $info, $aad);
        $this->expectException(RuntimeException::class);
        $cipher->decrypt($payload);
    }

    public static function invalidPayloads(): iterable
    {
        $payload = self::VECTORS['data-mid'];
        [, $nonce, $tag, $ciphertext] = explode('.', $payload);

        yield 'version' => ["v2.$nonce.$tag.$ciphertext"];
        yield 'nonce' => ['v1.A' . substr($nonce, 1) . ".$tag.$ciphertext"];
        yield 'tag' => ["v1.$nonce.A" . substr($tag, 1) . ".$ciphertext"];
        yield 'ciphertext' => ["v1.$nonce.$tag.A" . substr($ciphertext, 1)];
        yield 'truncated nonce' => ['v1.' . substr($nonce, 0, 12) . ".$tag.$ciphertext"];
        yield 'truncated tag' => ["v1.$nonce." . substr($tag, 0, 16) . ".$ciphertext"];
        yield 'padded encoding' => ["v1.$nonce.$tag==.$ciphertext"];
        yield 'empty ciphertext' => ["v1.$nonce.$tag."];
        yield 'AAD' => [$payload, self::INFO, 'different-aad'];
        yield 'HKDF info' => [$payload, 'service-notification:internal-hmac-client:v1'];
    }

    /** @dataProvider invalidRootKeys */
    public function testRejectsInvalidRootKey(string $key): void
    {
        $this->expectException(InvalidArgumentException::class);
        new InternalHmacSecretCipher($key, self::INFO);
    }

    public static function invalidRootKeys(): iterable
    {
        yield ['!'];
        yield [base64_encode(str_repeat('d', 31))];
        yield [base64_encode(str_repeat('d', 33))];
    }

    public function testRejectsEmptyPlaintext(): void
    {
        $cipher = new InternalHmacSecretCipher($this->rootKey(), self::INFO);
        $this->expectException(InvalidArgumentException::class);
        $cipher->encrypt('');
    }

    private function rootKey(): string
    {
        return base64_encode(str_repeat('d', 32));
    }
}
