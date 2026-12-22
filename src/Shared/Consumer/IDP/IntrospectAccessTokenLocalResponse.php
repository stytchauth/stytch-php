<?php

namespace Stytch\Shared\Consumer\IDP;

/**
 * Result of IDP::introspectAccessTokenLocal.
 */
final class IntrospectAccessTokenLocalResponse
{
    /** The subject of the token. */
    public string $subject;

    /** The space-separated scopes of the token. */
    public ?string $scope;

    /** The audience of the token. */
    public string|array $audience;

    /** When the token expires, as a Unix timestamp. */
    public ?int $expiresAt;

    /** When the token was issued, as a Unix timestamp. */
    public ?int $issuedAt;

    /** The issuer of the token. */
    public string $issuer;

    /** When the token becomes valid, as a Unix timestamp. */
    public ?int $notBefore;

    /** The type of the token, which is always "access_token". */
    public string $tokenType;

    /** The custom claims in the token. */
    public array $customClaims;

    public function __construct(
        string $subject,
        ?string $scope,
        string|array $audience,
        ?int $expiresAt,
        ?int $issuedAt,
        string $issuer,
        ?int $notBefore,
        string $tokenType,
        array $customClaims
    ) {
        $this->subject = $subject;
        $this->scope = $scope;
        $this->audience = $audience;
        $this->expiresAt = $expiresAt;
        $this->issuedAt = $issuedAt;
        $this->issuer = $issuer;
        $this->notBefore = $notBefore;
        $this->tokenType = $tokenType;
        $this->customClaims = $customClaims;
    }

    public static function fromArray(array $data): static
    {
        return new static(
            $data['subject'],
            $data['scope'],
            $data['audience'],
            $data['expires_at'],
            $data['issued_at'],
            $data['issuer'],
            $data['not_before'],
            $data['token_type'],
            $data['custom_claims']
        );
    }

    public function toArray(): array
    {
        return [
            'subject' => $this->subject,
            'scope' => $this->scope,
            'audience' => $this->audience,
            'expires_at' => $this->expiresAt,
            'issued_at' => $this->issuedAt,
            'issuer' => $this->issuer,
            'not_before' => $this->notBefore,
            'token_type' => $this->tokenType,
            'custom_claims' => $this->customClaims,
        ];
    }
}
