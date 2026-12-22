<?php

namespace Stytch\Tests\Unit\Shared;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Stytch\B2B\Client as B2BClient;
use Stytch\B2B\Models\Sessions\AuthorizationCheck as B2BAuthorizationCheck;
use Stytch\Consumer\Client as ConsumerClient;
use Stytch\Consumer\Models\Sessions\AuthorizationCheck;
use Stytch\Core\MLDSAUnsupportedException;
use Stytch\Core\StytchException;
use Stytch\Shared\B2B\IDP\IntrospectAccessTokenLocalRequest as B2BIntrospectAccessTokenLocalRequest;
use Stytch\Shared\Consumer\IDP\IntrospectAccessTokenLocalRequest;
use Stytch\Shared\Consumer\M2M\AuthenticateTokenRequest;
use Stytch\Shared\M2MLocal;
use Stytch\Tests\Helpers\LocalJwtFixtures;

final class AccessTokenTest extends TestCase
{
    use LocalJwtFixtures;

    private const ORG_CLAIM = ['https://stytch.com/organization' => [
        'organization_id' => 'organization-test-1',
        'slug' => 'test-org',
    ]];
    private const CHECK = ['resource_id' => 'documents', 'action' => 'read'];
    private const B2B_CHECK = self::CHECK + ['organization_id' => 'organization-test-1'];
    private const POLICY = [
        'roles' => [],
        'resources' => [],
        'scopes' => [
            ['scope' => 'read:users', 'permissions' => [['resource_id' => 'documents', 'actions' => ['read']]]],
            ['scope' => 'admin', 'permissions' => [['resource_id' => 'documents', 'actions' => ['*']]]],
        ],
    ];

    // M2M

    /** @return iterable<string, array{class-string, string}> */
    public static function m2mClients(): iterable
    {
        foreach (['RS256', 'ML-DSA-44'] as $alg) {
            yield "consumer ({$alg})" => [ConsumerClient::class, $alg];
            yield "B2B ({$alg})" => [B2BClient::class, $alg];
        }
    }

    #[DataProvider('m2mClients')]
    public function testM2MAuthenticateToken(string $clientClass, string $alg): void
    {
        $client = $this->client($clientClass);
        $token = $this->sign($this->claims(['scope' => 'read:users write:*', 'tier' => 'gold']), $alg);
        $this->queueJwks();

        $response = $client->m2m->authenticateToken([
            'access_token' => $token,
            'required_scopes' => ['read:users', 'write:books'],
        ]);

        $this->assertSame([
            'client_id' => 'client-test-1',
            'scopes' => ['read:users', 'write:*'],
            'custom_claims' => ['tier' => 'gold'],
        ], $response->toArray());
        $this->assertCount(1, $this->history);
    }

    #[DataProvider('algorithms')]
    public function testM2MAcceptsRequestObjectAndAsync(string $alg): void
    {
        $client = $this->client(ConsumerClient::class);
        $this->queueJwks();
        $request = new AuthenticateTokenRequest($this->sign($this->claims(), $alg), ['read:users']);

        $this->assertSame('client-test-1', $client->m2m->authenticateToken($request)->clientId);
        $this->assertSame('client-test-1', $client->m2m->authenticateTokenAsync($request)->wait()->clientId);
    }

    #[DataProvider('algorithms')]
    public function testM2MMissingScope(string $alg): void
    {
        $client = $this->client(ConsumerClient::class);
        $token = $this->sign($this->claims(), $alg);
        $this->queueJwks();

        $this->expectException(StytchException::class);
        $this->expectExceptionMessage('Missing at least one required scope');

        $client->m2m->authenticateToken(['access_token' => $token, 'required_scopes' => ['read:users', 'write:users']]);
    }

    #[DataProvider('algorithms')]
    public function testM2MCustomScopeAuthorization(string $alg): void
    {
        $client = $this->client(ConsumerClient::class);
        $token = $this->sign($this->claims(), $alg);
        $this->queueJwks();
        $seen = null;
        $allow = function (array $hasScopes, array $requiredScopes) use (&$seen): bool {
            $seen = [$hasScopes, $requiredScopes];
            return true;
        };

        $client->m2m->authenticateToken(['access_token' => $token, 'required_scopes' => ['anything']], $allow);
        $this->assertSame([['read:users'], ['anything']], $seen);

        $this->expectExceptionMessage('Missing at least one required scope');
        $client->m2m->authenticateToken(
            ['access_token' => $token, 'required_scopes' => ['read:users']],
            static fn (array $hasScopes, array $requiredScopes): bool => false
        );
    }

    #[DataProvider('algorithms')]
    public function testM2MRejectsSessionJwt(string $alg): void
    {
        $client = $this->client(ConsumerClient::class);
        $token = $this->sign($this->claims(['https://stytch.com/session' => ['id' => 'session-test-1']]), $alg);
        $this->queueJwks();

        $this->expectException(StytchException::class);
        $this->expectExceptionMessage('JWT is not an M2M token');

        $client->m2m->authenticateToken(['access_token' => $token]);
    }

    #[DataProvider('algorithms')]
    public function testM2MRejectsTokenWithoutScopeClaim(string $alg): void
    {
        $client = $this->client(ConsumerClient::class);
        $claims = $this->claims();
        unset($claims['scope']);
        $token = $this->sign($claims, $alg);
        $this->queueJwks();

        $this->expectException(StytchException::class);
        $this->expectExceptionMessage('JWT missing scope claim');

        $client->m2m->authenticateToken(['access_token' => $token]);
    }

    /** @return iterable<string, array{list<string>, list<string>, bool}> */
    public static function scopeCases(): iterable
    {
        yield 'exact match' => [['read:users'], ['read:users'], true];
        yield 'no resource' => [['admin'], ['admin'], true];
        yield 'wildcard resource' => [['read:*'], ['read:users'], true];
        yield 'wildcard does not match another action' => [['read:*'], ['write:users'], false];
        yield 'wildcard action is literal' => [['*'], ['read:users'], false];
        yield 'action alone does not grant a resource' => [['read'], ['read:users'], false];
        yield 'one of two missing' => [['read:users'], ['read:users', 'read:books'], false];
        yield 'resource with a colon' => [['read:users:1'], ['read:users:1'], true];
        yield 'different resource with a colon' => [['read:users:1'], ['read:users:2'], false];
        yield 'no scopes' => [[], ['read:users'], false];
    }

    #[DataProvider('scopeCases')]
    public function testScopeMatching(array $has, array $required, bool $expected): void
    {
        $this->assertSame($expected, M2MLocal::performAuthorizationCheck($has, $required));
    }

    // Checks that every method shares

    /** @return iterable<string, array{string, string}> */
    public static function methods(): iterable
    {
        foreach (['m2m', 'idp', 'b2b idp'] as $method) {
            foreach (['RS256', 'ML-DSA-44'] as $alg) {
                yield "{$method} ({$alg})" => [$method, $alg];
            }
        }
    }

    #[DataProvider('methods')]
    public function testAcceptsBaseUrlIssuer(string $method, string $alg): void
    {
        $this->queueJwks();

        $response = $this->callMethod($method, $this->sign($this->tokenClaims(['iss' => 'https://test.stytch.com']), $alg));

        $this->assertSame('client-test-1', $response->toArray()['subject'] ?? $response->toArray()['client_id']);
    }

    #[DataProvider('methods')]
    public function testClockTolerance(string $method, string $alg): void
    {
        $token = $this->sign($this->tokenClaims(['nbf' => time() + 60]), $alg);
        $this->queueJwks();
        $this->callMethod($method, $token, ['clock_tolerance_seconds' => 120]);

        $this->queueJwks();
        $this->expectException(StytchException::class);
        $this->expectExceptionMessage('Cannot handle token with nbf prior to');
        $this->callMethod($method, $token);
    }

    #[DataProvider('methods')]
    public function testMaxTokenAge(string $method, string $alg): void
    {
        $token = $this->sign($this->tokenClaims(['iat' => time() - 120]), $alg);
        $this->queueJwks();
        $this->callMethod($method, $token, ['max_token_age_seconds' => 600]);

        $this->queueJwks();
        $this->expectException(StytchException::class);
        $this->expectExceptionMessage('more than 60 seconds ago');
        $this->callMethod($method, $token, ['max_token_age_seconds' => 60]);
    }

    /** @return iterable<string, array{string, string, array, string}> */
    public static function invalidClaims(): iterable
    {
        foreach (self::methods() as $name => [$method, $alg]) {
            yield "{$name} expired" => [$method, $alg, ['exp' => time() - 10], 'Expired token'];
            yield "{$name} wrong audience" => [$method, $alg, ['aud' => ['project-test-other']], 'Invalid audience'];
            yield "{$name} wrong issuer" => [$method, $alg, ['iss' => 'https://example.com'], 'Invalid issuer'];
        }
    }

    #[DataProvider('invalidClaims')]
    public function testRejectsInvalidClaimsWithoutCallingApi(string $method, string $alg, array $claims, string $error): void
    {
        $token = $this->sign($this->tokenClaims($claims), $alg);
        $this->queueJwks();

        try {
            $this->callMethod($method, $token);
            $this->fail('Expected the token to be rejected');
        } catch (StytchException $e) {
            $this->assertStringContainsString($error, $e->getMessage());
        }
        $this->assertCount(1, $this->history);
    }

    #[DataProvider('methods')]
    public function testUnsupportedRuntimeReachesCaller(string $method, string $alg): void
    {
        if ($alg === 'RS256' || self::runtimeSupportsMLDSA()) {
            $this->markTestSkipped('Only applies to ML-DSA-44 on a runtime without ML-DSA');
        }
        $this->queueJwks();

        $this->expectException(MLDSAUnsupportedException::class);

        $this->callMethod($method, self::fixtures()['tokens']['valid_mldsa']['token']);
    }

    // IDP

    #[DataProvider('algorithms')]
    public function testConsumerIntrospect(string $alg): void
    {
        $client = $this->client(ConsumerClient::class);
        $claims = $this->claims(['tier' => 'gold', 'client_id' => 'connected-app-test-1', 'jti' => 'jti-1']);
        $this->queueJwks();
        $request = new IntrospectAccessTokenLocalRequest($this->sign($claims, $alg));

        $response = $client->idp->introspectAccessTokenLocal($request);

        $this->assertSame([
            'subject' => 'client-test-1',
            'scope' => 'read:users',
            'audience' => [self::fixtures()['project_id']],
            'expires_at' => $claims['exp'],
            'issued_at' => $claims['iat'],
            'issuer' => $claims['iss'],
            'not_before' => $claims['nbf'],
            'token_type' => 'access_token',
            'custom_claims' => ['tier' => 'gold'],
        ], $response->toArray());
        $this->assertEquals($response, $client->idp->introspectAccessTokenLocalAsync($request)->wait());
    }

    #[DataProvider('algorithms')]
    public function testB2BIntrospect(string $alg): void
    {
        $client = $this->client(B2BClient::class);
        $claims = $this->claims(self::ORG_CLAIM + ['tier' => 'gold']);
        $this->queueJwks();
        $request = new B2BIntrospectAccessTokenLocalRequest($this->sign($claims, $alg));

        $response = $client->idp->introspectAccessTokenLocal($request);

        $this->assertSame([
            'subject' => 'client-test-1',
            'scope' => 'read:users',
            'audience' => [self::fixtures()['project_id']],
            'expires_at' => $claims['exp'],
            'issued_at' => $claims['iat'],
            'issuer' => $claims['iss'],
            'not_before' => $claims['nbf'],
            'token_type' => 'access_token',
            'organization_id' => 'organization-test-1',
            'organization_slug' => 'test-org',
            'custom_claims' => ['tier' => 'gold'],
        ], $response->toArray());
        $this->assertEquals($response, $client->idp->introspectAccessTokenLocalAsync($request)->wait());
    }

    #[DataProvider('algorithms')]
    public function testB2BIntrospectRejectsTokenWithoutOrganization(string $alg): void
    {
        $token = $this->sign($this->claims(), $alg);
        $this->queueJwks();

        $this->expectException(StytchException::class);
        $this->expectExceptionMessage('JWT missing organization claim');

        $this->callMethod('b2b idp', $token);
    }

    /** @return iterable<string, array{string, string}> */
    public static function idpMethods(): iterable
    {
        foreach (self::methods() as $name => $args) {
            if ($args[0] !== 'm2m') {
                yield $name => $args;
            }
        }
    }

    #[DataProvider('idpMethods')]
    public function testIntrospectRejectsSessionJwt(string $method, string $alg): void
    {
        $token = $this->sign($this->tokenClaims(['https://stytch.com/session' => ['id' => 'session-test-1']]), $alg);
        $this->queueJwks();

        $this->expectException(StytchException::class);
        $this->expectExceptionMessage('JWT is not a Connected Apps access token');

        $this->callMethod($method, $token);
    }

    #[DataProvider('idpMethods')]
    public function testAuthorizationCheckFetchesPolicyOnce(string $method, string $alg): void
    {
        $isB2B = $method === 'b2b idp';
        $client = $this->client($isB2B ? B2BClient::class : ConsumerClient::class);
        $token = $this->sign($this->tokenClaims(), $alg);
        $check = $isB2B ? B2BAuthorizationCheck::fromArray(self::B2B_CHECK) : AuthorizationCheck::fromArray(self::CHECK);
        $request = $isB2B
            ? new B2BIntrospectAccessTokenLocalRequest($token, authorizationCheck: $check)
            : new IntrospectAccessTokenLocalRequest($token, authorizationCheck: $check);
        $this->queueJwks();
        $this->queuePolicy();

        $client->idp->introspectAccessTokenLocal($request);
        $client->idp->introspectAccessTokenLocal($request);

        $prefix = $isB2B ? '/v1/b2b' : '/v1';
        $this->assertSame([
            "{$prefix}/sessions/jwks/" . self::fixtures()['project_id'],
            "{$prefix}/rbac/policy",
        ], $this->requestedPaths());
    }

    #[DataProvider('idpMethods')]
    public function testAuthorizationCheckFails(string $method, string $alg): void
    {
        $token = $this->sign($this->tokenClaims(), $alg);
        $this->queueJwks();
        $this->queuePolicy();

        $this->expectException(StytchException::class);
        $this->expectExceptionMessage('does not have permission to perform the requested action');

        $check = $method === 'b2b idp' ? self::B2B_CHECK : self::CHECK;
        $this->callMethod($method, $token, ['authorization_check' => ['action' => 'delete'] + $check]);
    }

    #[DataProvider('idpMethods')]
    public function testAuthorizationCheckFailsForTokenWithoutScope(string $method, string $alg): void
    {
        $claims = $this->tokenClaims();
        unset($claims['scope']);
        $token = $this->sign($claims, $alg);
        $this->queueJwks();
        $this->queuePolicy();

        $this->expectException(StytchException::class);
        $this->expectExceptionMessage('does not have permission to perform the requested action');

        $check = $method === 'b2b idp' ? self::B2B_CHECK : self::CHECK;
        $this->callMethod($method, $token, ['authorization_check' => $check]);
    }

    /** @return iterable<string, array{string, array}> */
    public static function mismatchedOrganizations(): iterable
    {
        foreach (['RS256', 'ML-DSA-44'] as $alg) {
            yield "different organization ({$alg})" => [$alg, ['organization_id' => 'organization-test-2'] + self::CHECK];
            yield "no organization ({$alg})" => [$alg, self::CHECK];
        }
    }

    #[DataProvider('mismatchedOrganizations')]
    public function testB2BAuthorizationCheckNeedsMatchingOrganization(string $alg, array $check): void
    {
        $token = $this->sign($this->tokenClaims(), $alg);
        $this->queueJwks();

        $this->expectException(StytchException::class);
        $this->expectExceptionMessage('Organization ID does not match');

        $this->callMethod('b2b idp', $token, ['authorization_check' => $check]);
    }

    private function tokenClaims(array $overrides = []): array
    {
        return $this->claims($overrides + self::ORG_CLAIM);
    }

    private function callMethod(string $method, string $token, array $options = []): object
    {
        $client = $this->client($method === 'b2b idp' ? B2BClient::class : ConsumerClient::class);
        $request = ['access_token' => $token] + $options;

        return $method === 'm2m'
            ? $client->m2m->authenticateToken($request)
            : $client->idp->introspectAccessTokenLocal($request);
    }

    private function queuePolicy(): void
    {
        $this->mock->append(new Response(200, [], json_encode([
            'status_code' => 200,
            'request_id' => 'request-id-test',
            'policy' => self::POLICY,
        ])));
    }
}
