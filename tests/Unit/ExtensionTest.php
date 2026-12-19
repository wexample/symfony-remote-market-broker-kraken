<?php

namespace Wexample\SymfonyRemoteMarketBrokerKraken\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Wexample\PhpApi\Common\ClientOptions;
use Wexample\SymfonyRemote\Tests\Traits\TestCase\RemoteTestCaseTrait;
use Wexample\SymfonyRemoteMarketBrokerKraken\DependencyInjection\WexampleSymfonyRemoteMarketBrokerKrakenExtension;
use Wexample\SymfonyRemoteMarketBrokerKraken\Service\KrakenBroker;

class ExtensionTest extends TestCase
{
    use RemoteTestCaseTrait;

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

    public function testItsOptionsAreTheBundles(): void
    {
        $broker = $this->buildRemoteService(new WexampleSymfonyRemoteMarketBrokerKrakenExtension(), KrakenBroker::class, ['options' => ['timeout' => 20]]);

        $this->assertEquals(new ClientOptions(timeout: 20), $this->read($broker, 'options'));
    }

    private function built(): KrakenBroker
    {
        return $this->buildRemoteService(new WexampleSymfonyRemoteMarketBrokerKrakenExtension(), KrakenBroker::class);
    }

    private function read(object $broker, string $property): mixed
    {
        return (new \ReflectionProperty($broker, $property))->getValue($broker);
    }
}
