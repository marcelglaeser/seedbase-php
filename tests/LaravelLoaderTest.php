<?php

declare(strict_types=1);

namespace Seedbase\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use PHPUnit\Framework\TestCase;
use Seedbase\Laravel\SeedbaseLoader;
use Seedbase\SeedbaseClient;

final class LaravelLoaderTest extends TestCase
{
    private function makeClient(array $responses): SeedbaseClient
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $http = new Client(['handler' => $stack, 'http_errors' => false]);

        return new SeedbaseClient(['token' => 'dr_sk_test', 'http_client' => $http]);
    }

    private function connection(): Connection
    {
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $connection = $capsule->getConnection();
        $connection->statement('CREATE TABLE users (id INTEGER PRIMARY KEY, email VARCHAR(255))');

        return $connection;
    }

    public function testLoadsRowsIntoExistingSchemaAndIgnoresUnknownColumns(): void
    {
        $connection = $this->connection();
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

        $counts = (new SeedbaseLoader($client))->load($connection, 'proj-1', ['seed' => 7]);

        self::assertSame(['users' => 2], $counts);
        $emails = $connection->table('users')->orderBy('id')->pluck('email')->all();
        self::assertSame(['a@b.co', 'c@d.co'], $emails);
    }
}
