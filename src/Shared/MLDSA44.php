<?php

namespace Stytch\Shared;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Stytch\Core\MLDSAUnsupportedException;

/**
 * Decodes JWTs signed with ML-DSA-44 (RFC 9964)
 *
 * decode() is inherited, so the claim checks are the same as for RS256. This class only replaces
 * the list of algorithms that decode() accepts.
 *
 * @internal
 */
class MLDSA44 extends JWT
{
    public const ALG = 'ML-DSA-44';

    private const PUBLIC_KEY_BYTES = 1312;

    // SubjectPublicKeyInfo header for an ML-DSA-44 key (OID 2.16.840.1.101.3.4.3.17) with a 1312-byte BIT STRING
    private const SPKI_PREFIX = '30820532300b06096086480165030403110382052100';

    /**
     * ML-DSA hashes the message itself, so openssl_verify() gets 0 (no separate digest).
     *
     * @var array<string, array{string, int}>
     */
    public static $supported_algs = [self::ALG => ['openssl', 0]];

    /**
     * Convert an AKP JWK to a Key object
     *
     * @param array $jwk JWK data
     * @return Key
     * @throws \UnexpectedValueException If the JWK is not a valid ML-DSA-44 public key
     * @throws MLDSAUnsupportedException If this PHP runtime cannot verify ML-DSA signatures
     */
    public static function parseKey(array $jwk): Key
    {
        if (($jwk['kty'] ?? null) !== 'AKP' || ($jwk['alg'] ?? null) !== self::ALG) {
            throw new \UnexpectedValueException('ML-DSA-44 needs an AKP key with alg ML-DSA-44');
        }

        $pub = is_string($jwk['pub'] ?? null) ? self::urlsafeB64Decode($jwk['pub']) : '';
        if (strlen($pub) !== self::PUBLIC_KEY_BYTES) {
            throw new \UnexpectedValueException(
                'ML-DSA-44 public key must be ' . self::PUBLIC_KEY_BYTES . ' bytes, got ' . strlen($pub)
            );
        }

        // PHP older than 8.4 can load the key but cannot verify without a separate digest.
        // OpenSSL older than 3.5 cannot load the key.
        $pem = "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode(hex2bin(self::SPKI_PREFIX) . $pub), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
        $key = PHP_VERSION_ID >= 80400 ? openssl_pkey_get_public($pem) : false;
        if ($key === false) {
            throw new MLDSAUnsupportedException();
        }

        return new Key($key, self::ALG);
    }
}
