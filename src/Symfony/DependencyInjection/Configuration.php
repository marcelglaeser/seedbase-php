<?php

declare(strict_types=1);

namespace Seedbase\Symfony\DependencyInjection;

use Seedbase\SeedbaseClient;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('seedbase');
        $root = $treeBuilder->getRootNode();

        $root
            ->children()
                ->scalarNode('token')
                    ->defaultNull()
                    ->info('API token. Falls back to SEEDBASE_TOKEN / ~/.seedbase/config.json when null.')
                ->end()
                ->scalarNode('api_url')
                    ->defaultValue(SeedbaseClient::API_URL)
                    ->cannotBeEmpty()
                ->end()
                ->floatNode('request_timeout')
                    ->defaultValue(SeedbaseClient::DEFAULT_REQUEST_TIMEOUT)
                ->end()
                ->scalarNode('project')
                    ->defaultNull()
                    ->info('Default project id used by SeedbaseFixtures.')
                ->end()
                ->integerNode('seed')
                    ->defaultNull()
                ->end()
            ->end();

        return $treeBuilder;
    }
}
