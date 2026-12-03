<?php

namespace Stytch\Tests\Unit\Core;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Stytch\Consumer\Api\Users;
use Stytch\Core\Client;

class PathValidationTest extends TestCase
{
    private Client $client;
    private MockHandler $mockHandler;
    private array $history = [];

    protected function setUp(): void
    {
        $this->mockHandler = new MockHandler();
        $handlerStack = HandlerStack::create($this->mockHandler);
        $handlerStack->push(Middleware::history($this->history));

        $this->client = new Client('project-test-12345', 'secret-test-67890');
        $reflection = new \ReflectionClass($this->client);
        $property = $reflection->getProperty('httpClient');
        $property->setAccessible(true);
        $property->setValue($this->client, new GuzzleClient(['handler' => $handlerStack]));
    }

    public static function malformedPaths(): array
    {
        $cases = [
            '../x', '..', '.', 'a/../b', './x', '%2e%2e/x', '%2E', 'a%2Fb', 'a?b=1', 'a#b', 'a\\b', 'a%5Cb',
            '%252e%252e/x', '%25252e%25252e/x', '%25%32%65%25%32%65/x', 'a%252Fb', '%2525252525252e',
        ];
        return array_combine($cases, array_map(fn ($c) => [$c], $cases));
    }

    #[DataProvider('malformedPaths')]
    public function testRejectsMalformedPaths(string $bad): void
    {
        $calls = [
            fn () => $this->client->get("/v1/b2b/organizations/{$bad}"),
            fn () => $this->client->post("/v1/b2b/organizations/{$bad}/members"),
            fn () => $this->client->put("/v1/b2b/organizations/{$bad}"),
            fn () => $this->client->delete("/v1/b2b/organizations/{$bad}"),
            fn () => $this->client->getAsync("/v1/b2b/organizations/{$bad}"),
            fn () => $this->client->postAsync("/v1/b2b/organizations/{$bad}/members"),
            fn () => $this->client->putAsync("/v1/b2b/organizations/{$bad}"),
            fn () => $this->client->deleteAsync("/v1/b2b/organizations/{$bad}"),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                $this->fail("Expected InvalidArgumentException for {$bad}");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('Invalid request path', $e->getMessage());
            }
        }
        $this->assertCount(0, $this->history);
    }

    public static function malformedIds(): array
    {
        $cases = ['..', '.', '../b2b/organizations/x', '%2e%2e', '%252e%252e', 'a/b', 'a?b', 'a#b', 'a\\b'];
        return array_combine($cases, array_map(fn ($c) => [$c], $cases));
    }

    #[DataProvider('malformedIds')]
    public function testEndpointMethodsRejectMalformedIds(string $id): void
    {
        $users = new Users($this->client);
        $calls = [
            fn () => $users->get(['user_id' => $id]),
            fn () => $users->delete(['user_id' => $id]),
            fn () => $users->getAsync(['user_id' => $id]),
            fn () => $users->deleteAsync(['user_id' => $id]),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                $this->fail("Expected InvalidArgumentException for {$id}");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('Invalid request path', $e->getMessage());
            }
        }
        $this->assertCount(0, $this->history);
    }

    public function testAllowsNormalPaths(): void
    {
        $paths = [
            '/v1/users/user-test-123',
            '/v1/b2b/organizations/organization-test-1/members/member-test-2',
            '/v1/users/a%20b/x.y',
            '/v1/users/a.b',
        ];
        foreach ($paths as $path) {
            $this->mockHandler->append(new Response(200, [], '{}'));
            $this->client->delete($path);
        }
        $this->mockHandler->append(new Response(200, [], '{}'));
        $this->client->get('/v1/users/{user_id}', ['user_id' => 'user+test@example.com', 'q' => '../b']);

        $this->assertCount(5, $this->history);
        $this->assertSame('/v1/users/a.b', $this->history[3]['request']->getUri()->getPath());
        $this->assertSame('/v1/users/user%2Btest%40example.com', $this->history[4]['request']->getUri()->getPath());
        $this->assertSame('q=..%2Fb', $this->history[4]['request']->getUri()->getQuery());
    }

    public function testEndpointMethodSendsNormalId(): void
    {
        $this->mockHandler->append(new Response(200, [], json_encode(['status_code' => 200, 'request_id' => 'r', 'user_id' => 'user-test-123'])));
        (new Users($this->client))->delete(['user_id' => 'user-test-123']);

        $this->assertCount(1, $this->history);
        $this->assertSame('/v1/users/user-test-123', $this->history[0]['request']->getUri()->getPath());
    }
}
