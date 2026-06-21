<?php

declare(strict_types=1);

/**
 * Runnable demo for the SeedBase Doctrine integration.
 *
 *   php examples/doctrine_seed_demo.php
 *
 * Runs out of the box against an in-memory SQLite database with a tiny demo
 * client, so you can see the mechanic immediately. To run it against your own
 * SeedBase project, set SEEDBASE_TOKEN and SEEDBASE_PROJECT, and it switches to
 * the real client automatically.
 */

require __DIR__ . '/../vendor/autoload.php';

use Doctrine\DBAL\DriverManager;
use Seedbase\Doctrine\SeedbaseDataSeeder;
use Seedbase\SeedbaseClient;

/**
 * A stand-in client so the demo runs with zero setup. In a real project you use
 * `new SeedbaseClient()` (reads SEEDBASE_TOKEN) plus a real SEEDBASE_PROJECT.
 */
final class DemoClient extends SeedbaseClient
{
    public function __construct()
    {
        parent::__construct(['token' => 'dr_sk_demo']);
    }

    public function generate(string $projectId, array $options = []): array
    {
        return ['generation_id' => 'demo', 'status' => 'completed'];
    }

    public function download(string $generationId, ?string $format = null): string
    {
        return (string) json_encode([
            'users' => [
                ['id' => 1, 'name' => 'Mia Hofer', 'email' => 'mia.hofer@gmx.de'],
                ['id' => 2, 'name' => 'Jonas Weber', 'email' => 'jonas.weber@web.de'],
            ],
            'orders' => [
                ['id' => 10, 'user_id' => 1, 'total' => '49.90'],
                ['id' => 11, 'user_id' => 2, 'total' => '12.50'],
                ['id' => 12, 'user_id' => 1, 'total' => '7.00'],
            ],
        ]);
    }
}

// 1. A database with your schema already in place (your migrations own this).
$db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
$db->executeStatement('CREATE TABLE users (id INTEGER PRIMARY KEY, name VARCHAR(255), email VARCHAR(255))');
$db->executeStatement('CREATE TABLE orders (id INTEGER PRIMARY KEY, user_id INTEGER, total VARCHAR(16))');

// 2. Fill it with realistic, foreign-key-consistent data. One call.
$useReal = getenv('SEEDBASE_PROJECT') && getenv('SEEDBASE_TOKEN');
$client = $useReal ? new SeedbaseClient() : new DemoClient();
$project = getenv('SEEDBASE_PROJECT') ?: 'demo-project';

$counts = (new SeedbaseDataSeeder($client))->seed($db, $project, ['seed' => 42]);

// 3. Use it: the foreign keys line up, so this join just works.
echo 'Seeded rows per table: ' . json_encode($counts) . "\n\n";
$rows = $db->fetchAllAssociative(
    'SELECT o.id, u.name, u.email, o.total
       FROM orders o JOIN users u ON u.id = o.user_id
   ORDER BY o.id'
);
foreach ($rows as $row) {
    echo sprintf("order #%s  %-14s %-24s EUR %s\n", $row['id'], $row['name'], $row['email'], $row['total']);
}
