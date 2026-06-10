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
use Seedbase\Cli\SeedbaseCli;

class SeedbaseCliTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $history = [];

    /** @var resource */
    private $out;
    /** @var resource */
    private $err;

    protected function setUp(): void
    {
        $this->history = [];
        $this->out = fopen('php://memory', 'rw+');
        $this->err = fopen('php://memory', 'rw+');
        putenv('SEEDBASE_TOKEN');
        putenv('SEEDBASE_API_URL');
        // Verhindert, dass Tests die echte ~/.seedbase/config.json des Users lesen.
        putenv('SEEDBASE_CONFIG_PATH=/nonexistent/seedbase-test/config.json');
    }

    protected function tearDown(): void
    {
        putenv('SEEDBASE_TOKEN');
        putenv('SEEDBASE_API_URL');
        putenv('SEEDBASE_CONFIG_PATH');
    }

    /**
     * @param Response[] $responses
     */
    private function http(array $responses): Client
    {
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($this->history));
        return new Client(['handler' => $stack, 'http_errors' => false]);
    }

    private function jsonResponse(array $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    /**
     * @param list<string> $argv  (ohne das Programm-Element, wird vorne ergänzt)
     * @param Response[] $responses
     */
    private function runCli(array $argv, array $responses = [], array $deps = []): int
    {
        $cli = new SeedbaseCli(array_merge([
            'stdout' => $this->out,
            'stderr' => $this->err,
            'http_client' => $this->http($responses),
            'auto_open_browser' => false,
            'poll_interval' => 0,
            'client' => null,
        ], $deps));
        return $cli->dispatch(array_merge(['seedbase'], $argv));
    }

    private function stdout(): string
    {
        rewind($this->out);
        return stream_get_contents($this->out);
    }

    private function stderr(): string
    {
        rewind($this->err);
        return stream_get_contents($this->err);
    }

    private function lastRequest(): Request
    {
        $entry = end($this->history);
        return $entry['request'];
    }

    // ── Hilfe / Version / Routing ────────────────────────────────────

    public function testNoArgsPrintsHelp(): void
    {
        $code = $this->runCli([]);
        self::assertSame(0, $code);
        self::assertStringContainsString('Usage:', $this->stdout());
        self::assertStringContainsString('login', $this->stdout());
    }

    public function testVersionFlag(): void
    {
        $code = $this->runCli(['--version']);
        self::assertSame(0, $code);
        self::assertStringContainsString('seedbase ' . SeedbaseCli::VERSION, $this->stdout());
    }

    public function testUnknownCommandReturnsExitTwo(): void
    {
        $code = $this->runCli(['frobnicate']);
        self::assertSame(2, $code);
        self::assertStringContainsString("unknown command 'frobnicate'", $this->stderr());
    }

    public function testUnknownOptionIsAnError(): void
    {
        putenv('SEEDBASE_TOKEN=dr_sk_test');
        $code = $this->runCli(['projects', '--bogus']);
        self::assertSame(1, $code);
        self::assertStringContainsString('Unknown option --bogus', $this->stderr());
    }

    // ── projects ─────────────────────────────────────────────────────

    public function testProjectsRequiresLogin(): void
    {
        $code = $this->runCli(['projects']);
        self::assertSame(1, $code);
        self::assertStringContainsString('Not logged in', $this->stderr());
    }

    public function testProjectsListsRows(): void
    {
        putenv('SEEDBASE_TOKEN=dr_sk_test');
        $code = $this->runCli(['projects'], [
            $this->jsonResponse(['results' => [
                ['id' => 'p1', 'name' => 'Shop', 'source_type' => 'schema'],
            ], 'next' => null]),
        ]);
        self::assertSame(0, $code);
        self::assertStringContainsString('p1', $this->stdout());
        self::assertStringContainsString('Shop', $this->stdout());
        self::assertStringContainsString('1 project', $this->stdout());
        self::assertSame('Bearer dr_sk_test', $this->lastRequest()->getHeaderLine('Authorization'));
    }

    public function testProjectsJson(): void
    {
        putenv('SEEDBASE_TOKEN=dr_sk_test');
        $code = $this->runCli(['projects', '--json'], [
            $this->jsonResponse(['results' => [['id' => 'p1', 'name' => 'Shop']], 'next' => null]),
        ]);
        self::assertSame(0, $code);
        $decoded = json_decode(trim($this->stdout()), true);
        self::assertSame('p1', $decoded[0]['id']);
    }

    // ── generate ─────────────────────────────────────────────────────

    public function testGenerateWithoutWaitSendsPayload(): void
    {
        putenv('SEEDBASE_TOKEN=dr_sk_test');
        $code = $this->runCli(['generate', 'p1', '--seed', '42', '--rows', '10'], [
            $this->jsonResponse(['generation_id' => 'g1', 'status' => 'pending']),
        ]);
        self::assertSame(0, $code);
        self::assertStringContainsString('Started generation g1', $this->stdout());

        $req = $this->history[0]['request'];
        self::assertSame('POST', $req->getMethod());
        self::assertStringContainsString('/datasets/p1/generate/', (string) $req->getUri());
        $body = json_decode((string) $req->getBody(), true);
        self::assertSame(42, $body['seed']);
        self::assertSame(10, $body['rows_per_table']);
    }

    public function testGenerateWaitPollsUntilCompleted(): void
    {
        putenv('SEEDBASE_TOKEN=dr_sk_test');
        $code = $this->runCli(['generate', 'p1', '--wait'], [
            $this->jsonResponse(['generation_id' => 'g1']),
            $this->jsonResponse(['id' => 'g1', 'status' => 'running']),
            $this->jsonResponse(['id' => 'g1', 'status' => 'completed', 'total_rows' => 1234]),
        ]);
        self::assertSame(0, $code);
        self::assertStringContainsString('Generated 1,234 rows', $this->stdout());
        self::assertCount(3, $this->history);
    }

    public function testGenerateRequiresProjectId(): void
    {
        putenv('SEEDBASE_TOKEN=dr_sk_test');
        $code = $this->runCli(['generate']);
        self::assertSame(1, $code);
        self::assertStringContainsString('requires a project id', $this->stderr());
    }

    // ── pull ─────────────────────────────────────────────────────────

    public function testPullToStdout(): void
    {
        putenv('SEEDBASE_TOKEN=dr_sk_test');
        $sql = "INSERT INTO users VALUES (1, 'a');";
        $code = $this->runCli(['pull', 'p1', '--generation', 'g1'], [
            new Response(200, [], $sql),
        ]);
        self::assertSame(0, $code);
        self::assertSame($sql, $this->stdout());
        self::assertStringContainsString('/generations/g1/download/', (string) $this->lastRequest()->getUri());
        self::assertStringContainsString('export_format=sql', (string) $this->lastRequest()->getUri());
    }

    public function testPullToFileWritesAtomically(): void
    {
        putenv('SEEDBASE_TOKEN=dr_sk_test');
        $sql = "CREATE TABLE t (id int);";
        $path = sys_get_temp_dir() . '/seedbase_cli_' . uniqid() . '.sql';
        try {
            $code = $this->runCli(['pull', 'p1', '--generation', 'g1', '--to-file', $path], [
                new Response(200, [], $sql),
            ]);
            self::assertSame(0, $code);
            self::assertFileExists($path);
            self::assertSame($sql, file_get_contents($path));
            self::assertFileDoesNotExist($path . '.part');
            self::assertStringContainsString("Wrote generation g1 to $path", $this->stdout());
        } finally {
            @unlink($path);
            @unlink($path . '.part');
        }
    }

    public function testPullResolvesNewestCompletedGeneration(): void
    {
        putenv('SEEDBASE_TOKEN=dr_sk_test');
        $sql = "SELECT 1;";
        $code = $this->runCli(['pull', 'p1'], [
            $this->jsonResponse(['results' => [
                ['id' => 'g-old', 'status' => 'completed', 'result_file' => 'x.sql'],
            ], 'next' => null]),
            new Response(200, [], $sql),
        ]);
        self::assertSame(0, $code);
        self::assertSame($sql, $this->stdout());
        self::assertStringContainsString('/generations/g-old/download/', (string) $this->lastRequest()->getUri());
    }

    // ── config ───────────────────────────────────────────────────────

    public function testConfigMasksToken(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'sbcfg');
        file_put_contents($tmp, json_encode(['token' => 'dr_sk_supersecretvalue']));
        putenv('SEEDBASE_CONFIG_PATH=' . $tmp);
        try {
            $code = $this->runCli(['config']);
            self::assertSame(0, $code);
            $out = $this->stdout();
            self::assertStringContainsString('Token:  set', $out);
            self::assertStringNotContainsString('supersecret', $out);
            self::assertStringContainsString('*', $out);
            self::assertStringContainsString('https://seedba.se/api/v1', $out);
        } finally {
            unlink($tmp);
        }
    }

    public function testConfigReportsNoToken(): void
    {
        putenv('SEEDBASE_CONFIG_PATH=/nonexistent/seedbase/config.json');
        $code = $this->runCli(['config']);
        self::assertSame(0, $code);
        self::assertStringContainsString('Token:  not set', $this->stdout());
    }

    // ── login ────────────────────────────────────────────────────────

    public function testLoginFlowSavesToken(): void
    {
        $tmp = sys_get_temp_dir() . '/seedbase_login_' . uniqid() . '.json';
        putenv('SEEDBASE_CONFIG_PATH=' . $tmp);
        try {
            $code = $this->runCli(['login'], [
                $this->jsonResponse([
                    'code' => 'ABC123',
                    'browser_url' => 'https://seedba.se/cli/auth?code=ABC123',
                    'poll_url' => 'https://seedba.se/api/v1/cli/auth/poll/sess1/',
                ]),
                $this->jsonResponse(['status' => 'pending']),
                $this->jsonResponse(['status' => 'authorized', 'token' => 'dr_sk_brandnew']),
            ]);
            self::assertSame(0, $code);
            self::assertStringContainsString('Authorized.', $this->stdout());
            self::assertFileExists($tmp);
            $saved = json_decode((string) file_get_contents($tmp), true);
            self::assertSame('dr_sk_brandnew', $saved['token']);
            // Poll-Pfad relativ aufgelöst (ohne /api/v1-Präfix doppelt).
            self::assertStringContainsString('/cli/auth/poll/sess1/', (string) $this->lastRequest()->getUri());

            $perms = substr(sprintf('%o', fileperms($tmp)), -4);
            self::assertSame('0600', $perms);
        } finally {
            @unlink($tmp);
        }
    }

    public function testLoginExpiredRaises(): void
    {
        $tmp = sys_get_temp_dir() . '/seedbase_login_' . uniqid() . '.json';
        putenv('SEEDBASE_CONFIG_PATH=' . $tmp);
        try {
            $code = $this->runCli(['login'], [
                $this->jsonResponse([
                    'code' => 'ABC123',
                    'browser_url' => 'https://seedba.se/cli/auth?code=ABC123',
                    'poll_url' => 'https://seedba.se/api/v1/cli/auth/poll/sess1/',
                ]),
                $this->jsonResponse(['status' => 'expired']),
            ]);
            self::assertSame(1, $code);
            self::assertStringContainsString('expired', $this->stderr());
            self::assertFileDoesNotExist($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    // ── Fehlerausgabe ────────────────────────────────────────────────

    public function testDrfFieldErrorsAreReadable(): void
    {
        putenv('SEEDBASE_TOKEN=dr_sk_test');
        $code = $this->runCli(['generate', 'p1', '--seed', '5'], [
            $this->jsonResponse(['seed' => ['This field must be an integer.']], 400),
        ]);
        self::assertSame(1, $code);
        self::assertStringContainsString('400', $this->stderr());
        self::assertStringContainsString('This field must be an integer.', $this->stderr());
    }
}
