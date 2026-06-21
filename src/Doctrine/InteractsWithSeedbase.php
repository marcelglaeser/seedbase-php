<?php

declare(strict_types=1);

namespace Seedbase\Doctrine;

use Doctrine\DBAL\Connection;
use Seedbase\SeedbaseClient;

/**
 * Drop-in trait for PHPUnit / Symfony KernelTestCase tests: inject realistic,
 * foreign-key-consistent data into your test database in one call.
 *
 *   use Seedbase\Doctrine\InteractsWithSeedbase;
 *
 *   final class CheckoutTest extends KernelTestCase
 *   {
 *       use InteractsWithSeedbase;
 *
 *       public function testPagination(): void
 *       {
 *           $connection = self::getContainer()->get('doctrine.dbal.default_connection');
 *           $this->seedFromSeedbase($connection);
 *           // ... the database now holds realistic, FK-consistent rows
 *       }
 *   }
 *
 * Skips the test (not fails) when no project/credentials are configured, so it
 * never breaks a suite that has not set SeedBase up.
 */
trait InteractsWithSeedbase
{
    /**
     * @param array<string,mixed> $options Passed to the generation (seed, rows, ...).
     * @return array<string,int> Rows inserted per table.
     */
    protected function seedFromSeedbase(
        Connection $connection,
        ?string $projectId = null,
        array $options = [],
        ?SeedbaseClient $client = null
    ): array {
        $projectId ??= (getenv('SEEDBASE_PROJECT') ?: null);
        if ($projectId === null || $projectId === '') {
            self::markTestSkipped(
                'Set SEEDBASE_PROJECT (and SEEDBASE_TOKEN) to use seedFromSeedbase().'
            );
        }

        return (new SeedbaseDataSeeder($client ?? new SeedbaseClient()))
            ->seed($connection, $projectId, $options);
    }
}
