<?php

namespace Wexample\SymfonyRemoteMarketBrokerKraken\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Wexample\SymfonyRemoteMarketBrokerKraken\DependencyInjection\WexampleSymfonyRemoteMarketBrokerKrakenExtension;
use Wexample\SymfonyRemoteMarketBrokerKraken\Service\KrakenBroker;

class ExtensionTest extends TestCase
{
    private const array VARIABLES = ['KRAKEN_API_KEY', 'KRAKEN_API_SECRET'];

    /** @var array<string, string|false> what the machine holds, given back after the test */
    private array $held = [];

    protected function setUp(): void
    {
        // The machine's own variables must neither answer nor be shown by a failing test.
        foreach (self::VARIABLES as $name) {
            $this->held[$name] = getenv($name);
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }
    }

    protected function tearDown(): void
    {
        foreach (self::VARIABLES as $name) {
            unset($_ENV[$name], $_SERVER[$name]);
            false === $this->held[$name] ? putenv($name) : putenv($name.'='.$this->held[$name]);
        }
    }

    public function testTheKeyComesFromTheEnvironment(): void
    {
        $_ENV['KRAKEN_API_KEY'] = 'from-env';

        $broker = $this->built();

        $this->assertSame('from-env', $this->read($broker, 'apiKey'));
        $this->assertSame(KrakenBroker::DEFAULT_URL, $this->read($broker, 'url'));
    }

    public function testWithoutItsVariablesItHasNoKey(): void
    {
        $this->assertNull($this->read($this->built(), 'apiKey'));
    }

    private function built(): KrakenBroker
    {
        $container = new ContainerBuilder();
        (new WexampleSymfonyRemoteMarketBrokerKrakenExtension())->load([], $container);
        $container->getDefinition(KrakenBroker::class)->setPublic(true);
        $container->compile(true);

        return $container->get(KrakenBroker::class);
    }

    private function read(object $broker, string $property): mixed
    {
        return (new \ReflectionProperty($broker, $property))->getValue($broker);
    }
}
