<?php

declare(strict_types=1);

namespace Seedbase\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Seedbase\SeedbaseClient;
use Seedbase\SeedbaseException;

class SeedbaseClientTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $history = [];

    /**
     * @param Response[] $responses
     */
    private function makeClient(array $responses, array $options = []): SeedbaseClient
    {
        $this->history = [];
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($this->history));
        $http = new Client(['handler' => $stack, 'http_errors' => false]);

        return new SeedbaseClient(array_merge([
            'token' => 'dr_sk_test',
            'http_client' => $http,
        ], $options));
    }

    private function lastRequest(): Request
    {
        $entry = end($this->history);
        return $entry['request'];
    }

    private function jsonResponse(array $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    public function testResolvesTokenFromConstructor(): void
    {
        $client = $this->makeClient([$this->jsonResponse(['results' => []])]);
        $client->listProjects();
        self::assertSame('Bearer dr_sk_test', $this->lastRequest()->getHeaderLine('Authorization'));
    }

    public function testResolvesTokenFromEnv(): void
    {
        putenv('SEEDBASE_TOKEN=envtoken123');
        try {
            $mock = new MockHandler([$this->jsonResponse(['results' => []])]);
            $stack = HandlerStack::create($mock);
            $stack->push(Middleware::history($this->history));
            $http = new Client(['handler' => $stack, 'http_errors' => false]);
            $client = new SeedbaseClient(['http_client' => $http, 'config_path' => '/nonexistent']);
            $client->listProjects();
            $entry = end($this->history);
            self::assertSame('Token envtoken123', $entry['request']->getHeaderLine('Authorization'));
        } finally {
            putenv('SEEDBASE_TOKEN');
        }
    }

    public function testResolvesTokenFromConfigFile(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'sb');
        file_put_contents($tmp, json_encode(['token' => 'cfgtoken']));
        try {
            $mock = new MockHandler([$this->jsonResponse(['results' => []])]);
            $stack = HandlerStack::create($mock);
            $stack->push(Middleware::history($this->history));
            $http = new Client(['handler' => $stack, 'http_errors' => false]);
            $client = new SeedbaseClient(['http_client' => $http, 'config_path' => $tmp]);
            $client->listProjects();
            $entry = end($this->history);
            self::assertSame('Token cfgtoken', $entry['request']->getHeaderLine('Authorization'));
        } finally {
            unlink($tmp);
        }
    }

    public function testThrowsWhenNoToken(): void
    {
        putenv('SEEDBASE_TOKEN');
        $this->expectException(SeedbaseException::class);
        $this->expectExceptionMessage('No token provided');
        new SeedbaseClient(['config_path' => '/nonexistent/config.json']);
    }

    public function testBearerHeaderForSecretKey(): void
    {
        $client = $this->makeClient([$this->jsonResponse([])], ['token' => 'dr_sk_abc']);
        $client->getProject('p1');
        self::assertSame('Bearer dr_sk_abc', $this->lastRequest()->getHeaderLine('Authorization'));
    }

    public function testTokenHeaderForLegacyToken(): void
    {
        $client = $this->makeClient([$this->jsonResponse([])], ['token' => 'legacytok']);
        $client->getProject('p1');
        self::assertSame('Token legacytok', $this->lastRequest()->getHeaderLine('Authorization'));
    }

    public function testHttpsEnforcedForRemoteHost(): void
    {
        $this->expectException(SeedbaseException::class);
        $this->expectExceptionMessage('Insecure API URL');
        new SeedbaseClient(['token' => 'dr_sk_x', 'api_url' => 'http://example.com/api/v1']);
    }

    public function testHttpAllowedForLocalhost(): void
    {
        $client = $this->makeClient(
            [$this->jsonResponse(['results' => []])],
            ['api_url' => 'http://localhost:8000/api/v1']
        );
        $client->listProjects();
        self::assertSame('localhost', $this->lastRequest()->getUri()->getHost());
    }

    public function testPaginationFollowsNext(): void
    {
        $page1 = $this->jsonResponse([
            'results' => [['id' => 'a'], ['id' => 'b']],
            'next' => 'https://seedba.se/api/v1/datasets/?page=2',
        ]);
        $page2 = $this->jsonResponse([
            'results' => [['id' => 'c']],
            'next' => null,
        ]);
        $client = $this->makeClient([$page1, $page2]);
        $rows = $client->listProjects();
        self::assertCount(3, $rows);
        self::assertSame(['a', 'b', 'c'], array_column($rows, 'id'));
        self::assertCount(2, $this->history);
        self::assertStringContainsString('page=2', (string) $this->history[1]['request']->getUri());
    }

    public function testErrorParsingUsesDetail(): void
    {
        $client = $this->makeClient([$this->jsonResponse(['detail' => 'Not found.'], 404)]);
        try {
            $client->getProject('missing');
            self::fail('expected exception');
        } catch (SeedbaseException $e) {
            self::assertSame('Not found.', $e->getMessage());
            self::assertSame(404, $e->getStatusCode());
        }
    }

    public function testErrorParsingIncludesDrfFieldErrors(): void
    {
        $client = $this->makeClient([
            $this->jsonResponse(['seed' => ['This field must be an integer.']], 400),
        ]);
        try {
            $client->generate('p1', ['seed' => 1]);
            self::fail('expected exception');
        } catch (SeedbaseException $e) {
            self::assertStringContainsString('400', $e->getMessage());
            self::assertStringContainsString('This field must be an integer.', $e->getMessage());
        }
    }

    public function testGenerateWithoutWaitReturnsCreate(): void
    {
        $client = $this->makeClient([
            $this->jsonResponse(['generation_id' => 'g1', 'status' => 'pending']),
        ]);
        $result = $client->generate('p1', ['seed' => 42]);
        self::assertSame('g1', $result['generation_id']);
        self::assertSame('POST', $this->history[0]['request']->getMethod());
        $body = json_decode((string) $this->history[0]['request']->getBody(), true);
        self::assertSame(42, $body['seed']);
    }

    public function testGenerateWaitPollsUntilCompleted(): void
    {
        $client = $this->makeClient([
            $this->jsonResponse(['generation_id' => 'g1']),
            $this->jsonResponse(['id' => 'g1', 'status' => 'running']),
            $this->jsonResponse(['id' => 'g1', 'status' => 'completed']),
        ]);
        $result = $client->generate('p1', ['wait' => true, 'poll_interval' => 0.0]);
        self::assertSame('completed', $result['status']);
        self::assertCount(3, $this->history);
    }

    public function testGenerateWaitRaisesOnFailedStatus(): void
    {
        $client = $this->makeClient([
            $this->jsonResponse(['generation_id' => 'g1']),
            $this->jsonResponse(['id' => 'g1', 'status' => 'failed']),
        ]);
        $this->expectException(SeedbaseException::class);
        $this->expectExceptionMessage('Generation failed');
        $client->generate('p1', ['wait' => true, 'poll_interval' => 0.0]);
    }

    public function testDownloadReturnsRawBody(): void
    {
        $sql = "INSERT INTO users VALUES (1, 'a');";
        $client = $this->makeClient([new Response(200, [], $sql)]);
        $body = $client->download('g1', 'sql');
        self::assertSame($sql, $body);
        self::assertStringContainsString('export_format=sql', (string) $this->lastRequest()->getUri());
    }

    public function testExportConfigUnwrapsEngineConfig(): void
    {
        $client = $this->makeClient([
            $this->jsonResponse(['engine_config' => ['tables' => ['users']]]),
        ]);
        $config = $client->exportConfig('p1');
        self::assertSame(['tables' => ['users']], $config);
    }

    public function testImportConfigWrapsPayload(): void
    {
        $client = $this->makeClient([
            $this->jsonResponse(['engine_config' => ['ok' => true]]),
        ]);
        $result = $client->importConfig('p1', ['ok' => true]);
        self::assertSame(['ok' => true], $result);
        $body = json_decode((string) $this->lastRequest()->getBody(), true);
        self::assertSame(['engine_config' => ['ok' => true]], $body);
    }

    public function testListGenerationsEncodesProjectFilter(): void
    {
        $client = $this->makeClient([$this->jsonResponse(['results' => []])]);
        $client->listGenerations('proj 1');
        self::assertStringContainsString('dataset=proj%201', (string) $this->lastRequest()->getUri());
    }

    public function testNonJsonResponseRaises(): void
    {
        $client = $this->makeClient([new Response(200, [], '<html>oops</html>')]);
        $this->expectException(SeedbaseException::class);
        $this->expectExceptionMessage('non-JSON');
        $client->getProject('p1');
    }
}
