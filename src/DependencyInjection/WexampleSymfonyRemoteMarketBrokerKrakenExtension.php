<?php

namespace Wexample\SymfonyRemoteMarketBrokerKraken\DependencyInjection;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Wexample\SymfonyHelpers\DependencyInjection\AbstractWexampleSymfonyExtension;

class WexampleSymfonyRemoteMarketBrokerKrakenExtension extends AbstractWexampleSymfonyExtension
{
    public function load(
        array $configs,
        ContainerBuilder $container
    ): void {
        $config = $this->processConfiguration(new Configuration(), $configs);
        $container->setParameter('wexample_symfony_remote_market_broker_kraken.url', $config['url']);
        $container->setParameter('wexample_symfony_remote_market_broker_kraken.api_key', $config['api_key']);
        $container->setParameter('wexample_symfony_remote_market_broker_kraken.api_secret', $config['api_secret']);

        $this->loadConfig(
            __DIR__,
            $container
        );
    }
}
