<?php

declare(strict_types=1);

namespace Seedbase\Symfony;

use Seedbase\Symfony\DependencyInjection\SeedbaseExtension;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\HttpKernel\Bundle\Bundle;

/**
 * Symfony bundle exposing SeedbaseClient as an autowireable service.
 *
 * Register in config/bundles.php:
 *   Seedbase\Symfony\SeedbaseBundle::class => ['all' => true],
 *
 * Configure under config/packages/seedbase.yaml:
 *   seedbase:
 *     token: '%env(SEEDBASE_TOKEN)%'
 *     api_url: 'https://seedba.se/api/v1'
 *     request_timeout: 30
 *     project: '%env(SEEDBASE_PROJECT)%'
 *     seed: '%env(int:SEEDBASE_SEED)%'
 */
class SeedbaseBundle extends Bundle
{
    public function getContainerExtension(): ?ExtensionInterface
    {
        if ($this->extension === null) {
            $this->extension = new SeedbaseExtension();
        }

        return $this->extension ?: null;
    }
}
