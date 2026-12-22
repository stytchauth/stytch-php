<?php

namespace Stytch\Tests\Unit\Shared;

use Firebase\JWT\JWT;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Stytch\B2B\Client as B2BClient;
use Stytch\Consumer\Client as ConsumerClient;
use Stytch\Consumer\Models\Sessions\AuthenticateJwtRequest;
use Stytch\Consumer\Models\Sessions\AuthenticateResponse;
use Stytch\Core\StytchException;
use Stytch\Shared\B2B\Sessions\AuthenticateJwtResponse as B2BAuthenticateJwtResponse;
use Stytch\Shared\Consumer\Sessions\AuthenticateJwtResponse;

final class AuthenticateJwtTest extends TestCase
{
    private const PROJECT_ID = 'project-test-12345';
    private const KID = 'jwk-test-1';

    private static string $pem;
    private static array $jwk;

    private MockHandler $mock;
    private array $history = [];

    public static function setUpBeforeClass(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        $details = openssl_pkey_get_details($key);
        $b64url = static fn (string $b): string => rtrim(strtr(base64_encode($b), '+/', '-_'), '=');

        self::$pem = $pem;
        self::$jwk = [
            'kty' => 'RSA',
            'use' => 'sig',
            'alg' => 'RS256',
            'kid' => self::KID,
            'n' => $b64url($details['rsa']['n']),
            'e' => $b64url($details['rsa']['e']),
        ];
    }

    protected function setUp(): void
    {
        $this->history = [];
        $this->mock = new MockHandler();
    }

    public function testConsumerReturnsLocalResponseWithoutCallingApi(): void
    {
        $client = $this->consumerClient();
        $this->queueJwks();
        $jwt = $this->consumerJwt();

        $response = $client->sessions->authenticateJwt(['session_jwt' => $jwt]);

        $this->assertInstanceOf(AuthenticateJwtResponse::class, $response);
        $this->assertSame('session-test-1', $response->session->sessionId);
        $this->assertSame('user-test-1', $response->session->userId);
        $this->assertSame($jwt, $response->sessionJwt);
        $this->assertSame(['GET /v1/sessions/jwks/' . self::PROJECT_ID], $this->requestLog());
    }

    public function testConsumerAcceptsRequestObject(): void
    {
        $client = $this->consumerClient();
        $this->queueJwks();

        $response = $client->sessions->authenticateJwt(new AuthenticateJwtRequest($this->consumerJwt()));

        $this->assertInstanceOf(AuthenticateJwtResponse::class, $response);
        $this->assertSame('session-test-1', $response->session->sessionId);
        $this->assertSame(['GET /v1/sessions/jwks/' . self::PROJECT_ID], $this->requestLog());
    }

    public function testConsumerAsyncReturnsLocalResponse(): void
    {
        $client = $this->consumerClient();
        $this->queueJwks();

        $response = $client->sessions->authenticateJwtAsync(['session_jwt' => $this->consumerJwt()])->wait();

        $this->assertInstanceOf(AuthenticateJwtResponse::class, $response);
        $this->assertSame('session-test-1', $response->session->sessionId);
        $this->assertSame(['GET /v1/sessions/jwks/' . self::PROJECT_ID], $this->requestLog());
    }

    public function testConsumerInvalidJwtFallsBackToApi(): void
    {
        $client = $this->consumerClient();
        $this->queueJwks();
        $this->mock->append(new Response(200, [], json_encode([
            'status_code' => 200,
            'request_id' => 'request-id-test',
            'session' => [
                'session_id' => 'session-from-api',
                'user_id' => 'user-test-1',
                'started_at' => '2026-01-01T00:00:00Z',
                'last_accessed_at' => '2026-01-01T00:00:00Z',
                'expires_at' => '2027-01-01T00:00:00Z',
                'attributes' => ['ip_address' => '', 'user_agent' => ''],
                'authentication_factors' => [],
                'roles' => [],
            ],
            'session_token' => 'token',
            'session_jwt' => 'jwt',
            'user' => ['user_id' => 'user-test-1', 'status' => 'active', 'is_locked' => false, 'roles' => []],
        ])));

        $response = $client->sessions->authenticateJwt(['session_jwt' => $this->consumerJwt(['exp' => time() - 60])]);

        $this->assertInstanceOf(AuthenticateResponse::class, $response);
        $this->assertSame('session-from-api', $response->session->sessionId);
        $this->assertSame([
            'GET /v1/sessions/jwks/' . self::PROJECT_ID,
            'POST /v1/sessions/authenticate',
        ], $this->requestLog());
    }

    public function testConsumerKidNotAStringFallsBackToApi(): void
    {
        $client = $this->consumerClient();
        $this->queueJwks();
        $this->mock->append(new Response(401, [], json_encode(['status_code' => 401])));
        $header = JWT::urlsafeB64Encode(json_encode(['alg' => 'RS256', 'kid' => [self::KID]]));

        try {
            $client->sessions->authenticateJwt(['session_jwt' => "{$header}.e30."]);
            $this->fail('Expected the API to reject the token');
        } catch (StytchException $e) {
            $this->assertSame(401, $e->getCode());
        }
        $this->assertSame([
            'GET /v1/sessions/jwks/' . self::PROJECT_ID,
            'POST /v1/sessions/authenticate',
        ], $this->requestLog());
    }

    public function testB2BReturnsLocalResponseWithoutCallingApi(): void
    {
        $client = $this->b2bClient();
        $this->queueJwks();
        $jwt = $this->b2bJwt();

        $response = $client->sessions->authenticateJwt(['session_jwt' => $jwt]);

        $this->assertInstanceOf(B2BAuthenticateJwtResponse::class, $response);
        $this->assertSame('member-session-test-1', $response->memberSession->memberSessionId);
        $this->assertSame('member-test-1', $response->memberSession->memberId);
        $this->assertSame('organization-test-1', $response->memberSession->organizationId);
        $this->assertSame('test-org', $response->memberSession->organizationSlug);
        $this->assertSame($jwt, $response->sessionJwt);
        $this->assertSame(['GET /v1/b2b/sessions/jwks/' . self::PROJECT_ID], $this->requestLog());
    }

    public function testB2BAuthenticateJwtLocalReturnsOrganization(): void
    {
        $client = $this->b2bClient();
        $this->queueJwks();

        $memberSession = $client->sessions->authenticateJwtLocal(['session_jwt' => $this->b2bJwt()]);

        $this->assertSame('organization-test-1', $memberSession->organizationId);
        $this->assertSame('test-org', $memberSession->organizationSlug);
    }

    public function testB2BAsyncReturnsLocalResponse(): void
    {
        $client = $this->b2bClient();
        $this->queueJwks();

        $response = $client->sessions->authenticateJwtAsync(['session_jwt' => $this->b2bJwt()])->wait();

        $this->assertInstanceOf(B2BAuthenticateJwtResponse::class, $response);
        $this->assertSame('member-session-test-1', $response->memberSession->memberSessionId);
        $this->assertSame(['GET /v1/b2b/sessions/jwks/' . self::PROJECT_ID], $this->requestLog());
    }

    public function testB2BInvalidJwtFallsBackToApi(): void
    {
        $client = $this->b2bClient();
        $this->queueJwks();
        $this->mock->append(new Response(401, [], json_encode([
            'status_code' => 401,
            'error_type' => 'session_jwt_invalid',
            'error_message' => 'invalid session jwt',
            'request_id' => 'request-id-test',
        ])));

        try {
            $client->sessions->authenticateJwt(['session_jwt' => $this->b2bJwt(['exp' => time() - 60])]);
            $this->fail('Expected the API to reject the token');
        } catch (StytchException $e) {
            $this->assertSame(401, $e->getCode());
        }
        $this->assertSame([
            'GET /v1/b2b/sessions/jwks/' . self::PROJECT_ID,
            'POST /v1/b2b/sessions/authenticate',
        ], $this->requestLog());
    }

    private function consumerClient(): ConsumerClient
    {
        $client = new ConsumerClient(self::PROJECT_ID, 'secret-test-67890');
        $this->installMockHttp($client);
        return $client;
    }

    private function b2bClient(): B2BClient
    {
        $client = new B2BClient(self::PROJECT_ID, 'secret-test-67890');
        $this->installMockHttp($client);
        return $client;
    }

    private function installMockHttp(object $client): void
    {
        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::history($this->history));
        $core = (new \ReflectionProperty($client, 'client'))->getValue($client);
        (new \ReflectionProperty($core, 'httpClient'))->setValue($core, new GuzzleClient(['handler' => $stack]));
    }

    private function queueJwks(): void
    {
        $this->mock->append(new Response(200, [], json_encode([
            'status_code' => 200,
            'request_id' => 'request-id-test',
            'keys' => [self::$jwk],
        ])));
    }

    private function consumerJwt(array $overrides = []): string
    {
        return $this->sign(array_merge($this->baseClaims('user-test-1'), [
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

    private function b2bJwt(array $overrides = []): string
    {
        return $this->sign(array_merge($this->baseClaims('member-test-1'), [
            'https://stytch.com/session' => [
                'id' => 'member-session-test-1',
                'started_at' => '2026-01-01T00:00:00Z',
                'last_accessed_at' => '2026-01-01T00:00:00Z',
                'expires_at' => '2027-01-01T00:00:00Z',
                'attributes' => ['ip_address' => '', 'user_agent' => ''],
                'authentication_factors' => [],
                'roles' => ['stytch_member'],
            ],
            'https://stytch.com/organization' => [
                'organization_id' => 'organization-test-1',
                'slug' => 'test-org',
            ],
        ], $overrides));
    }

    private function baseClaims(string $sub): array
    {
        $now = time();
        return [
            'iss' => 'stytch.com/' . self::PROJECT_ID,
            'aud' => [self::PROJECT_ID],
            'sub' => $sub,
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + 300,
        ];
    }

    private function sign(array $payload): string
    {
        return JWT::encode($payload, self::$pem, 'RS256', self::KID);
    }

    /** @return list<string> */
    private function requestLog(): array
    {
        return array_map(
            static fn (array $t): string => $t['request']->getMethod() . ' ' . $t['request']->getUri()->getPath(),
            $this->history
        );
    }
}
