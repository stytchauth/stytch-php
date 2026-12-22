<?php

namespace Stytch\Tests\Helpers;

use Firebase\JWT\JWT;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

/**
 * Test keys, tokens, and a mocked API for tests of local JWT verification
 */
trait LocalJwtFixtures
{
    // PKCS#8 wrapper for a 32-byte ML-DSA-44 seed, because OpenSSL cannot build a private key from a raw seed.
    private static string $pkcs8SeedPrefix = '3034020100300b060960864801650304031104228020';

    private static ?array $fixtures = null;

    private MockHandler $mock;
    private array $history = [];

    protected function setUp(): void
    {
        $this->history = [];
        $this->mock = new MockHandler();
    }

    /** @return iterable<array{string}> */
    public static function algorithms(): iterable
    {
        yield 'RS256' => ['RS256'];
        yield 'ML-DSA-44' => ['ML-DSA-44'];
    }

    private static function runtimeSupportsMLDSA(): bool
    {
        if (PHP_VERSION_ID < 80400) {
            return false;
        }
        preg_match('/^OpenSSL (\d+\.\d+)/', OPENSSL_VERSION_TEXT, $matches);
        return version_compare($matches[1] ?? '0', '3.5', '>=');
    }

    private function requireMLDSA(): void
    {
        if (self::runtimeSupportsMLDSA()) {
            return;
        }
        $reason = 'ML-DSA-44 needs PHP 8.4+ with OpenSSL 3.5+, and this is PHP ' . PHP_VERSION . ' with ' . OPENSSL_VERSION_TEXT;
        if (getenv('STYTCH_REQUIRE_MLDSA')) {
            $this->fail("STYTCH_REQUIRE_MLDSA is set, but {$reason}");
        }
        $this->markTestSkipped($reason);
    }

    private static function fixtures(): array
    {
        return self::$fixtures ??= json_decode(
            file_get_contents(__DIR__ . '/../fixtures/mldsa44_fixtures.json'),
            true
        );
    }

    /** @return array<string, array> The fixture JWKS, indexed by kid */
    private static function jwks(): array
    {
        return array_column(self::fixtures()['jwks']['keys'], null, 'kid');
    }

    private static function kid(string $kty): string
    {
        foreach (self::jwks() as $kid => $jwk) {
            if ($jwk['kty'] === $kty && ($jwk['pub'] ?? null) !== '') {
                return $kid;
            }
        }
        throw new \LogicException("No {$kty} key in the fixtures");
    }

    private function sign(array $claims, string $alg): string
    {
        $keys = self::fixtures()['private_keys'];
        if ($alg === 'RS256') {
            return JWT::encode($claims, $keys['rsa_pkcs8_pem'], 'RS256', self::kid('RSA'));
        }

        $this->requireMLDSA();
        $der = hex2bin(self::$pkcs8SeedPrefix) . JWT::urlsafeB64Decode($keys['mldsa44_seed_b64url']);
        $pem = "-----BEGIN PRIVATE KEY-----\n" . base64_encode($der) . "\n-----END PRIVATE KEY-----\n";
        $header = ['alg' => 'ML-DSA-44', 'kid' => self::kid('AKP'), 'typ' => 'JWT'];
        $input = JWT::urlsafeB64Encode(json_encode($header)) . '.' . JWT::urlsafeB64Encode(json_encode($claims));
        $this->assertTrue(openssl_sign($input, $signature, $pem, 0));

        return $input . '.' . JWT::urlsafeB64Encode($signature);
    }

    private function claims(array $overrides = []): array
    {
        $now = time();
        return array_merge([
            'sub' => 'client-test-1',
            'scope' => 'read:users',
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + 300,
            'iss' => 'stytch.com/' . self::fixtures()['project_id'],
            'aud' => [self::fixtures()['project_id']],
        ], $overrides);
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function client(string $class): object
    {
        $client = new $class(self::fixtures()['project_id'], 'secret-test-67890');
        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::history($this->history));
        $core = (new \ReflectionProperty($client, 'client'))->getValue($client);
        (new \ReflectionProperty($core, 'httpClient'))->setValue($core, new GuzzleClient(['handler' => $stack]));
        return $client;
    }

    private function queueJwks(): void
    {
        $this->mock->append(new Response(200, [], json_encode([
            'status_code' => 200,
            'request_id' => 'request-id-test',
            'keys' => self::fixtures()['jwks']['keys'],
        ])));
    }

    /** @return list<string> */
    private function requestedPaths(): array
    {
        return array_map(static fn (array $t): string => $t['request']->getUri()->getPath(), $this->history);
    }
}
