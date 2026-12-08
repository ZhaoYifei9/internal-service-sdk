<?php

declare(strict_types=1);

namespace Internal\ServiceSdk\Tests;

use Internal\ServiceSdk\Auth\NonceStoreInterface;
use RuntimeException;

final class FakeNonceStore implements NonceStoreInterface
{
    public array $calls = [];
    public bool $unavailable = false;
    private array $keys = [];

    public function acquire(string $key, int $ttlSeconds): bool
    {
        $this->calls[] = [$key, $ttlSeconds];
        if ($this->unavailable) {
            throw new RuntimeException('Store offline');
        }
        $accepted = !isset($this->keys[$key]);
        $this->keys[$key] = true;
        return $accepted;
    }
}
