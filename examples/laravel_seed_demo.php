<?php

declare(strict_types=1);

/**
 * Runnable demo for the SeedBase Laravel integration.
 *
 *   php examples/laravel_seed_demo.php
 *
 * Uses Illuminate's standalone Capsule manager so it runs without a full Laravel
 * app, against an in-memory SQLite database and a tiny demo client. In a real app
 * you do not need any of this bootstrapping: just run
 *
 *   php artisan db:seed --class="Seedbase\Laravel\SeedbaseSeeder"
 *
 * Set SEEDBASE_TOKEN and SEEDBASE_PROJECT to use the real client here.
 */

require __DIR__ . '/../vendor/autoload.php';

use Illuminate\Database\Capsule\Manager as Capsule;
use Seedbase\Laravel\SeedbaseLoader;
use Seedbase\SeedbaseClient;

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

// Bootstrap a standalone Illuminate connection (a real app already has this).
$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
$capsule->setAsGlobal();
$capsule->bootEloquent();
$connection = $capsule->getConnection();

// 1. Your schema (your migrations own this).
$connection->statement('CREATE TABLE users (id INTEGER PRIMARY KEY, name VARCHAR(255), email VARCHAR(255))');
$connection->statement('CREATE TABLE orders (id INTEGER PRIMARY KEY, user_id INTEGER, total VARCHAR(16))');

// 2. Fill it with realistic, foreign-key-consistent data. One call.
$useReal = getenv('SEEDBASE_PROJECT') && getenv('SEEDBASE_TOKEN');
$client = $useReal ? new SeedbaseClient() : new DemoClient();
$project = getenv('SEEDBASE_PROJECT') ?: 'demo-project';

$counts = (new SeedbaseLoader($client))->load($connection, $project, ['seed' => 42]);

// 3. Use it: the join just works.
echo 'Seeded rows per table: ' . json_encode($counts) . "\n\n";
$rows = $connection->select(
    'SELECT o.id, u.name, u.email, o.total
       FROM orders o JOIN users u ON u.id = o.user_id
   ORDER BY o.id'
);
foreach ($rows as $row) {
    echo sprintf("order #%s  %-14s %-24s EUR %s\n", $row->id, $row->name, $row->email, $row->total);
}
