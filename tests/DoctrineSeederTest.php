<?php

declare(strict_types=1);

namespace Seedbase\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Seedbase\Doctrine\SeedbaseDataSeeder;
use Seedbase\SeedbaseClient;

final class DoctrineSeederTest extends TestCase
{
    private function makeClient(array $responses): SeedbaseClient
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $http = new Client(['handler' => $stack, 'http_errors' => false]);

        return new SeedbaseClient(['token' => 'dr_sk_test', 'http_client' => $http]);
    }

    private function sqliteConnection(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE users (id INTEGER PRIMARY KEY, email VARCHAR(255))');

        return $connection;
    }

    public function testSeedsRowsIntoExistingSchemaAndIgnoresUnknownColumns(): void
    {
        $connection = $this->sqliteConnection();
        $client = $this->makeClient([
            new Response(200, [], (string) json_encode(['generation_id' => 'gen-9'])),
            new Response(200, [], (string) json_encode(['id' => 'gen-9', 'status' => 'completed'])),
            new Response(200, [], (string) json_encode([
                'users' => [
                    ['id' => 1, 'email' => 'a@b.co', 'extra_col' => 'ignored'],
                    ['id' => 2, 'email' => 'c@d.co', 'extra_col' => 'ignored'],
                ],
                'orphan_table' => [['id' => 9]],
            ])),
        ]);

        $counts = (new SeedbaseDataSeeder($client))->seed($connection, 'proj-1', ['seed' => 7]);

        self::assertSame(['users' => 2], $counts);
        $emails = $connection->fetchFirstColumn('SELECT email FROM users ORDER BY id');
        self::assertSame(['a@b.co', 'c@d.co'], $emails);
    }
}
