<?php

namespace Stytch\Core;

/**
 * Thrown when verifying an ML-DSA-44 JWT on a PHP runtime that cannot verify ML-DSA signatures
 */
class MLDSAUnsupportedException extends StytchException
{
    public function __construct()
    {
        parent::__construct(
            'Verifying ML-DSA-44 JWTs needs PHP 8.4 or newer with OpenSSL 3.5 or newer, and this is PHP '
            . PHP_VERSION . ' with ' . OPENSSL_VERSION_TEXT
        );
    }
}
