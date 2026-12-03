<?php

namespace Stytch\Shared\Consumer\Sessions;

use Stytch\Consumer\Models\Sessions\Session;

/**
 * Result of Sessions::authenticateJwt when the JWT was verified locally.
 */
final class AuthenticateJwtResponse
{
    public Session $session;
    public string $sessionJwt;

    public function __construct(Session $session, string $sessionJwt)
    {
        $this->session = $session;
        $this->sessionJwt = $sessionJwt;
    }

    public static function fromArray(array $data): static
    {
        return new static(
            Session::fromArray($data['session']),
            $data['session_jwt']
        );
    }

    public function toArray(): array
    {
        return [
            'session' => $this->session,
            'session_jwt' => $this->sessionJwt,
        ];
    }
}
