<?php

namespace Stytch\Shared\Consumer\M2M;

/**
 * Request for M2M::authenticateToken.
 */
final class AuthenticateTokenRequest
{
    /** The M2M access token to authenticate. */
    public string $accessToken;

    /** Scopes that the token must have. */
    public ?array $requiredScopes = null;

    /** The maximum allowable difference when comparing timestamps, in seconds. Defaults to 0. */
    public ?int $clockToleranceSeconds = null;

    /** If set, the token must have been issued (based on the "iat" claim) less than this many seconds ago. */
    public ?int $maxTokenAgeSeconds = null;

    public function __construct(
        string $accessToken,
        ?array $requiredScopes = null,
        ?int $clockToleranceSeconds = null,
        ?int $maxTokenAgeSeconds = null
    ) {
        $this->accessToken = $accessToken;
        $this->requiredScopes = $requiredScopes;
        $this->clockToleranceSeconds = $clockToleranceSeconds;
        $this->maxTokenAgeSeconds = $maxTokenAgeSeconds;
    }

    public static function fromArray(array $data): static
    {
        return new static(
            $data['access_token'],
            $data['required_scopes'] ?? null,
            $data['clock_tolerance_seconds'] ?? null,
            $data['max_token_age_seconds'] ?? null
        );
    }

    public function toArray(): array
    {
        return [
            'access_token' => $this->accessToken,
            'required_scopes' => $this->requiredScopes,
            'clock_tolerance_seconds' => $this->clockToleranceSeconds,
            'max_token_age_seconds' => $this->maxTokenAgeSeconds,
        ];
    }
}
