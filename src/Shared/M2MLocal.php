<?php

namespace Stytch\Shared;

/**
 * Scope checks for M2M access tokens
 *
 * Mirrors the logic from stytch-node/lib/b2c/m2m_local.ts
 */
class M2MLocal
{
    /**
     * Check that an M2M client has every required scope
     *
     * Scopes are either a plain string ("admin") or in the form "action:resource" ("read:users"). A client
     * scope with a wildcard resource ("read:*") matches every resource for that action. Wildcards are not
     * supported in the action.
     *
     * @param array $hasScopes Scopes granted to the client
     * @param array $requiredScopes Scopes that the client must have
     * @return bool True if the client has every required scope
     */
    public static function performAuthorizationCheck(array $hasScopes, array $requiredScopes): bool
    {
        foreach ($requiredScopes as $requiredScope) {
            // "read:users" is also granted by "read:*"
            $wildcard = str_contains($requiredScope, ':') ? explode(':', $requiredScope, 2)[0] . ':*' : null;
            if (!in_array($requiredScope, $hasScopes, true) && !in_array($wildcard, $hasScopes, true)) {
                return false;
            }
        }

        return true;
    }
}
