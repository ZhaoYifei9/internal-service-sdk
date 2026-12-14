<?php

declare(strict_types=1);

namespace Internal\ServiceSdk\DataMid;

use Internal\ServiceSdk\Http\HttpResponse;

final class BatchReportResult
{
    private int $statusCode;

    private int $accepted;

    private int $rejected;

    private string $firstError;

    public function __construct(int $statusCode, int $accepted, int $rejected, string $firstError = '')
    {
        $this->statusCode = $statusCode;
        $this->accepted = $accepted;
        $this->rejected = $rejected;
        $this->firstError = $firstError;
    }

    public static function fromHttpResponse(HttpResponse $response): self
    {
        // Preserve the distinction between an empty error list [] and a malformed object {}.
        $body = json_decode($response->body());
        $data = $body->data ?? null;
        if (($body->code ?? null) !== 200
            || !is_int($data->accepted ?? null) || $data->accepted < 0
            || !is_int($data->rejected ?? null) || $data->rejected < 0
            || !is_array($data->errors ?? null) || count($data->errors) !== $data->rejected
        ) {
            return new self($response->statusCode(), -1, -1);
        }
        foreach ($data->errors as $error) {
            if (!is_string($error->event_id ?? null) || !is_string($error->error ?? null) || $error->error === '') {
                return new self($response->statusCode(), -1, -1);
            }
        }

        return new self($response->statusCode(), $data->accepted, $data->rejected, $data->errors[0]->error ?? '');
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }

    public function accepted(): int
    {
        return $this->accepted;
    }

    public function rejected(): int
    {
        return $this->rejected;
    }

    public function firstError(): string
    {
        return $this->firstError;
    }

    public function isComplete(int $expected): bool
    {
        return $expected > 0
            && $this->statusCode === 200
            && $this->accepted === $expected
            && $this->rejected === 0
            && $this->firstError === '';
    }
}
