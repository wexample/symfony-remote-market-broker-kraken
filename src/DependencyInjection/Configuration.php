<?php

namespace Wexample\SymfonyRemoteMarketBrokerKraken\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Wexample\SymfonyRemote\Helper\ClientOptionsConfigHelper;
use Wexample\SymfonyRemoteMarketBrokerKraken\Service\KrakenBroker;

class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('wexample_symfony_remote_market_broker_kraken');

        $treeBuilder->getRootNode()
            ->children()
                ->scalarNode('url')->defaultValue(KrakenBroker::DEFAULT_URL)->info('Where the spot API of Kraken answers.')->end()
                ->scalarNode('api_key')->defaultValue('%env(default::KRAKEN_API_KEY)%')->info('An API key that may query funds, orders and ledgers; empty, the account reads Unconfigured — markets and prices are read all the same.')->end()
                ->scalarNode('api_secret')->defaultValue('%env(default::KRAKEN_API_SECRET)%')->info('Its private key, as Kraken gives it (base64).')->end()
            ->end()
            ->append(ClientOptionsConfigHelper::createNode());

        return $treeBuilder;
    }
}
