<?php

declare(strict_types=1);

namespace Seedbase\Symfony;

use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ObjectManager;
use Seedbase\Doctrine\SeedbaseDataSeeder;
use Seedbase\SeedbaseClient;
use Seedbase\SeedbaseException;

/**
 * Doctrine fixture that fills your database with realistic, foreign-key-consistent
 * data from SeedBase:
 *
 *   php bin/console doctrine:fixtures:load
 *
 * The SeedbaseClient is autowired (see the bundle's services.php); the project id
 * and seed come from the bundle configuration. Generation, download and the
 * dialect-agnostic, FK-safe row insert are handled by {@see SeedbaseDataSeeder}.
 * Your schema must already exist (your migrations own it); SeedBase only fills it.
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

        if (!$manager instanceof EntityManagerInterface) {
            throw new SeedbaseException(
                'SeedbaseFixtures requires the Doctrine ORM EntityManager.'
            );
        }

        $options = [];
        if ($this->seed !== null) {
            $options['seed'] = $this->seed;
        }

        (new SeedbaseDataSeeder($this->client))
            ->seed($manager->getConnection(), $this->projectId, $options);
    }
}
