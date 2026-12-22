<?php

namespace Stytch\Shared\Consumer\IDP;

use Stytch\Consumer\Models\Sessions\AuthorizationCheck;

/**
 * Request for IDP::introspectAccessTokenLocal.
 */
final class IntrospectAccessTokenLocalRequest
{
    /** The access token to introspect. */
    public string $accessToken;

    /** The maximum allowable difference when comparing timestamps, in seconds. Defaults to 0. */
    public ?int $clockToleranceSeconds = null;

    /** If set, the token must have been issued (based on the "iat" claim) less than this many seconds ago. */
    public ?int $maxTokenAgeSeconds = null;

    /** If set, the token's scopes must allow this action on this resource, based on the project's RBAC policy. */
    public ?AuthorizationCheck $authorizationCheck = null;

    public function __construct(
        string $accessToken,
        ?int $clockToleranceSeconds = null,
        ?int $maxTokenAgeSeconds = null,
        ?AuthorizationCheck $authorizationCheck = null
    ) {
        $this->accessToken = $accessToken;
        $this->clockToleranceSeconds = $clockToleranceSeconds;
        $this->maxTokenAgeSeconds = $maxTokenAgeSeconds;
        $this->authorizationCheck = $authorizationCheck;
    }

    public static function fromArray(array $data): static
    {
        return new static(
            $data['access_token'],
            $data['clock_tolerance_seconds'] ?? null,
            $data['max_token_age_seconds'] ?? null,
            isset($data['authorization_check']) ? AuthorizationCheck::fromArray($data['authorization_check']) : null
        );
    }

    public function toArray(): array
    {
        return [
            'access_token' => $this->accessToken,
            'clock_tolerance_seconds' => $this->clockToleranceSeconds,
            'max_token_age_seconds' => $this->maxTokenAgeSeconds,
            'authorization_check' => $this->authorizationCheck?->toArray(),
        ];
    }
}
