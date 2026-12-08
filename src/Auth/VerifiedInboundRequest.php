<?php

declare(strict_types=1);

namespace Internal\ServiceSdk\Auth;

final class VerifiedInboundRequest
{
    private string $clientId;
    private string $actorId;
    private string $actorName;
    /** @var string[] */
    private array $scopes;

    /** @param string[] $scopes */
    public function __construct(string $clientId, string $actorId, string $actorName, array $scopes)
    {
        $this->clientId = $clientId;
        $this->actorId = $actorId;
        $this->actorName = $actorName;
        $this->scopes = $scopes;
    }

    public function clientId(): string
    {
        return $this->clientId;
    }

    public function actorId(): string
    {
        return $this->actorId;
    }

    public function actorName(): string
    {
        return $this->actorName;
    }

    /** @return string[] */
    public function scopes(): array
    {
        return $this->scopes;
    }
}
