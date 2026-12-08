<?php

declare(strict_types=1);

namespace Internal\ServiceSdk\Auth;

interface NonceStoreInterface
{
    /** Atomically reserve the key. Return false only if it exists, and throw on storage failure. */
    public function acquire(string $key, int $ttlSeconds): bool;
}
