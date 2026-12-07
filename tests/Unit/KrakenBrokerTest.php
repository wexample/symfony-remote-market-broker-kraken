<?php

namespace Wexample\SymfonyRemoteMarketBrokerKraken\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Wexample\PhpRemote\Enum\RemoteState;
use Wexample\SymfonyRemoteMarketBroker\Enum\FillSide;
use Wexample\SymfonyRemoteMarketBroker\Enum\MarketKind;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerException;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerNotConfiguredException;
use Wexample\SymfonyRemoteMarketBrokerKraken\Service\KrakenBroker;

class KrakenBrokerTest extends TestCase
{
    /** The private key of the tests, base64 as Kraken gives one. */
    private const string SECRET = 'c2VjcmV0LWtleQ==';

    /** @var list<array{method: string, url: string, headers: list<string>, body: string}> */
    private array $requests = [];

    public function testTheBalanceIsKrakensEquivalentInDollarsAndItsFreeDollars(): void
    {
        $balance = $this->broker([
            ['eb' => '213.8700', 'tb' => '100.0000'],
            ['ZUSD' => '100.0000', 'XXBT' => '0.0008012100', 'XETH' => '0.0000000000'],
        ])->readBalance();

        $this->assertSame(['213.8700', 'USD', '100.0000'], [$balance->equity, $balance->currencyCode, $balance->available]);
        $this->assertSame(['ZUSD', 'XXBT'], $balance->data['assets']);
        $this->assertSame('https://api.kraken.com/0/private/TradeBalance', $this->requests[0]['url']);
        $this->assertStringContainsString('asset=ZUSD', $this->requests[0]['body']);
    }

    public function testAPrivateRequestIsSignedWithThePathItsNonceAndItsBody(): void
    {
        $this->broker([['ZUSD' => '1']])->checkStatus();

        $request = $this->requests[0];
        parse_str($request['body'], $body);
        $expected = base64_encode(hash_hmac('sha512', '/0/private/Balance'.hash('sha256', $body['nonce'].$request['body'], true), base64_decode(self::SECRET), true));
        $this->assertSame('POST', $request['method']);
        $this->assertContains('API-Key: key', $request['headers']);
        $this->assertContains('API-Sign: '.$expected, $request['headers']);
    }

    public function testFillsAreReadPageAfterPageOldestFirst(): void
    {
        $trade = static fn (float $time, string $type): array => ['ordertxid' => 'O1', 'pair' => 'XXBTZUSD', 'time' => $time, 'type' => $type, 'price' => '50000.0', 'vol' => '0.0003', 'fee' => '0.06'];
        $first = [];
        for ($index = 0; $index < 50; ++$index) {
            $first['T'.$index] = $trade(1764950400.5 + $index, 'buy');
        }
        $fills = [...$this->broker([
            ['count' => 51, 'trades' => $first],
            ['count' => 51, 'trades' => ['OLD' => $trade(1764900000.0, 'sell')]],
        ])->readFills(new DateTimeImmutable('2025-12-01'))];

        $this->assertCount(51, $fills);
        $this->assertSame(['OLD', FillSide::Sell, 'XXBTZUSD', '0.06', 'O1'], [$fills[0]->externalId, $fills[0]->side, $fills[0]->symbol, $fills[0]->fee, $fills[0]->orderId]);
        $this->assertSame('2025-12-05 16:00:00.500', $fills[1]->dateExecuted->format('Y-m-d H:i:s.v'));
        $this->assertStringContainsString('ofs=50', $this->requests[1]['body']);
    }

    public function testFeesAreTheAccountsTierInPercentAndThePublishedOneWithoutAKey(): void
    {
        $fees = $this->broker([['fees' => ['XXBTZUSD' => ['fee' => '0.4000']], 'fees_maker' => ['XXBTZUSD' => ['fee' => '0.2500']]]])->readFees(MarketKind::Stock);
        $this->assertSame([0.0025, 0.004, 'USD'], [$fees->makerRate, $fees->takerRate, $fees->currencyCode]);

        $published = $this->broker([], '', '')->readFees(MarketKind::Spot);
        $this->assertSame([0.0025, 0.004], [$published->makerRate, $published->takerRate]);
        $this->assertCount(1, $this->requests);
    }

    public function testItSellsNoPerpetual(): void
    {
        $this->expectException(BrokerException::class);

        $this->broker([])->readFees(MarketKind::Perpetual);
    }

    public function testAPriceIsTheLastTradeATokenisedShareAskedByItsClass(): void
    {
        $broker = $this->broker([
            ['XXBTZUSD' => ['c' => ['54499.0', '0.01']]],
            ['AAPLxUSD' => ['c' => ['347.48', '0.07']]],
        ], '', '');

        $this->assertSame('54499.0', $broker->readPrice('XBT/USD'));
        $this->assertSame('347.48', $broker->readPrice('AAPLx/USD'));
        $this->assertStringEndsWith('/0/public/Ticker?pair=XBTUSD', $this->requests[0]['url']);
        $this->assertStringContainsString('asset_class=tokenized_asset', $this->requests[1]['url']);
    }

    public function testItsMarketsAreItsCryptosAndItsTokenisedSharesNamedAsEveryoneWritesThem(): void
    {
        $markets = $this->broker([
            [
                'XXBTZUSD' => ['wsname' => 'XBT/USD', 'status' => 'online', 'costmin' => '0.5', 'ordermin' => '0.00005', 'lot_decimals' => 8, 'tick_size' => '0.1', 'leverage_buy' => [2, 3, 5]],
                'GONEUSD' => ['wsname' => 'GONE/USD', 'status' => 'delisted'],
            ],
            ['AAPLxUSD' => ['wsname' => 'AAPLx/USD', 'status' => 'online', 'costmin' => '0.5', 'ordermin' => '0.00000001', 'lot_decimals' => 2, 'tick_size' => '0.01', 'leverage_buy' => []]],
        ], '', '')->readMarkets();

        $this->assertCount(2, $markets);
        $this->assertSame(['XBT/USD', 'BTC', 'USD', MarketKind::Spot, '0.5', '0.00005', '0.00000001', 5.0], [$markets[0]->symbol, $markets[0]->baseAsset, $markets[0]->quoteAsset, $markets[0]->kind, $markets[0]->minNotional, $markets[0]->minQuantity, $markets[0]->quantityStep, $markets[0]->maxLeverage]);
        $this->assertSame(['AAPLx', MarketKind::Stock, '0.01', null], [$markets[1]->baseAsset, $markets[1]->kind, $markets[1]->quantityStep, $markets[1]->maxLeverage]);
        $this->assertStringContainsString('aclass_base=tokenized_asset', $this->requests[1]['url']);
    }

    public function testWithoutAKeyItReadsUnconfiguredAndNoAccount(): void
    {
        $broker = $this->broker([], '', '');

        $this->assertSame(RemoteState::Unconfigured, $broker->checkStatus()->state);
        $this->expectException(BrokerNotConfiguredException::class);
        $broker->readBalance();
    }

    public function testAnErrorOfKrakenIsABrokerException(): void
    {
        $this->expectException(BrokerException::class);
        $this->expectExceptionMessage('EAPI:Invalid key');

        $this->broker([new MockResponse(json_encode(['error' => ['EAPI:Invalid key']]))])->readBalance();
    }

    /**
     * @param list<mixed> $answers each a `result` to send, or a MockResponse
     */
    private function broker(array $answers, string $key = 'key', string $secret = self::SECRET): KrakenBroker
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$answers): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $options['headers'] ?? [], 'body' => (string) ($options['body'] ?? '')];
            $answer = array_shift($answers);

            return $answer instanceof MockResponse ? $answer : new MockResponse(json_encode(['error' => [], 'result' => $answer]));
        });

        return new KrakenBroker($client, KrakenBroker::DEFAULT_URL, $key, $secret);
    }
}
