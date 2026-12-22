<?php

namespace Stytch\Shared\Consumer\M2M;

/**
 * Result of M2M::authenticateToken.
 */
final class AuthenticateTokenResponse
{
    /** The ID of the client that the token was issued to. */
    public string $clientId;

    /** The scopes granted to the client. */
    public array $scopes;

    /** The custom claims in the token. */
    public array $customClaims;

    public function __construct(string $clientId, array $scopes, array $customClaims)
    {
        $this->clientId = $clientId;
        $this->scopes = $scopes;
        $this->customClaims = $customClaims;
    }

    public static function fromArray(array $data): static
    {
        return new static($data['client_id'], $data['scopes'], $data['custom_claims']);
    }

    public function toArray(): array
    {
        return [
            'client_id' => $this->clientId,
            'scopes' => $this->scopes,
            'custom_claims' => $this->customClaims,
        ];
    }
}
