<?php

namespace Stytch\Shared\B2B\Sessions;

use Stytch\B2B\Models\Sessions\MemberSession;

/**
 * Result of Sessions::authenticateJwt when the JWT was verified locally.
 */
final class AuthenticateJwtResponse
{
    public MemberSession $memberSession;
    public string $sessionJwt;

    public function __construct(MemberSession $memberSession, string $sessionJwt)
    {
        $this->memberSession = $memberSession;
        $this->sessionJwt = $sessionJwt;
    }

    public static function fromArray(array $data): static
    {
        return new static(
            MemberSession::fromArray($data['member_session']),
            $data['session_jwt']
        );
    }

    public function toArray(): array
    {
        return [
            'member_session' => $this->memberSession,
            'session_jwt' => $this->sessionJwt,
        ];
    }
}
