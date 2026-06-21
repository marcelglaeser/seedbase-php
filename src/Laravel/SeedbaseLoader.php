<?php

declare(strict_types=1);

namespace Seedbase\Laravel;

use Illuminate\Database\ConnectionInterface;
use Seedbase\SeedbaseClient;
use Seedbase\SeedbaseException;

/**
 * Fills an Illuminate (Laravel) database connection with realistic,
 * foreign-key-consistent data from SeedBase. Dialect-agnostic: generates the
 * dataset as JSON rows and inserts them through the connection, writing only
 * columns that exist, in the foreign-key-safe order SeedBase emits.
 *
 * Your schema must already exist (your migrations own it); SeedBase only fills
 * it. This is the engine behind {@see SeedbaseSeeder}.
 */
final class SeedbaseLoader
{
    public function __construct(private SeedbaseClient $client)
    {
    }

    /**
     * @param array<string,mixed> $options Passed to SeedbaseClient::generate (seed, rows, ...).
     * @return array<string,int> Rows inserted per table.
     */
    public function load(ConnectionInterface $connection, string $projectId, array $options = []): array
    {
        if ($projectId === '') {
            throw new SeedbaseException('No SeedBase project configured.');
        }

        $generation = $this->client->generate($projectId, array_merge(['wait' => true], $options));
        $generationId = (string) ($generation['id'] ?? $generation['generation_id'] ?? '');
        if ($generationId === '') {
            throw new SeedbaseException('Generation finished without an id.');
        }

        $decoded = json_decode($this->client->download($generationId, 'json'), true);
        if (!is_array($decoded)) {
            throw new SeedbaseException('Unexpected SeedBase JSON shape (expected a table map).');
        }
        if (isset($decoded['tables']) && is_array($decoded['tables'])) {
            $decoded = $decoded['tables'];
        }

        $schema = $connection->getSchemaBuilder();
        $counts = [];
        foreach ($decoded as $table => $rows) {
            if (!is_array($rows) || $rows === [] || !$schema->hasTable((string) $table)) {
                continue;
            }
            $columns = array_flip($schema->getColumnListing((string) $table));
            $payload = [];
            foreach ($rows as $row) {
                if (is_array($row)) {
                    $payload[] = array_intersect_key($row, $columns);
                }
            }
            if ($payload !== []) {
                $connection->table((string) $table)->insert($payload);
            }
            $counts[(string) $table] = count($rows);
        }

        return $counts;
    }
}
