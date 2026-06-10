<?php

declare(strict_types=1);

namespace Seedbase\Symfony;

use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ObjectManager;
use Seedbase\SeedbaseClient;
use Seedbase\SeedbaseException;
use Seedbase\Support\SqlDump;

/**
 * Example Doctrine fixture that pulls a generated dataset from SeedBase.
 *
 *   php bin/console doctrine:fixtures:load
 *
 * The SeedbaseClient is autowired (see the bundle's services.php). The project id
 * and seed are injected from the bundle configuration parameters. The fixture
 * triggers a generation, waits for completion, downloads the SQL dump and runs it
 * through the Doctrine connection.
 *
 * Reference implementation — adapt the import step to your entities/format.
 */
class SeedbaseFixtures extends Fixture
{
    public function __construct(
        private SeedbaseClient $client,
        private ?string $projectId = null,
        private ?int $seed = null,
    ) {
    }

    public function load(ObjectManager $manager): void
    {
        if (!$this->projectId) {
            throw new SeedbaseException(
                'No SeedBase project configured. Set seedbase.project (SEEDBASE_PROJECT).'
            );
        }

        $options = ['wait' => true];
        if ($this->seed !== null) {
            $options['seed'] = $this->seed;
        }

        $generation = $this->client->generate($this->projectId, $options);
        $generationId = (string) ($generation['id'] ?? $generation['generation_id'] ?? '');
        if ($generationId === '') {
            throw new SeedbaseException('Generation finished without an id.');
        }

        $sql = $this->client->download($generationId, 'sql');

        if (!$manager instanceof EntityManagerInterface) {
            throw new SeedbaseException(
                'SeedbaseFixtures requires the Doctrine ORM EntityManager to run the SQL import.'
            );
        }

        $connection = $manager->getConnection();
        foreach (SqlDump::split($sql) as $statement) {
            $connection->executeStatement($statement);
        }
    }
}
