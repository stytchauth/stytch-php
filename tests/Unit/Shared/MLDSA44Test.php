<?php

namespace Stytch\Tests\Unit\Shared;

use Firebase\JWT\JWT;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Stytch\B2B\Client as B2BClient;
use Stytch\Consumer\Client as ConsumerClient;
use Stytch\Core\MLDSAUnsupportedException;
use Stytch\Core\StytchException;
use Stytch\Shared\B2B\Sessions\AuthenticateJwtResponse as B2BAuthenticateJwtResponse;
use Stytch\Shared\Consumer\Sessions\AuthenticateJwtResponse;
use Stytch\Shared\JwtHelpers;
use Stytch\Shared\MLDSA44;

final class MLDSA44Test extends TestCase
{
    // PKCS#8 wrapper for a 32-byte ML-DSA-44 seed, because OpenSSL cannot build a private key from a raw seed.
    private const PKCS8_SEED_PREFIX = '3034020100300b060960864801650304031104228020';

    private static ?array $fixtures = null;

    private MockHandler $mock;
    private array $history = [];

    protected function setUp(): void
    {
        $this->history = [];
        $this->mock = new MockHandler();
    }

    // Tokens signed by an independent implementation

    /** @return iterable<string, array{string, ?string}> */
    public static function fixtureTokens(): iterable
    {
        yield 'valid ML-DSA-44' => ['valid_mldsa', null];
        yield 'valid RS256' => ['valid_rs256', null];
        yield 'tampered signature' => ['tampered_mldsa', 'Signature verification failed'];
        yield 'expired' => ['expired_mldsa', 'Expired token'];
        yield 'wrong audience' => ['wrong_aud_mldsa', 'Invalid audience'];
        yield 'wrong issuer' => ['wrong_iss_mldsa', 'Invalid issuer'];
        yield 'unknown kid' => ['unknown_kid_mldsa', 'No matching key found in JWKS'];
        // The fixture file expects unknown_kid here, because other SDKs drop unusable keys when they load the JWKS.
        // This SDK keeps every key and parses only the one that the token names, so the parsing error is reported.
        yield 'AKP key with an empty pub' => ['empty_pub_kid_mldsa', 'Failed to parse JWK'];
        yield 'ML-DSA-44 alg with an RSA kid' => ['mldsa_alg_with_rsa_kid', 'Failed to parse JWK'];
        yield 'RS256 alg with an AKP kid' => ['rs256_alg_with_akp_kid', 'Failed to parse JWK'];
    }

    #[DataProvider('fixtureTokens')]
    public function testFixtureToken(string $name, ?string $error): void
    {
        $token = self::fixtures()['tokens'][$name]['token'];
        if (self::headerAlg($token) === MLDSA44::ALG) {
            $this->requireMLDSA();
        }
        if ($error !== null) {
            $this->expectException(StytchException::class);
            $this->expectExceptionMessage($error);
        }

        $result = $this->verify($token);

        $this->assertStringStartsWith('m2m-client-test', $result['payload']['sub']);
    }

    public function testEveryFixtureTokenIsTested(): void
    {
        $tested = array_column(iterator_to_array(self::fixtureTokens()), 0);

        $this->assertEqualsCanonicalizing(array_keys(self::fixtures()['tokens']), $tested);
    }

    // Claim checks, which must give the same outcome for both algorithms

    /** @return iterable<string, array{string, array, array, ?string}> */
    public static function claimCases(): iterable
    {
        $now = time();
        $cases = [
            'valid' => [[], [], null],
            'aud string' => [['aud' => self::fixtures()['project_id']], [], null],
            'exp within clock tolerance' => [['exp' => $now - 5], ['clock_tolerance_seconds' => 120], null],
            'nbf within clock tolerance' => [['nbf' => $now + 60], ['clock_tolerance_seconds' => 120], null],
            'younger than max age' => [['iat' => $now - 30], ['max_token_age_seconds' => 300], null],
            'expired' => [['exp' => $now - 10], [], 'Expired token'],
            'not valid yet' => [['nbf' => $now + 300], [], 'Cannot handle token with nbf prior to'],
            'wrong issuer' => [['iss' => 'stytch.com/project-test-other'], [], 'Invalid issuer'],
            'wrong audience' => [['aud' => ['project-test-other']], [], 'Invalid audience'],
            'older than max age' => [['iat' => $now - 120], ['max_token_age_seconds' => 60], 'more than 60 seconds ago'],
        ];
        foreach ($cases as $name => $case) {
            foreach (['RS256', 'ML-DSA-44'] as $alg) {
                yield "{$name} ({$alg})" => [$alg, ...$case];
            }
        }
    }

    #[DataProvider('claimCases')]
    public function testClaims(string $alg, array $overrides, array $options, ?string $error): void
    {
        $token = $this->sign($this->claims($overrides), $alg);
        if ($error !== null) {
            $this->expectException(StytchException::class);
            $this->expectExceptionMessage($error);
        }

        $result = $this->verify($token, $options);

        $this->assertSame('client-test-1', $result['payload']['sub']);
        $this->assertSame(['scope' => 'read:users'], $result['custom_claims']);
    }

    #[DataProvider('algorithms')]
    public function testRejectsTamperedPayload(string $alg): void
    {
        [$header, , $signature] = explode('.', $this->sign($this->claims(), $alg));
        $payload = JWT::urlsafeB64Encode(json_encode($this->claims(['sub' => 'client-test-other'])));

        $this->expectException(StytchException::class);
        $this->expectExceptionMessage('Signature verification failed');

        $this->verify("{$header}.{$payload}.{$signature}");
    }

    /** @return iterable<array{string}> */
    public static function algorithms(): iterable
    {
        yield 'RS256' => ['RS256'];
        yield 'ML-DSA-44' => ['ML-DSA-44'];
    }

    /** @return iterable<array{mixed}> */
    public static function rejectedAlgs(): iterable
    {
        yield 'none' => ['none'];
        yield 'HS256' => ['HS256'];
        yield 'RS512' => ['RS512'];
        yield 'ML-DSA-65' => ['ML-DSA-65'];
        yield 'not a string' => [['RS256']];
        yield 'missing' => [null];
    }

    #[DataProvider('rejectedAlgs')]
    public function testRejectsEveryOtherAlg(mixed $alg): void
    {
        $header = JWT::urlsafeB64Encode(json_encode(['alg' => $alg, 'kid' => self::kid('RSA')]));
        [, $payload, $signature] = explode('.', self::fixtures()['tokens']['valid_rs256']['token']);

        $this->expectException(StytchException::class);
        $this->expectExceptionMessage('Unsupported JWT algorithm');

        $this->verify("{$header}.{$payload}.{$signature}");
    }

    public function testRejectsEcKeyLabelledRs256(): void
    {
        $ec = openssl_pkey_get_details(openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]))['ec'];
        $jwks = [self::kid('RSA') => [
            'kty' => 'EC',
            'alg' => 'RS256',
            'kid' => self::kid('RSA'),
            'crv' => 'P-256',
            'x' => JWT::urlsafeB64Encode($ec['x']),
            'y' => JWT::urlsafeB64Encode($ec['y']),
        ]];

        $this->expectException(StytchException::class);
        $this->expectExceptionMessage('Failed to parse JWK');

        JwtHelpers::authenticateJwtLocal(
            $jwks,
            self::fixtures()['tokens']['valid_rs256']['token'],
            self::fixtures()['project_id']
        );
    }

    public function testRejectsAkpKeyWithAnotherAlg(): void
    {
        $jwks = self::jwks();
        $jwks[self::kid('AKP')]['alg'] = 'ML-DSA-65';

        $this->expectException(StytchException::class);
        $this->expectExceptionMessage('Failed to parse JWK');

        JwtHelpers::authenticateJwtLocal(
            $jwks,
            self::fixtures()['tokens']['valid_mldsa']['token'],
            self::fixtures()['project_id']
        );
    }

    /**
     * The README's recipe for fetching the JWKS. The API returns every field of a key, including the empty ones.
     */
    #[DataProvider('algorithms')]
    public function testVerifiesWithJwksFetchedFromApi(string $alg): void
    {
        $token = $this->sign($this->claims(), $alg);
        $projectId = self::fixtures()['project_id'];
        $emptyKey = [
            'kty' => '', 'use' => '', 'key_ops' => [], 'alg' => '', 'kid' => '',
            'x5c' => [], 'x5tS256' => '', 'n' => '', 'e' => '', 'pub' => '',
        ];
        $keys = array_map(
            static fn (string $kty): array => self::jwks()[self::kid($kty)] + $emptyKey,
            ['RSA', 'AKP']
        );
        $this->mock->append(new Response(200, [], json_encode([
            'status_code' => 200,
            'request_id' => 'request-id-test',
            'keys' => $keys,
        ])));

        $response = (new GuzzleClient(['handler' => HandlerStack::create($this->mock)]))
            ->get("https://api.stytch.com/v1/sessions/jwks/{$projectId}");
        $jwks = array_column(json_decode($response->getBody()->getContents(), true)['keys'], null, 'kid');
        $payload = JwtHelpers::authenticateJwtLocal($jwks, $token, $projectId)['payload'];

        $this->assertSame('client-test-1', $payload['sub']);
    }

    // Client methods

    #[DataProvider('algorithms')]
    public function testConsumerSessions(string $alg): void
    {
        $client = $this->client(ConsumerClient::class);
        $token = $this->sign($this->sessionClaims(), $alg);
        $this->queueJwks();

        $session = $client->sessions->authenticateJwtLocal(['session_jwt' => $token]);
        $response = $client->sessions->authenticateJwt(['session_jwt' => $token]);

        $this->assertSame('client-test-1', $session->userId);
        $this->assertInstanceOf(AuthenticateJwtResponse::class, $response);
        $this->assertSame('session-test-1', $response->session->sessionId);
        $this->assertSame(['/v1/sessions/jwks/' . self::fixtures()['project_id']], $this->requestedPaths());
    }

    #[DataProvider('algorithms')]
    public function testB2BSessions(string $alg): void
    {
        $client = $this->client(B2BClient::class);
        $token = $this->sign($this->sessionClaims([
            'https://stytch.com/organization' => [
                'organization_id' => 'organization-test-1',
                'organization_slug' => 'test-org',
            ],
        ]), $alg);
        $this->queueJwks();

        $session = $client->sessions->authenticateJwtLocal(['session_jwt' => $token]);
        $response = $client->sessions->authenticateJwt(['session_jwt' => $token]);

        $this->assertSame('client-test-1', $session->memberId);
        $this->assertSame('organization-test-1', $session->organizationId);
        $this->assertInstanceOf(B2BAuthenticateJwtResponse::class, $response);
        $this->assertSame(['/v1/b2b/sessions/jwks/' . self::fixtures()['project_id']], $this->requestedPaths());
    }

    public function testUnknownKidDoesNotRefetchJwksWhileCached(): void
    {
        $client = $this->client(ConsumerClient::class);
        $this->queueJwks();
        $token = self::fixtures()['tokens']['unknown_kid_mldsa']['token'];

        for ($i = 0; $i < 3; $i++) {
            try {
                $client->sessions->authenticateJwtLocal(['session_jwt' => $token]);
                $this->fail('Expected an unknown kid to be rejected');
            } catch (StytchException $e) {
                $this->assertStringContainsString('No matching key found in JWKS', $e->getMessage());
            }
        }

        $this->assertCount(1, $this->history);
    }

    // Runtimes without ML-DSA

    public function testUnsupportedRuntimeThrowsAndStillVerifiesRs256(): void
    {
        if (self::runtimeSupportsMLDSA()) {
            $this->markTestSkipped('This runtime supports ML-DSA-44');
        }

        $rs256 = $this->verify(self::fixtures()['tokens']['valid_rs256']['token']);
        $this->assertStringStartsWith('m2m-client-test', $rs256['payload']['sub']);

        $this->expectException(MLDSAUnsupportedException::class);
        $this->expectExceptionMessage('PHP 8.4 or newer with OpenSSL 3.5 or newer');

        $this->verify(self::fixtures()['tokens']['valid_mldsa']['token']);
    }

    public function testUnsupportedRuntimeFallsBackToApi(): void
    {
        if (self::runtimeSupportsMLDSA()) {
            $this->markTestSkipped('This runtime supports ML-DSA-44');
        }

        $client = $this->client(ConsumerClient::class);
        $this->queueJwks();
        $this->mock->append(new Response(401, [], json_encode(['status_code' => 401])));

        try {
            $client->sessions->authenticateJwt([
                'session_jwt' => self::fixtures()['tokens']['valid_mldsa']['token'],
            ]);
            $this->fail('Expected the response from the API');
        } catch (StytchException $e) {
            $this->assertSame(401, $e->getCode());
        }
        $this->assertSame([
            '/v1/sessions/jwks/' . self::fixtures()['project_id'],
            '/v1/sessions/authenticate',
        ], $this->requestedPaths());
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
            file_get_contents(__DIR__ . '/../../fixtures/mldsa44_fixtures.json'),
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

    private static function headerAlg(string $token): string
    {
        return json_decode(JWT::urlsafeB64Decode(explode('.', $token)[0]), true)['alg'];
    }

    private function verify(string $token, array $options = []): array
    {
        return JwtHelpers::authenticateJwtLocal(self::jwks(), $token, self::fixtures()['project_id'], $options);
    }

    private function sign(array $claims, string $alg): string
    {
        $keys = self::fixtures()['private_keys'];
        if ($alg === 'RS256') {
            return JWT::encode($claims, $keys['rsa_pkcs8_pem'], 'RS256', self::kid('RSA'));
        }

        $this->requireMLDSA();
        $der = hex2bin(self::PKCS8_SEED_PREFIX) . JWT::urlsafeB64Decode($keys['mldsa44_seed_b64url']);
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

    private function sessionClaims(array $overrides = []): array
    {
        return $this->claims(array_merge([
            'https://stytch.com/session' => [
                'id' => 'session-test-1',
                'started_at' => '2026-01-01T00:00:00Z',
                'last_accessed_at' => '2026-01-01T00:00:00Z',
                'expires_at' => '2027-01-01T00:00:00Z',
                'attributes' => ['ip_address' => '', 'user_agent' => ''],
                'authentication_factors' => [],
            ],
        ], $overrides));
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
