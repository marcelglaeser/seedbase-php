<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Doctrine\Bundle\FixturesBundle\Fixture;
use Seedbase\SeedbaseClient;
use Seedbase\Symfony\SeedbaseFixtures;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services
        ->set(SeedbaseClient::class)
        ->args([
            [
                'token' => param('seedbase.token'),
                'api_url' => param('seedbase.api_url'),
                'request_timeout' => param('seedbase.request_timeout'),
            ],
        ])
        ->public();

    $services->alias('seedbase.client', SeedbaseClient::class)->public();

    // Register the example fixture only when the Doctrine FixturesBundle is
    // installed; its scalar args (project/seed) are not autowirable.
    if (class_exists(Fixture::class)) {
        $services
            ->set(SeedbaseFixtures::class)
            ->args([
                service(SeedbaseClient::class),
                param('seedbase.project'),
                param('seedbase.seed'),
            ])
            ->tag('doctrine.fixture.orm');
    }
};
