<?php

declare(strict_types=1);

namespace Internal\ServiceSdk\Auth;

use InvalidArgumentException;
use RuntimeException;

final class InternalHmacSecretCipher
{
    private string $key;
    private string $aad;

    public function __construct(string $base64RootKey, string $hkdfInfo, string $aad = 'internal-hmac-client:v1')
    {
        if (!extension_loaded('openssl')) {
            throw new RuntimeException('ext-openssl is required for InternalHmacSecretCipher');
        }
        $rootKey = base64_decode($base64RootKey, true);
        if ($rootKey === false || strlen($rootKey) !== 32) {
            throw new InvalidArgumentException('Root key must be a Base64-encoded 32-byte key');
        }

        $this->key = hash_hkdf('sha256', $rootKey, 32, $hkdfInfo);
        $this->aad = $aad;
    }

    public function encrypt(string $plaintext): string
    {
        if ($plaintext === '') {
            throw new InvalidArgumentException('Secret must not be empty');
        }

        $nonce = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $nonce, $tag, $this->aad, 16);
        if ($ciphertext === false || strlen($tag) !== 16) {
            throw new RuntimeException('Internal HMAC client secret encryption failed');
        }

        return implode('.', ['v1', self::encode($nonce), self::encode($tag), self::encode($ciphertext)]);
    }

    public function decrypt(string $payload): string
    {
        $parts = explode('.', $payload, 5);
        if (count($parts) !== 4 || $parts[0] !== 'v1') {
            throw new RuntimeException('Unsupported internal HMAC client secret format');
        }

        $nonce = self::decode($parts[1]);
        $tag = self::decode($parts[2]);
        $ciphertext = self::decode($parts[3]);
        // OpenSSL can authenticate truncated tags, so reject them before decrypting.
        if (strlen($nonce) !== 12 || strlen($tag) !== 16 || $ciphertext === '') {
            throw new RuntimeException('Invalid internal HMAC client secret payload');
        }

        $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $nonce, $tag, $this->aad);
        if ($plaintext === false || $plaintext === '') {
            throw new RuntimeException('Internal HMAC client secret decryption failed');
        }

        return $plaintext;
    }

    public static function fingerprint(string $secret): string
    {
        return substr(hash('sha256', $secret), 0, 16);
    }

    private static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function decode(string $value): string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        if ($decoded === false || self::encode($decoded) !== $value) {
            throw new RuntimeException('Invalid internal HMAC client secret encoding');
        }

        return $decoded;
    }
}
