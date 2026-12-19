<?php

namespace Wexample\SymfonyRemoteMarketBrokerKraken\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Wexample\PhpApi\Common\ClientOptions;
use Wexample\PhpRemote\Enum\RemoteState;
use Wexample\SymfonyRemote\Tests\Traits\TestCase\RemoteTestCaseTrait;
use Wexample\SymfonyRemoteMarketBroker\Enum\FillSide;
use Wexample\SymfonyRemoteMarketBroker\Enum\MarketKind;
use Wexample\SymfonyRemoteMarketBroker\Enum\TransferDirection;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerException;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerNotConfiguredException;
use Wexample\SymfonyRemoteMarketBrokerKraken\Service\KrakenBroker;

class KrakenBrokerTest extends TestCase
{
    use RemoteTestCaseTrait;

    public function testItFollowsTheNormOfTheRemotes(): void
    {
        $build = static fn (HttpClientInterface $client): KrakenBroker => new KrakenBroker($client, KrakenBroker::DEFAULT_URL, 'key', self::SECRET, new ClientOptions(retries: 3, retryDelay: 30));

        $this->assertRemoteIsNamed($build(new MockHttpClient([])));
        $this->assertRemoteChecksOnce($build);
        $this->assertRemoteReadsUnconfigured(static fn (HttpClientInterface $client): KrakenBroker => new KrakenBroker($client));
    }

    public function testAServerOutOfReachIsABrokerException(): void
    {
        $broker = new KrakenBroker(new MockHttpClient(new MockResponse('', ['error' => 'Could not resolve host'])), KrakenBroker::DEFAULT_URL, 'key', self::SECRET);

        try {
            $broker->readBalance();
            $this->fail('No exception.');
        } catch (BrokerException $exception) {
            $this->assertNotInstanceOf(BrokerNotConfiguredException::class, $exception);
            $this->assertSame('Kraken is out of reach: Could not resolve host', $exception->getMessage());
        }
    }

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

    public function testTransfersAreTheLedgersDepositsAndWithdrawalsPageAfterPageOldestFirst(): void
    {
        $entry = static fn (string $refid, float $time, string $type, string $asset, string $amount, string $fee): array => ['refid' => $refid, 'time' => $time, 'type' => $type, 'subtype' => '', 'aclass' => 'currency', 'asset' => $asset, 'amount' => $amount, 'fee' => $fee, 'balance' => '0'];
        $transfers = [...$this->broker([
            ['ledger' => [
                'L3' => $entry('FT3', 1764990000.25, 'withdrawal', 'USDC', '-250.00000000', '1.00000000'),
                'L2' => $entry('FT2', 1764950000.0, 'deposit', 'XXBT', '0.0100000000', '0.0000000000'),
            ], 'count' => null, 'cursor' => ['next' => 'NEXT']],
            ['ledger' => ['L1' => $entry('FT1', 1764900000.0, 'deposit', 'ZEUR', '500.0000', '0.0000')], 'count' => null, 'cursor' => null],
            ['ZEUR' => ['altname' => 'EUR'], 'XXBT' => ['altname' => 'XBT'], 'USDC' => ['altname' => 'USDC']],
        ])->readTransfers(new DateTimeImmutable('@1764800000'))];

        $this->assertSame(['L1', 'L2', 'L3'], array_map(static fn ($transfer): string => $transfer->externalId, $transfers));
        $this->assertSame([TransferDirection::In, '500.0000', 'EUR', '0.0000'], [$transfers[0]->direction, $transfers[0]->amount, $transfers[0]->currencyCode, $transfers[0]->fee]);
        $this->assertSame('BTC', $transfers[1]->currencyCode);
        $this->assertSame([TransferDirection::Out, '250.00000000', 'USDC', '1.00000000', 'FT3'], [$transfers[2]->direction, $transfers[2]->amount, $transfers[2]->currencyCode, $transfers[2]->fee, $transfers[2]->data['refid']]);
        $this->assertSame('2025-12-06 03:00:00.250', $transfers[2]->occurredAt->format('Y-m-d H:i:s.v'));
        $this->assertNull($transfers[2]->txId);
        $this->assertSame('https://api.kraken.com/0/private/Ledgers', $this->requests[0]['url']);
        $this->assertStringContainsString('type=deposit%2Cwithdrawal&start=1764799999&with_cursor=true', $this->requests[0]['body']);
        $this->assertStringContainsString('cursor=NEXT', $this->requests[1]['body']);
        $this->assertSame('https://api.kraken.com/0/public/Assets', $this->requests[2]['url']);
    }

    public function testAWithdrawalBookedBackAndAnEntryOutOfTheRangeAreNoTransfer(): void
    {
        $entry = static fn (float $time, string $amount): array => ['refid' => 'FT1', 'time' => $time, 'type' => 'withdrawal', 'subtype' => '', 'aclass' => 'currency', 'asset' => 'USDC', 'amount' => $amount, 'fee' => '0', 'balance' => '0'];
        $transfers = [...$this->broker([
            ['ledger' => ['L2' => $entry(1764900060.0, '100.00'), 'L1' => $entry(1764900000.0, '-100.00'), 'L0' => ['refid' => 'FT0'] + $entry(1764799999.5, '-5.00')]],
        ])->readTransfers(new DateTimeImmutable('@1764800000'), new DateTimeImmutable('@1764990000'))];

        $this->assertSame([], $transfers);
        $this->assertCount(1, $this->requests);
        $this->assertStringContainsString('end=1764990000', $this->requests[0]['body']);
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

    public function testCandlesAreItsBarsOfTheWindowOldestFirstAskedByTheIntervalInMinutes(): void
    {
        $bar = static fn (int $time, string $close): array => [$time, '66941.2', '66970.7', '66496.0', $close, '66704.7', '192.50737092', 10280];
        $candles = $this->broker([
            ['XXBTZUSD' => [$bar(1794657600, '1'), $bar(1794661200, '66786.2'), $bar(1794664800, '66800.0'), $bar(1794668400, '2')], 'last' => 1794664800],
        ], '', '')->readCandles('XBT/USD', 3600, new DateTimeImmutable('@1794661200'), new DateTimeImmutable('@1794664800'));

        $this->assertCount(2, $candles);
        $this->assertSame(['2026-11-14 13:00:00', 3600, '66941.2', '66970.7', '66496.0', '66786.2', '192.50737092'], [$candles[0]->openedAt->format('Y-m-d H:i:s'), $candles[0]->seconds, $candles[0]->open, $candles[0]->high, $candles[0]->low, $candles[0]->close, $candles[0]->volume]);
        $this->assertSame(['66704.7', 10280], [$candles[0]->data['vwap'], $candles[0]->data['count']]);
        $this->assertSame('66800.0', $candles[1]->close);
        $this->assertStringEndsWith('/0/public/OHLC?pair=XBTUSD&interval=60&since=1794661200', $this->requests[0]['url']);
    }

    public function testCandlesOfATokenisedShareAreAskedByItsClassToThePresent(): void
    {
        $candles = $this->broker([
            ['AAPLx/USD' => [[1797206400, '339.39', '339.70', '339.30', '339.53', '339.49', '651.884425', 173]], 'last' => 1797120000],
        ], '', '')->readCandles('AAPLx/USD', 86400, new DateTimeImmutable('@1797120000'));

        $this->assertCount(1, $candles);
        $this->assertSame(86400, $candles[0]->seconds);
        $this->assertStringContainsString('pair=AAPLxUSD&asset_class=tokenized_asset&interval=1440', $this->requests[0]['url']);
    }

    public function testEachWidthOfBarsIsAskedByItsIntervalAndNoOther(): void
    {
        $answers = array_fill(0, 7, ['XXBTZUSD' => [], 'last' => 0]);
        $broker = $this->broker($answers, '', '');
        foreach ([60, 300, 900, 3600, 14400, 86400, 604800] as $seconds) {
            $this->assertSame([], $broker->readCandles('XBT/USD', $seconds, new DateTimeImmutable('@1797120000')));
        }
        $this->assertSame(['1', '5', '15', '60', '240', '1440', '10080'], array_map(static function (array $request): string {
            parse_str((string) parse_url($request['url'], PHP_URL_QUERY), $query);

            return $query['interval'];
        }, $this->requests));

        $this->expectException(BrokerException::class);
        $broker->readCandles('XBT/USD', 1800, new DateTimeImmutable('@1797120000'));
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
