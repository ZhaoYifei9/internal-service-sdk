<?php

declare(strict_types=1);

namespace Internal\ServiceSdk\Auth;

final class InboundHmacRequest
{
    private string $method;
    private string $pathAndQuery;
    private string $body;
    /** @var array<string, string> */
    private array $headers;

    /** @param array<string, string> $headers Header lines, keyed by name. Query excludes the leading '?'. */
    public function __construct(string $method, string $path, string $query, string $body, array $headers)
    {
        $this->method = $method;
        $this->pathAndQuery = $path . ($query === '' ? '' : '?' . $query);
        $this->body = $body;
        $this->headers = array_change_key_case($headers, CASE_LOWER);
    }

    public function method(): string
    {
        return $this->method;
    }

    public function pathAndQuery(): string
    {
        return $this->pathAndQuery;
    }

    public function body(): string
    {
        return $this->body;
    }

    public function clientId(): string
    {
        return $this->header('X-Internal-Client-Id');
    }

    public function header(string $name): string
    {
        return trim($this->headers[strtolower($name)] ?? '');
    }
}
