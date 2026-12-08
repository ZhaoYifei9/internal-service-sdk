<?php

declare(strict_types=1);

namespace Internal\ServiceSdk\Auth;

use Internal\ServiceSdk\Exception\InternalServiceException;

final class InboundHmacException extends InternalServiceException
{
    public const MISSING_HEADERS = 1;
    public const MISSING_SECRET = 2;
    public const INVALID_TIMESTAMP = 3;
    public const EXPIRED_TIMESTAMP = 4;
    public const INVALID_NONCE = 5;
    public const INVALID_SIGNATURE = 6;
    public const INVALID_CONTEXT = 7;
    public const SIGNATURE_MISMATCH = 8;
    public const REPLAYED_NONCE = 9;
    public const REPLAY_PROTECTION_UNAVAILABLE = 10;
}
