<?php

declare(strict_types=1);

namespace Internal\ServiceSdk\Exception;

/** 只保留可查单的编号和有限错误码，绝不附带验证码、响应正文或底层异常。 */
final class VoiceOtpException extends InternalServiceException
{
    private string $id;
    private int $statusCode;
    private string $remoteCode;

    public function __construct(string $id, int $statusCode, string $remoteCode)
    {
        parent::__construct(sprintf('voice OTP request failed status=%d code=%s', $statusCode, $remoteCode));
        $this->id = $id;
        $this->statusCode = $statusCode;
        $this->remoteCode = $remoteCode;
    }

    public function id(): string
    {
        return $this->id;
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }

    public function remoteCode(): string
    {
        return $this->remoteCode;
    }
}
