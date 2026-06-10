<?php

declare(strict_types=1);

namespace Seedbase;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\ResponseInterface;

class SeedbaseClient
{
    public const API_URL = 'https://seedba.se/api/v1';
    public const DEFAULT_REQUEST_TIMEOUT = 30.0;
    public const DEFAULT_GENERATION_TIMEOUT = 300;

    private const MAX_PAGES = 50;
    private const LOCAL_API_HOSTS = ['localhost', '127.0.0.1', '::1'];

    private string $token;
    private string $apiUrl;
    private float $requestTimeout;
    private ClientInterface $http;

    /**
     * @param array{
     *     token?: string|null,
     *     api_url?: string,
     *     config_path?: string|null,
     *     request_timeout?: float|int,
     *     http_client?: ClientInterface|null
     * } $options
     */
    public function __construct(array $options = [])
    {
        $token = $options['token'] ?? null;
        $apiUrl = $options['api_url'] ?? self::API_URL;
        $configPath = $options['config_path'] ?? self::defaultConfigPath();
        $requestTimeout = (float) ($options['request_timeout'] ?? self::DEFAULT_REQUEST_TIMEOUT);

        $resolved = $token
            ?: (getenv('SEEDBASE_TOKEN') ?: null)
            ?: self::loadTokenFromConfig($configPath);

        if (!$resolved) {
            throw new SeedbaseException(
                "No token provided. Pass token=..., set SEEDBASE_TOKEN, or run 'seedbase login'."
            );
        }

        $this->token = (string) $resolved;
        $this->apiUrl = self::validateApiUrl(rtrim((string) $apiUrl, '/'));
        $this->requestTimeout = $requestTimeout;
        $this->http = $options['http_client'] ?? new GuzzleClient([
            'http_errors' => false,
            'timeout' => $this->requestTimeout,
        ]);
    }

    private static function defaultConfigPath(): string
    {
        $home = getenv('HOME') ?: (getenv('USERPROFILE') ?: '');
        return rtrim($home, '/\\') . DIRECTORY_SEPARATOR . '.seedbase' . DIRECTORY_SEPARATOR . 'config.json';
    }

    private static function validateApiUrl(string $apiUrl): string
    {
        $parts = parse_url($apiUrl);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');

        if ($scheme === 'https') {
            return $apiUrl;
        }
        if ($scheme === 'http' && in_array($host, self::LOCAL_API_HOSTS, true)) {
            return $apiUrl;
        }

        throw new SeedbaseException(
            "Insecure API URL '$apiUrl' — only https:// is allowed "
            . '(http:// is only accepted for localhost/127.0.0.1/::1).'
        );
    }

    private static function loadTokenFromConfig(?string $configPath): ?string
    {
        if (!$configPath || !is_file($configPath)) {
            return null;
        }
        $content = @file_get_contents($configPath);
        if ($content === false) {
            return null;
        }
        $payload = json_decode($content, true);
        if (!is_array($payload)) {
            return null;
        }
        $token = $payload['token'] ?? null;
        return $token ? (string) $token : null;
    }

    /**
     * @return array<string, string>
     */
    private function authHeader(): array
    {
        if ($this->token === '') {
            return [];
        }
        if (str_starts_with($this->token, 'dr_sk_')) {
            return ['Authorization' => 'Bearer ' . $this->token];
        }
        return ['Authorization' => 'Token ' . $this->token];
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return mixed
     */
    private function request(string $method, string $path, ?array $payload = null, bool $raw = false)
    {
        $rel = str_starts_with($path, '/') ? $path : '/' . $path;
        $url = $this->apiUrl . $rel;

        $headers = $this->authHeader();
        $body = null;
        if (!$raw) {
            $headers['Accept'] = 'application/json';
        }
        if ($payload !== null) {
            $encodable = (is_array($payload) && $payload === []) ? new \stdClass() : $payload;
            $body = json_encode($encodable, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $headers['Content-Type'] = 'application/json';
        }

        $options = ['headers' => $headers, 'timeout' => $this->requestTimeout];
        if ($body !== null) {
            $options['body'] = $body;
        }

        try {
            $response = $this->http->request(strtoupper($method), $url, $options);
        } catch (ConnectException $exc) {
            throw new SeedbaseException('Network error: ' . $exc->getMessage(), null, $exc);
        } catch (RequestException $exc) {
            $response = $exc->getResponse();
            if ($response === null) {
                throw new SeedbaseException('Network error: ' . $exc->getMessage(), null, $exc);
            }
        } catch (GuzzleException $exc) {
            throw new SeedbaseException('Network error: ' . $exc->getMessage(), null, $exc);
        }

        $status = $response->getStatusCode();
        $text = (string) $response->getBody();

        if ($status >= 400) {
            throw new SeedbaseException(self::httpErrorMessage($status, $text), $status);
        }

        if ($raw) {
            return $text;
        }
        if (trim($text) === '') {
            return [];
        }
        $decoded = json_decode($text, true);
        if ($decoded === null && strtolower(trim($text)) !== 'null') {
            throw new SeedbaseException("Server returned an unexpected non-JSON response from $url");
        }
        return $decoded;
    }

    private static function httpErrorMessage(int $code, string $text): string
    {
        $parsed = null;
        if ($text !== '') {
            $parsed = json_decode($text, true);
        }
        if (is_array($parsed) && isset($parsed['detail'])) {
            return (string) $parsed['detail'];
        }
        if (is_array($parsed) && $parsed !== []) {
            $snippet = (string) json_encode($parsed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } else {
            $snippet = trim($text);
        }
        $snippet = mb_substr($snippet, 0, 300);
        if ($snippet !== '') {
            return "API request failed ($code): $snippet";
        }
        return "API request failed ($code)";
    }

    /**
     * @param mixed $payload
     * @return list<array<string, mixed>>
     */
    private static function extractResults($payload): array
    {
        if (self::isList($payload)) {
            return array_values(array_filter($payload, 'is_array'));
        }
        if (is_array($payload) && isset($payload['results']) && is_array($payload['results'])) {
            return array_values(array_filter($payload['results'], 'is_array'));
        }
        return [];
    }

    /**
     * @param mixed $value
     */
    private static function isList($value): bool
    {
        return is_array($value) && array_is_list($value);
    }

    private function nextPagePath(string $nextUrl): ?string
    {
        if ($nextUrl === '') {
            return null;
        }
        if (str_starts_with($nextUrl, $this->apiUrl)) {
            return substr($nextUrl, strlen($this->apiUrl));
        }
        $parts = parse_url($nextUrl);
        $rel = ($parts['path'] ?? '');
        if (!empty($parts['query'])) {
            $rel .= '?' . $parts['query'];
        }
        $basePath = parse_url($this->apiUrl, PHP_URL_PATH) ?: '';
        if ($basePath !== '' && str_starts_with($rel, $basePath)) {
            $rel = substr($rel, strlen($basePath));
        }
        return $rel;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function requestList(string $path): array
    {
        $rows = [];
        $nextPath = $path;
        for ($i = 0; $i < self::MAX_PAGES; $i++) {
            if (!$nextPath) {
                break;
            }
            $data = $this->request('GET', $nextPath);
            foreach (self::extractResults($data) as $row) {
                $rows[] = $row;
            }
            $nextUrl = (is_array($data) && isset($data['next'])) ? $data['next'] : null;
            $nextPath = $nextUrl ? $this->nextPagePath((string) $nextUrl) : null;
        }
        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listProjects(): array
    {
        return $this->requestList('/datasets/');
    }

    /**
     * @return array<string, mixed>
     */
    public function getProject(string $projectId): array
    {
        return $this->request('GET', '/datasets/' . rawurlencode($projectId) . '/');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listGenerations(string $projectId): array
    {
        return $this->requestList('/generations/?dataset=' . rawurlencode($projectId));
    }

    /**
     * @return array<string, mixed>
     */
    public function getGeneration(string $generationId): array
    {
        return $this->request('GET', '/generations/' . rawurlencode($generationId) . '/');
    }

    /**
     * @param array{
     *     seed?: int|null,
     *     rows?: int|null,
     *     format?: string|null,
     *     rebase_to?: string|null,
     *     wait?: bool,
     *     timeout?: int,
     *     poll_interval?: float|int
     * } $options
     * @return array<string, mixed>
     */
    public function generate(string $projectId, array $options = []): array
    {
        $payload = [];
        if (isset($options['seed'])) {
            $payload['seed'] = $options['seed'];
        }
        if (isset($options['rows'])) {
            $payload['rows_per_table'] = max(1, (int) $options['rows']);
        }
        if (!empty($options['format'])) {
            $payload['format'] = $options['format'];
        }
        if (array_key_exists('rebase_to', $options) && $options['rebase_to'] !== null) {
            $payload['rebase_to'] = $options['rebase_to'];
        }

        $create = $this->request('POST', '/datasets/' . rawurlencode($projectId) . '/generate/', $payload);
        $generationId = is_array($create) ? ($create['generation_id'] ?? null) : null;
        if (!$generationId) {
            throw new SeedbaseException('Generation did not return an id');
        }

        if (empty($options['wait'])) {
            return $create;
        }

        $timeout = (int) ($options['timeout'] ?? self::DEFAULT_GENERATION_TIMEOUT);
        $pollInterval = (float) ($options['poll_interval'] ?? 2.0);
        $deadline = microtime(true) + max(1, $timeout);
        $consecutiveErrors = 0;

        while (true) {
            $statusData = null;
            try {
                $statusData = $this->getGeneration((string) $generationId);
                $consecutiveErrors = 0;
            } catch (SeedbaseException $exc) {
                $consecutiveErrors++;
                if ($consecutiveErrors >= 3) {
                    throw $exc;
                }
            }
            if ($statusData !== null) {
                $status = $statusData['status'] ?? null;
                if (in_array($status, ['completed', 'failed', 'cancelled'], true)) {
                    if ($status !== 'completed') {
                        throw new SeedbaseException("Generation $status");
                    }
                    return $statusData;
                }
            }
            if (microtime(true) >= $deadline) {
                throw new SeedbaseException('Generation timed out');
            }
            usleep((int) ($pollInterval * 1_000_000));
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function exportConfig(string $projectId): array
    {
        $data = $this->request('GET', '/datasets/' . rawurlencode($projectId) . '/export-config/');
        $config = (is_array($data) && isset($data['engine_config'])) ? $data['engine_config'] : null;
        return is_array($config) ? $config : [];
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function importConfig(string $projectId, array $config): array
    {
        $engineConfig = ($config === []) ? new \stdClass() : $config;
        $data = $this->request('POST', '/datasets/' . rawurlencode($projectId) . '/import-config/', ['engine_config' => $engineConfig]);
        $result = (is_array($data) && isset($data['engine_config'])) ? $data['engine_config'] : null;
        return is_array($result) ? $result : [];
    }

    public function download(string $generationId, ?string $format = null): string
    {
        $exportFormat = $format ?: 'sql';
        $path = '/generations/' . rawurlencode($generationId) . '/download/?export_format=' . rawurlencode($exportFormat);
        return (string) $this->request('GET', $path, null, true);
    }

    public function getApiUrl(): string
    {
        return $this->apiUrl;
    }
}
