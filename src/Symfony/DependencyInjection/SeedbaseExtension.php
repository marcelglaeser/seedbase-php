<?php

declare(strict_types=1);

namespace Seedbase\Symfony\DependencyInjection;

use Seedbase\SeedbaseClient;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

class SeedbaseExtension extends Extension
{
    /**
     * @param array<int, array<string, mixed>> $configs
     */
    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = new Configuration();
        $config = $this->processConfiguration($configuration, $configs);

        $container->setParameter('seedbase.token', $config['token']);
        $container->setParameter('seedbase.api_url', $config['api_url']);
        $container->setParameter('seedbase.request_timeout', $config['request_timeout']);
        $container->setParameter('seedbase.project', $config['project']);
        $container->setParameter('seedbase.seed', $config['seed']);

        $loader = new PhpFileLoader($container, new FileLocator(__DIR__ . '/../Resources/config'));
        $loader->load('services.php');
    }

    public function getAlias(): string
    {
        return 'seedbase';
    }
}
