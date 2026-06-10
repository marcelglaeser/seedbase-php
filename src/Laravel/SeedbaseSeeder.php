<?php

declare(strict_types=1);

namespace Seedbase\Laravel;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Seedbase\SeedbaseClient;
use Seedbase\SeedbaseException;
use Seedbase\Support\SqlDump;

/**
 * Example Laravel database seeder that pulls a generated dataset from SeedBase
 * and imports it into the configured database connection.
 *
 *   php artisan db:seed --class="Seedbase\Laravel\SeedbaseSeeder"
 *
 * Configure the project + seed via config/seedbase.php (or the SEEDBASE_PROJECT
 * and SEEDBASE_SEED env vars). The seeder triggers a fresh generation, waits for
 * it to finish, downloads the SQL dump and executes it inside a transaction.
 *
 * This is intentionally a thin reference implementation — adapt the import step
 * to your schema/format (SQL dump, CSV per table, etc.).
 */
class SeedbaseSeeder extends Seeder
{
    public function __construct(private ?SeedbaseClient $client = null)
    {
    }

    public function run(): void
    {
        $client = $this->client ?? app(SeedbaseClient::class);

        $projectId = config('seedbase.project');
        if (!$projectId) {
            throw new SeedbaseException(
                'No SeedBase project configured. Set SEEDBASE_PROJECT or config(seedbase.project).'
            );
        }

        $seed = config('seedbase.seed');

        $generation = $client->generate($projectId, array_filter([
            'seed' => $seed,
            'wait' => true,
        ], static fn ($v) => $v !== null));

        $generationId = (string) ($generation['id'] ?? $generation['generation_id'] ?? '');
        if ($generationId === '') {
            throw new SeedbaseException('Generation finished without an id.');
        }

        $sql = $client->download($generationId, 'sql');

        $statements = SqlDump::split($sql);

        $this->command?->info(
            'SeedBase: importing generation ' . $generationId . ' (' . count($statements) . ' statements) ...'
        );

        DB::transaction(function () use ($statements): void {
            foreach ($statements as $statement) {
                DB::unprepared($statement);
            }
        });

        $this->command?->info('SeedBase: import complete.');
    }
}
