<?php

declare(strict_types=1);

namespace Seedbase\Doctrine;

use Doctrine\DBAL\Connection;
use Seedbase\SeedbaseClient;
use Seedbase\SeedbaseException;

/**
 * Fills a Doctrine DBAL connection with realistic, foreign-key-consistent test
 * data from SeedBase. Dialect-agnostic: it generates the dataset as JSON rows and
 * inserts them through the connection, reflecting the existing schema so only known
 * columns are written, in the foreign-key-safe (topological) order SeedBase emits.
 *
 * The target database must already have its schema (your migrations own it);
 * SeedBase only fills it. Works the same for Symfony and Laravel projects on
 * Doctrine, and is the engine behind {@see SeedbaseFixtures} and
 * {@see InteractsWithSeedbase}.
 */
final class SeedbaseDataSeeder
{
    public function __construct(private SeedbaseClient $client)
    {
    }

    /**
     * @param array<string,mixed> $options Passed to SeedbaseClient::generate (seed, rows, ...).
     * @return array<string,int> Rows inserted per table.
     */
    public function seed(Connection $connection, string $projectId, array $options = []): array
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

        $known = $this->reflectColumns($connection);
        $counts = [];
        foreach ($decoded as $table => $rows) {
            if (!is_array($rows) || $rows === [] || !isset($known[(string) $table])) {
                continue;
            }
            $columns = $known[(string) $table];
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $data = array_intersect_key($row, $columns);
                if ($data !== []) {
                    $connection->insert((string) $table, $data);
                }
            }
            $counts[(string) $table] = count($rows);
        }

        return $counts;
    }

    /**
     * @return array<string, array<string, true>> table name => set of column names
     */
    private function reflectColumns(Connection $connection): array
    {
        $schemaManager = method_exists($connection, 'createSchemaManager')
            ? $connection->createSchemaManager()
            : $connection->getSchemaManager();

        $result = [];
        foreach ($schemaManager->listTableNames() as $tableName) {
            $columns = [];
            foreach ($schemaManager->listTableColumns($tableName) as $column) {
                $columns[$column->getName()] = true;
            }
            $result[$tableName] = $columns;
        }

        return $result;
    }
}
