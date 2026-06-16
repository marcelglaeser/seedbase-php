<?php

declare(strict_types=1);

namespace Seedbase\Cli;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Seedbase\SeedbaseClient;
use Seedbase\SeedbaseException;

/**
 * Eigenständiges Kommandozeilen-Tool, das die Python-CLI (src/seedbase/cli.py)
 * spiegelt. Die Logik liegt bewusst in dieser testbaren Klasse; das Binary
 * (bin/seedbase) ruft nur SeedbaseCli::run($argv) auf.
 */
class SeedbaseCli
{
    public const VERSION = '0.1.0';
    public const API_URL = 'https://seedba.se/api/v1';

    private const LOGIN_POLL_ATTEMPTS = 150;
    private const LOGIN_POLL_INTERVAL = 2;

    /** @var resource */
    private $stdout;
    /** @var resource */
    private $stderr;

    /** Tokenloser HTTP-Client für den Login-Flow (initiate/poll). */
    private ?ClientInterface $http;

    /** Optional injizierter Client für authentifizierte Befehle (Tests). */
    private ?SeedbaseClient $injectedClient;

    /** Wenn gesetzt, wird statt webbrowser.open() nichts ausgeführt (Tests/--no-open). */
    private bool $autoOpenBrowser;

    /** Sekunden, die zwischen Login-Polls gewartet wird (in Tests 0). */
    private int $pollInterval;

    /**
     * @param array{
     *     stdout?: resource,
     *     stderr?: resource,
     *     http_client?: ClientInterface|null,
     *     client?: SeedbaseClient|null,
     *     auto_open_browser?: bool,
     *     poll_interval?: int
     * } $deps
     */
    public function __construct(array $deps = [])
    {
        $this->stdout = $deps['stdout'] ?? STDOUT;
        $this->stderr = $deps['stderr'] ?? STDERR;
        $this->http = $deps['http_client'] ?? null;
        $this->injectedClient = $deps['client'] ?? null;
        $this->autoOpenBrowser = $deps['auto_open_browser'] ?? true;
        $this->pollInterval = $deps['poll_interval'] ?? self::LOGIN_POLL_INTERVAL;
    }

    /**
     * Einstiegspunkt für das Binary.
     *
     * @param list<string> $argv
     */
    public static function run(array $argv, array $deps = []): int
    {
        return (new self($deps))->dispatch($argv);
    }

    /**
     * @param list<string> $argv
     */
    public function dispatch(array $argv): int
    {
        $args = array_slice($argv, 1);

        // Globale Flags vor dem Befehl.
        if ($args === [] || in_array($args[0], ['-h', '--help', 'help'], true)) {
            $this->printHelp();
            return 0;
        }
        if (in_array($args[0], ['--version', '-V'], true)) {
            $this->out('seedbase ' . self::VERSION);
            return 0;
        }

        $command = array_shift($args);

        try {
            return match ($command) {
                'login' => $this->cmdLogin($args),
                'projects' => $this->cmdProjects($args),
                'generate' => $this->cmdGenerate($args),
                'generations' => $this->cmdGenerations($args),
                'pull' => $this->cmdPull($args),
                'config' => $this->cmdConfig($args),
                default => $this->unknownCommand($command),
            };
        } catch (SeedbaseException $exc) {
            $this->err('error: ' . $exc->getMessage());
            return 1;
        } catch (GuzzleException $exc) {
            $this->err('error: Network error: ' . $exc->getMessage());
            return 1;
        }
    }

    private function unknownCommand(string $command): int
    {
        $this->err("error: unknown command '$command'");
        $this->err("Run 'seedbase --help' for usage.");
        return 2;
    }

    // ── Befehle ───────────────────────────────────────────────────────

    /**
     * Browser-Device-Flow analog zu cli.py:_cmd_login:
     * POST /cli/auth/initiate/ → browser_url anzeigen + öffnen →
     * poll_url pollen bis "authorized" (Token speichern) oder "expired".
     *
     * @param list<string> $args
     */
    private function cmdLogin(array $args): int
    {
        $flags = $this->parseFlags($args, ['no-open']);
        $apiUrl = $this->resolveApiUrl();

        $data = $this->apiRequestRaw('POST', $apiUrl, '/cli/auth/initiate/', ['client' => 'php']);
        $code = $data['code'] ?? null;
        $browserUrl = $data['browser_url'] ?? null;
        $pollUrl = $data['poll_url'] ?? null;
        if (!$code || !$pollUrl) {
            throw new SeedbaseException('Unexpected login response from server');
        }

        $this->out("Seedbase CLI\n");
        $this->out("Open this URL to authenticate:\n" . $browserUrl . "\n");

        if ($browserUrl && empty($flags['no-open']) && $this->autoOpenBrowser) {
            $this->openBrowser((string) $browserUrl);
        }

        $this->out('Waiting for authorization ...');

        $pollPath = $this->relativePollPath((string) $pollUrl, $apiUrl);

        for ($i = 0; $i < self::LOGIN_POLL_ATTEMPTS; $i++) {
            if ($this->pollInterval > 0) {
                sleep($this->pollInterval);
            }
            $poll = $this->apiRequestRaw('GET', $apiUrl, $pollPath, null, [404, 410]);
            $status = (string) ($poll['status'] ?? '');
            if ($status === 'authorized') {
                $token = $poll['token'] ?? null;
                if (!$token) {
                    throw new SeedbaseException('Authorization finished but token missing');
                }
                $path = $this->saveToken((string) $token);
                $this->out('Authorized.');
                $this->out("Token saved to $path");
                return 0;
            }
            if ($status === 'expired') {
                throw new SeedbaseException('Authorization code expired');
            }
        }

        throw new SeedbaseException('Authorization timed out');
    }

    /**
     * @param list<string> $args
     */
    private function cmdProjects(array $args): int
    {
        [, $flags] = $this->splitArgs($args, [], ['json']);
        $client = $this->makeClient();
        $rows = $client->listProjects();

        if (!empty($flags['json'])) {
            $this->out($this->jsonPretty($rows));
            return 0;
        }
        if ($rows === []) {
            $this->out('No projects found. Create one at https://seedba.se');
            return 0;
        }

        $this->out(sprintf('%-36s  %-28s  %s', 'ID', 'Name', 'Source'));
        $this->out(str_repeat('-', 84));
        foreach ($rows as $row) {
            $this->out(sprintf(
                '%-36s  %-28s  %s',
                mb_substr((string) ($row['id'] ?? ''), 0, 36),
                mb_substr((string) ($row['name'] ?? ''), 0, 28),
                (string) ($row['source_type'] ?? '')
            ));
        }
        $count = count($rows);
        $this->out("\n$count project" . ($count !== 1 ? 's' : ''));
        return 0;
    }

    /**
     * @param list<string> $args
     */
    private function cmdGenerate(array $args): int
    {
        [$positional, $options] = $this->splitArgs($args, ['seed', 'rows', 'format'], ['wait']);
        $projectId = $positional[0] ?? null;
        if (!$projectId) {
            throw new SeedbaseException("generate requires a project id: seedbase generate <project-id>");
        }

        $genOptions = [];
        if (isset($options['seed'])) {
            $genOptions['seed'] = (int) $options['seed'];
        }
        if (isset($options['rows'])) {
            $genOptions['rows'] = (int) $options['rows'];
        }
        if (isset($options['format'])) {
            $genOptions['format'] = (string) $options['format'];
        }
        if (!empty($options['wait'])) {
            $genOptions['wait'] = true;
        }

        $client = $this->makeClient();
        $this->out('Generating ...');
        $result = $client->generate((string) $projectId, $genOptions);

        if (!empty($genOptions['wait'])) {
            $total = (int) ($result['total_rows'] ?? 0);
            $id = (string) ($result['id'] ?? '');
            $this->out(sprintf('Generated %s rows. (ID %s)', number_format($total), mb_substr($id, 0, 8)));
        } else {
            $id = (string) ($result['generation_id'] ?? '');
            $this->out("Started generation $id");
        }
        return 0;
    }

    /**
     * @param list<string> $args
     */
    private function cmdGenerations(array $args): int
    {
        [$positional, $options] = $this->splitArgs($args, [], ['json']);
        $projectId = $positional[0] ?? null;
        if (!$projectId) {
            throw new SeedbaseException('generations requires a project id: seedbase generations <project-id>');
        }

        $client = $this->makeClient();
        $rows = $client->listGenerations((string) $projectId);

        if (!empty($options['json'])) {
            $this->out($this->jsonPretty($rows));
            return 0;
        }
        if ($rows === []) {
            $this->out('No generated datasets yet. Generate one at https://seedba.se');
            return 0;
        }

        $this->out(sprintf('%-36s  %-20s  %-10s  %8s  %-11s', 'ID', 'Name', 'Status', 'Rows', 'Format'));
        $this->out(str_repeat('-', 96));
        foreach ($rows as $g) {
            $total = $g['total_rows'] ?? null;
            $totalLabel = is_int($total) ? number_format($total) : '-';
            $this->out(sprintf(
                '%-36s  %-20s  %-10s  %8s  %-11s',
                mb_substr((string) ($g['id'] ?? ''), 0, 36),
                mb_substr((string) ($g['name'] ?? ''), 0, 20),
                mb_substr((string) ($g['status'] ?? ''), 0, 10),
                $totalLabel,
                mb_substr((string) ($g['export_format'] ?? ''), 0, 11)
            ));
        }
        $count = count($rows);
        $this->out("\n$count dataset" . ($count !== 1 ? 's' : ''));
        return 0;
    }

    /**
     * @param list<string> $args
     */
    private function cmdPull(array $args): int
    {
        [$positional, $options] = $this->splitArgs($args, ['generation', 'format', 'to-file'], []);
        $projectId = $positional[0] ?? null;
        if (!$projectId) {
            throw new SeedbaseException('pull requires a project id: seedbase pull <project-id> [--to-file out.sql]');
        }

        $client = $this->makeClient();
        $generationId = $options['generation'] ?? null;
        if (!$generationId) {
            $generationId = $this->newestCompletedGeneration($client, (string) $projectId);
        }

        $format = $options['format'] ?? 'sql';
        $body = $client->download((string) $generationId, (string) $format);

        if (isset($options['to-file'])) {
            $path = (string) $options['to-file'];
            $this->writeFileAtomic($path, $body);
            $this->out("Wrote generation $generationId to $path");
            return 0;
        }

        $this->raw($body);
        return 0;
    }

    /**
     * @param list<string> $args
     */
    private function cmdConfig(array $args): int
    {
        $apiUrl = $this->resolveApiUrl();
        $token = $this->resolveToken();
        $this->out('API:    ' . $apiUrl);
        if ($token) {
            $this->out('Token:  set (' . $this->maskToken($token) . ')');
        } else {
            $this->out("Token:  not set  (run 'seedbase login')");
        }
        $this->out('Config: ' . $this->configPath());
        return 0;
    }

    // ── Login-Helfer ──────────────────────────────────────────────────

    private function newestCompletedGeneration(SeedbaseClient $client, string $projectId): string
    {
        $rows = $client->listGenerations($projectId);
        foreach ($rows as $g) {
            if (($g['status'] ?? null) === 'completed' && !empty($g['result_file'])) {
                return (string) ($g['id'] ?? '');
            }
        }
        throw new SeedbaseException('No completed dataset found. Generate one at https://seedba.se first.');
    }

    private function relativePollPath(string $pollUrl, string $apiUrl): string
    {
        $pollPath = $pollUrl;
        if (str_starts_with($pollPath, $apiUrl)) {
            $pollPath = substr($pollPath, strlen($apiUrl));
        }
        if (str_starts_with($pollPath, '/api/v1/')) {
            $pollPath = substr($pollPath, strlen('/api/v1'));
        }
        return $pollPath;
    }

    private function openBrowser(string $url): void
    {
        $opener = PHP_OS_FAMILY === 'Darwin' ? 'open' : (PHP_OS_FAMILY === 'Windows' ? 'start' : 'xdg-open');
        // Best effort — Fehler hier dürfen den Login nicht abbrechen.
        @exec(escapeshellcmd($opener) . ' ' . escapeshellarg($url) . ' > /dev/null 2>&1 &');
    }

    /**
     * Tokenloser HTTP-Call für den Login-Flow. Spiegelt _api() aus cli.py,
     * inkl. allow_non_2xx für 404/410 beim Pollen.
     *
     * @param array<string, mixed>|null $payload
     * @param list<int> $allowNon2xx
     * @return array<string, mixed>
     */
    private function apiRequestRaw(string $method, string $apiUrl, string $path, ?array $payload = null, array $allowNon2xx = []): array
    {
        $http = $this->http ?? new GuzzleClient(['http_errors' => false, 'timeout' => SeedbaseClient::DEFAULT_REQUEST_TIMEOUT]);
        $rel = str_starts_with($path, '/') ? $path : '/' . $path;
        $url = $apiUrl . $rel;

        $options = ['headers' => ['Accept' => 'application/json'], 'http_errors' => false];
        if ($payload !== null) {
            $encodable = $payload === [] ? new \stdClass() : $payload;
            $options['body'] = json_encode($encodable, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $options['headers']['Content-Type'] = 'application/json';
        }

        $response = $http->request(strtoupper($method), $url, $options);
        $status = $response->getStatusCode();
        $text = (string) $response->getBody();
        $parsed = $text !== '' ? json_decode($text, true) : [];
        if (!is_array($parsed)) {
            $parsed = [];
        }

        if ($status >= 400) {
            if (in_array($status, $allowNon2xx, true)) {
                return $parsed;
            }
            throw new SeedbaseException($this->httpErrorMessage($status, $parsed, $text), $status);
        }
        return $parsed;
    }

    /**
     * @param array<string, mixed> $parsed
     */
    private function httpErrorMessage(int $code, array $parsed, string $raw): string
    {
        if (isset($parsed['detail'])) {
            return (string) $parsed['detail'];
        }
        $snippet = $parsed !== []
            ? (string) json_encode($parsed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : trim($raw);
        $snippet = mb_substr($snippet, 0, 300);
        return $snippet !== '' ? "API request failed ($code): $snippet" : "API request failed ($code)";
    }

    // ── Token-/Config-Auflösung (spiegelt SeedbaseClient) ─────────────

    private function resolveToken(): ?string
    {
        $env = getenv('SEEDBASE_TOKEN');
        if ($env) {
            return $env;
        }
        $payload = $this->loadConfig();
        $token = $payload['token'] ?? null;
        return $token ? (string) $token : null;
    }

    private function resolveApiUrl(): string
    {
        $env = getenv('SEEDBASE_API_URL');
        if ($env) {
            return rtrim($env, '/');
        }
        $payload = $this->loadConfig();
        $apiUrl = $payload['api_url'] ?? self::API_URL;
        return rtrim((string) $apiUrl, '/');
    }

    /**
     * @return array<string, mixed>
     */
    private function loadConfig(): array
    {
        $path = $this->configPath();
        if (!is_file($path)) {
            return [];
        }
        $content = @file_get_contents($path);
        if ($content === false) {
            return [];
        }
        $payload = json_decode($content, true);
        return is_array($payload) ? $payload : [];
    }

    private function saveToken(string $token): string
    {
        $path = $this->configPath();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $payload = $this->loadConfig();
        $payload['token'] = $token;
        // Erst Datei mit 0600 anlegen, dann schreiben (Token nie world-readable).
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        file_put_contents($path, $json);
        @chmod($path, 0600);
        return $path;
    }

    private function configPath(): string
    {
        $override = getenv('SEEDBASE_CONFIG_PATH');
        if ($override) {
            return $override;
        }
        $home = getenv('HOME') ?: (getenv('USERPROFILE') ?: '');
        return rtrim($home, '/\\') . DIRECTORY_SEPARATOR . '.seedbase' . DIRECTORY_SEPARATOR . 'config.json';
    }

    private function maskToken(string $token): string
    {
        if (strlen($token) <= 8) {
            return str_repeat('*', strlen($token));
        }
        return substr($token, 0, 4) . str_repeat('*', strlen($token) - 8) . substr($token, -4);
    }

    private function makeClient(): SeedbaseClient
    {
        if ($this->injectedClient !== null) {
            return $this->injectedClient;
        }
        $token = $this->resolveToken();
        if (!$token) {
            throw new SeedbaseException("Not logged in. Run 'seedbase login' first.");
        }
        $options = [
            'token' => $token,
            'api_url' => $this->resolveApiUrl(),
        ];
        if ($this->http !== null) {
            $options['http_client'] = $this->http;
        }
        return new SeedbaseClient($options);
    }

    // ── Argument-Parsing ──────────────────────────────────────────────

    /**
     * Boolesche Flags: gibt ['flag' => true] für vorhandene zurück.
     *
     * @param list<string> $args
     * @param list<string> $booleans
     * @return array<string, bool>
     */
    private function parseFlags(array $args, array $booleans): array
    {
        $out = [];
        foreach ($args as $arg) {
            $name = ltrim($arg, '-');
            if (in_array($name, $booleans, true)) {
                $out[$name] = true;
            }
        }
        return $out;
    }

    /**
     * Trennt Positional-Argumente von --option <value> und booleschen Flags.
     * Unterstützt --option=value und --option value.
     *
     * @param list<string> $args
     * @param list<string> $valueOptions  Optionen, die einen Wert erwarten
     * @param list<string> $boolOptions   Boolesche Flags
     * @return array{0: list<string>, 1: array<string, string|bool>}
     */
    private function splitArgs(array $args, array $valueOptions, array $boolOptions): array
    {
        $positional = [];
        $options = [];
        $count = count($args);
        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];
            if (str_starts_with($arg, '--')) {
                $name = substr($arg, 2);
                $value = null;
                if (str_contains($name, '=')) {
                    [$name, $value] = explode('=', $name, 2);
                }
                if (in_array($name, $boolOptions, true)) {
                    $options[$name] = true;
                    continue;
                }
                if (in_array($name, $valueOptions, true)) {
                    if ($value === null) {
                        $value = $args[$i + 1] ?? null;
                        $i++;
                    }
                    if ($value === null) {
                        throw new SeedbaseException("Option --$name requires a value.");
                    }
                    $options[$name] = $value;
                    continue;
                }
                throw new SeedbaseException("Unknown option --$name");
            }
            $positional[] = $arg;
        }
        return [$positional, $options];
    }

    // ── Ausgabe / IO ──────────────────────────────────────────────────

    /**
     * @param mixed $value
     */
    private function jsonPretty($value): string
    {
        return (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Schreibt atomar via .part + rename (wie _download_file in cli.py).
     */
    private function writeFileAtomic(string $path, string $content): void
    {
        $dir = dirname($path);
        if ($dir !== '' && !is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $part = $path . '.part';
        if (file_put_contents($part, $content) === false) {
            @unlink($part);
            throw new SeedbaseException("Could not write to $path");
        }
        if (!@rename($part, $path)) {
            @unlink($part);
            throw new SeedbaseException("Could not finalize $path");
        }
    }

    private function out(string $line): void
    {
        fwrite($this->stdout, $line . "\n");
    }

    private function raw(string $text): void
    {
        fwrite($this->stdout, $text);
    }

    private function err(string $line): void
    {
        fwrite($this->stderr, $line . "\n");
    }

    private function printHelp(): void
    {
        $this->out(<<<HELP
seedbase {$this->versionLine()} — pull realistic test data from the platform straight into your database.

Usage:
  seedbase <command> [options]

Commands:
  login                          Authenticate via browser (one-time setup)
  projects [--json]              List your projects
  generate <project-id>          Trigger a remote generation
            [--seed N] [--rows N] [--format sql] [--wait]
  generations <project-id> [--json]
                                 List the generated datasets of a project
  pull <project-id>              Download a finished dataset
            [--generation <id>] [--format sql] [--to-file <path>]
  config                         Show the active API URL and whether a token is set

Global:
  --help, -h                     Show this help
  --version, -V                  Show the version

Auth/config resolution (same as the SDK):
  token: SEEDBASE_TOKEN env  →  ~/.seedbase/config.json
  api:   SEEDBASE_API_URL env →  ~/.seedbase/config.json  →  https://seedba.se/api/v1
HELP);
    }

    private function versionLine(): string
    {
        return self::VERSION;
    }
}
