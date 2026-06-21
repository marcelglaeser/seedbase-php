<?php

declare(strict_types=1);

namespace Seedbase\Laravel;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Seedbase\SeedbaseClient;
use Seedbase\SeedbaseException;

/**
 * Laravel database seeder that fills your database with realistic,
 * foreign-key-consistent data from SeedBase:
 *
 *   php artisan db:seed --class="Seedbase\Laravel\SeedbaseSeeder"
 *
 * Configure the project + seed via config/seedbase.php (or the SEEDBASE_PROJECT
 * and SEEDBASE_SEED env vars). Generation, download and the dialect-agnostic,
 * FK-safe row insert are handled by {@see SeedbaseLoader}. Your schema must
 * already exist (your migrations own it); SeedBase only fills it.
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

        $options = array_filter(
            ['seed' => config('seedbase.seed')],
            static fn ($v) => $v !== null
        );

        $counts = (new SeedbaseLoader($client))->load(DB::connection(), $projectId, $options);

        $this->command?->info(
            'SeedBase: seeded ' . array_sum($counts) . ' rows across ' . count($counts) . ' tables.'
        );
    }
}
