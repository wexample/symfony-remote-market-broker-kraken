<?php

namespace Wexample\SymfonyRemoteMarketBrokerKraken\Service;

use DateTimeImmutable;
use DateTimeInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Wexample\PhpApi\Common\ClientOptions;
use Wexample\PhpRemote\Class\RemoteStatus;
use Wexample\SymfonyRemoteMarketBroker\Class\AbstractHttpBroker;
use Wexample\SymfonyRemoteMarketBroker\Class\AccountBalance;
use Wexample\SymfonyRemoteMarketBroker\Class\AccountFill;
use Wexample\SymfonyRemoteMarketBroker\Class\AccountTransfer;
use Wexample\SymfonyRemoteMarketBroker\Class\BrokerCapabilities;
use Wexample\SymfonyRemoteMarketBroker\Class\BrokerFees;
use Wexample\SymfonyRemoteMarketBroker\Class\ListedMarket;
use Wexample\SymfonyRemoteMarketBroker\Class\MarketCandle;
use Wexample\SymfonyRemoteMarketBroker\Enum\FillSide;
use Wexample\SymfonyRemoteMarketBroker\Enum\MarginMode;
use Wexample\SymfonyRemoteMarketBroker\Enum\MarketKind;
use Wexample\SymfonyRemoteMarketBroker\Enum\OrderType;
use Wexample\SymfonyRemoteMarketBroker\Enum\PositionMode;
use Wexample\SymfonyRemoteMarketBroker\Enum\TransferDirection;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerException;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerNotConfiguredException;
use Wexample\SymfonyRemoteMarketBroker\Helper\DecimalHelper;
use Wexample\SymfonyRemoteMarketBroker\Interface\AccountBalanceReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\CandleReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\CapabilityReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\FeeReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\FillReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\MarketListReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\PriceReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\TransferReaderInterface;

/**
 * A Kraken spot account. Its markets and their prices are public and read
 * without a key: its cryptos, and its tokenised shares and funds (`NVDAx/USD`),
 * each named as its websocket names it (`XBT/USD`), its base and quote as
 * everyone else writes them (`BTC`, `DOGE`). Their bars too, of its last 720
 * of a width only.
 *
 * With a key, the account is read: its worth is Kraken's own equivalent
 * balance in dollars (`TradeBalance`), every asset it holds at Kraken's
 * prices; what is free is its dollars. Its fills are its trades' history, a
 * page after another; its transfers, the deposits and withdrawals of its
 * ledger. Its fees are the account's own tier on a pair
 * (`TradeVolume`), read on a crypto — its API lists no schedule of their own
 * for tokenised shares —; without a key, Kraken's published first tier.
 *
 * What it holds bought outright is in its balance: it has no position to read.
 *
 * A private request is a POST carrying a nonce, signed with the key's private
 * key: HMAC-SHA512 of the path and the SHA-256 of the nonce and the body.
 */
class KrakenBroker extends AbstractHttpBroker implements CapabilityReaderInterface, AccountBalanceReaderInterface, FillReaderInterface, FeeReaderInterface, TransferReaderInterface, PriceReaderInterface, CandleReaderInterface, MarketListReaderInterface
{
    public const string NAME = 'kraken';

    public const string KEY = 'market_broker_kraken';

    public const string DEFAULT_URL = 'https://api.kraken.com';

    /** What its worth is counted in, as Kraken names the dollar. */
    private const string QUOTE = 'USD';

    private const string QUOTE_ASSET = 'ZUSD';

    /** Kraken's own names for two cryptos, and what everyone else calls them. */
    private const array RENAMED = ['XBT' => 'BTC', 'XDG' => 'DOGE'];

    /** The classes of asset its pairs are listed by: asked one at a time. */
    private const array ASSET_CLASSES = ['currency' => MarketKind::Spot, 'tokenized_asset' => MarketKind::Stock];

    /** The kinds of market it sells, and the pair its fees are read on. */
    private const array FEE_KINDS = ['spot', 'stock'];

    private const string FEE_REFERENCE = 'XBTUSD';

    /** The class a tokenised share is asked by: its base ends as Kraken names them (`NVDAx`, `NVDASPV`). */
    private const string TOKENISED_CLASS = 'tokenized_asset';

    private const string TOKENISED_BASE = '/(x|SPV)$/';

    /** Kraken's published first tier, charged an account whose key is absent. */
    private const float PUBLISHED_MAKER = 0.0025;

    private const float PUBLISHED_TAKER = 0.004;

    /** The trades a page of the history holds. */
    private const int FILLS_PAGE = 50;

    /** The ledger's entries that cross the account's edge, asked together. */
    private const string TRANSFER_TYPES = 'deposit,withdrawal';

    /** Each width of a bar, in seconds, and the interval Kraken asks it by, in minutes. */
    private const array INTERVALS = [60 => 1, 300 => 5, 900 => 15, 3600 => 60, 14400 => 240, 86400 => 1440, 604800 => 10080];

    /** What each of the values of a bar Kraken answers is, in its order. */
    private const array CANDLE_FIELDS = ['time', 'open', 'high', 'low', 'close', 'vwap', 'volume', 'count'];

    public function __construct(
        HttpClientInterface $httpClient,
        private readonly string $url = self::DEFAULT_URL,
        private readonly ?string $apiKey = null,
        private readonly ?string $apiSecret = null,
        ClientOptions $options = new ClientOptions(),
    ) {
        parent::__construct($httpClient, $options);
    }

    public function getName(): string
    {
        return self::NAME;
    }

    public function getKey(): string
    {
        return self::KEY;
    }

    public function getLabel(): string
    {
        return 'Kraken account';
    }

    /**
     * Spot alone, bought outright: nothing sold short, nothing lent.
     */
    public function readCapabilities(): BrokerCapabilities
    {
        return new BrokerCapabilities(
            canShort: false,
            positionModes: [PositionMode::Net],
            maxLeverage: 1,
            marginModes: [MarginMode::Cash],
            orderTypes: [OrderType::Market, OrderType::Limit, OrderType::StopMarket, OrderType::StopLimit],
        );
    }

    protected function probe(): RemoteStatus
    {
        $this->signed('/0/private/Balance');

        return RemoteStatus::up();
    }

    protected function getUnconfiguredReason(): ?string
    {
        return '' === (string) $this->apiKey || '' === (string) $this->apiSecret
            ? 'No Kraken API key or private key: markets and prices only.'
            : null;
    }

    /**
     * Sent as headers only; named for an answer that would quote them.
     */
    protected function getSecrets(): array
    {
        return [$this->apiKey, $this->apiSecret];
    }

    protected function getTitle(): string
    {
        return 'Kraken';
    }

    public function readBalance(): AccountBalance
    {
        $worth = $this->signed('/0/private/TradeBalance', ['asset' => self::QUOTE_ASSET]);
        $held = $this->signed('/0/private/Balance');

        return new AccountBalance(
            (string) ($worth['eb'] ?? throw new BrokerException('Kraken answered no balance.')),
            self::QUOTE,
            (string) ($held[self::QUOTE_ASSET] ?? '0'),
            new DateTimeImmutable(),
            ['assets' => array_keys(array_filter($held, static fn (mixed $amount): bool => (float) $amount > 0))],
        );
    }

    public function readFills(
        DateTimeInterface $from,
        ?DateTimeInterface $to = null
    ): iterable {
        $fills = [];
        $offset = 0;
        do {
            $page = $this->signed('/0/private/TradesHistory', array_filter([
                'start' => $from->getTimestamp(),
                'end' => $to?->getTimestamp(),
                'ofs' => $offset,
            ], static fn (mixed $value): bool => null !== $value));
            $trades = $page['trades'] ?? [];
            foreach ($trades as $id => $trade) {
                $fills[] = new AccountFill(
                    (string) $id,
                    (string) $trade['pair'],
                    'sell' === $trade['type'] ? FillSide::Sell : FillSide::Buy,
                    (string) $trade['vol'],
                    (string) $trade['price'],
                    (string) ($trade['fee'] ?? '0'),
                    self::QUOTE,
                    DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', (float) $trade['time'])),
                    isset($trade['ordertxid']) ? (string) $trade['ordertxid'] : null,
                    null,
                    $trade,
                );
            }
            $offset += count($trades);
        } while (self::FILLS_PAGE === count($trades) && $offset < (int) ($page['count'] ?? 0));
        usort($fills, static fn (AccountFill $first, AccountFill $second): int => $first->dateExecuted <=> $second->dateExecuted);

        return $fills;
    }

    /**
     * The ledger's deposits and withdrawals (`Ledgers`), fifty entries a page,
     * followed by its cursor — the offset it was read by before is
     * deprecated —; its asset named as everyone else writes it (`ZEUR` is
     * `EUR`, `XXBT` is `BTC`), by the public list of its assets.
     *
     * Its amount is the entry's without its sign, which tells which way it
     * went; its fee, the entry's own, booked beside it. Entries of one `refid` and asset that
     * cancel out — a withdrawal refused and booked back — are left out: the
     * ledger's documentation does not describe such a pair, but it moved
     * nothing.
     *
     * Its `transfer` entries are not read. Most move money inside the account:
     * between its spot and its staking or Earn balances (`spottostaking`,
     * `stakingfromspot`, Earn's allocations), which its `Balance` lists as
     * `.S`, `.M`, `.F` or `.B` assets. The few that leave it — to its futures
     * wallet (`spottofutures`), to another Kraken account
     * (`useraccounttransfer`, `transferpeertopeer`) — are not read either, for
     * now. Nor a trade, a margin entry, a reward or a dividend: money made,
     * not brought.
     *
     * No chain transaction nor address: they are in `DepositStatus` and
     * `WithdrawStatus`, deprecated and of recent ones only, whose `refid` is
     * not documented as the ledger's.
     */
    public function readTransfers(
        DateTimeInterface $from,
        ?DateTimeInterface $to = null
    ): iterable {
        $entries = [];
        $cursor = null;
        do {
            $page = $this->signed('/0/private/Ledgers', array_filter([
                'type' => self::TRANSFER_TYPES,
                // `start` is exclusive, `end` inclusive.
                'start' => $from->getTimestamp() - 1,
                'end' => $to?->getTimestamp(),
                'with_cursor' => 'true',
                'cursor' => $cursor,
            ], static fn (mixed $value): bool => null !== $value));
            foreach ($page['ledger'] ?? [] as $id => $entry) {
                $entries[(string) $id] = $entry;
            }
            $cursor = $page['cursor']['next'] ?? null;
        } while (null !== $cursor && '' !== $cursor);

        $first = (float) $from->format('U.u');
        $last = null === $to ? INF : (float) $to->format('U.u');
        $entries = array_filter($entries, static fn (array $entry): bool => (float) $entry['time'] >= $first && (float) $entry['time'] <= $last);
        $key = static fn (array $entry): string => $entry['refid'].' '.$entry['asset'];
        $net = [];
        foreach ($entries as $entry) {
            $net[$key($entry)] = ($net[$key($entry)] ?? 0.0) + (float) $entry['amount'];
        }
        $entries = array_filter($entries, static fn (array $entry): bool => 0.0 !== $net[$key($entry)]);
        if (! $entries) {
            return [];
        }

        $codes = $this->assetCodes();
        $transfers = [];
        foreach ($entries as $id => $entry) {
            $amount = (string) $entry['amount'];
            $transfers[] = new AccountTransfer(
                (string) $id,
                str_starts_with($amount, '-') ? TransferDirection::Out : TransferDirection::In,
                ltrim($amount, '-'),
                $codes[$entry['asset']] ?? self::RENAMED[$entry['asset']] ?? (string) $entry['asset'],
                DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', (float) $entry['time'])),
                (string) ($entry['fee'] ?? '0'),
                null,
                null,
                $entry,
            );
        }
        usort($transfers, static fn (AccountTransfer $first, AccountTransfer $second): int => $first->occurredAt <=> $second->occurredAt);

        return $transfers;
    }

    public function readFees(MarketKind $kind): BrokerFees
    {
        if (! in_array($kind->value, self::FEE_KINDS, true)) {
            throw new BrokerException(sprintf('Kraken sells cryptos and tokenised shares outright, not %s markets.', $kind->value));
        }
        if (! $this->isConfigured()) {
            return new BrokerFees(self::PUBLISHED_MAKER, self::PUBLISHED_TAKER, self::QUOTE);
        }
        $volume = $this->signed('/0/private/TradeVolume', ['pair' => self::FEE_REFERENCE]);
        // Kraken says them in percent, by the pair's own name.
        $taker = current($volume['fees'] ?? [])['fee'] ?? null;
        $maker = current($volume['fees_maker'] ?? [])['fee'] ?? $taker;

        return null === $taker
            ? new BrokerFees(self::PUBLISHED_MAKER, self::PUBLISHED_TAKER, self::QUOTE)
            : new BrokerFees((float) $maker / 100, (float) $taker / 100, self::QUOTE);
    }

    public function readPrice(string $symbol): string
    {
        $ticker = current($this->public('/0/public/Ticker', $this->pairQuery($symbol)));

        return (string) ($ticker['c'][0] ?? throw new BrokerException(sprintf('Kraken has no market %s.', $symbol)));
    }

    /**
     * The market's bars (`OHLC`), public: asked from `from` on, at the
     * interval in minutes its width is — none for the widths outside
     * `SECONDS`, though Kraken has 30 minutes and 15 days too —, kept those
     * opened in [from, to]. Its volume is in the base asset; its average price
     * (`vwap`) and its trades' count are in its `data`.
     *
     * Kraken keeps only the last 720 bars of a width, whatever is asked, plus
     * the one still open: twelve hours of minutes, five days of five minutes,
     * a month of hours, two years of days. A window older than that comes back
     * short, or empty.
     */
    public function readCandles(
        string $symbol,
        int $seconds,
        DateTimeInterface $from,
        ?DateTimeInterface $to = null
    ): array {
        $interval = self::INTERVALS[$seconds] ?? throw new BrokerException(sprintf('Kraken has no bars %d seconds wide.', $seconds));
        $result = $this->public('/0/public/OHLC', $this->pairQuery($symbol) + [
            'interval' => $interval,
            // Those that open at `since` or after.
            'since' => $from->getTimestamp(),
        ]);
        // By the pair's own name (`XXBTZUSD`), beside the cursor.
        unset($result['last']);
        $rows = current($result) ?: [];

        $first = (float) $from->format('U.u');
        $last = null === $to ? INF : (float) $to->format('U.u');
        $candles = [];
        foreach ($rows as $row) {
            $bar = array_combine(self::CANDLE_FIELDS, array_slice(array_pad($row, 8, null), 0, 8));
            if ($bar['time'] < $first || $bar['time'] > $last) {
                continue;
            }
            $candles[] = new MarketCandle(
                new DateTimeImmutable('@'.(int) $bar['time']),
                $seconds,
                (string) $bar['open'],
                (string) $bar['high'],
                (string) $bar['low'],
                (string) $bar['close'],
                null === $bar['volume'] ? null : (string) $bar['volume'],
                $bar,
            );
        }
        usort($candles, static fn (MarketCandle $first, MarketCandle $second): int => $first->openedAt <=> $second->openedAt);

        return $candles;
    }

    public function readMarkets(): array
    {
        $markets = [];
        foreach (self::ASSET_CLASSES as $class => $kind) {
            foreach ($this->public('/0/public/AssetPairs', ['aclass_base' => $class]) as $pair) {
                if ('online' !== ($pair['status'] ?? 'online') || ! isset($pair['wsname'])) {
                    continue;
                }
                [$base, $quote] = array_pad(explode('/', (string) $pair['wsname']), 2, '');
                $leverage = $pair['leverage_buy'] ?? [];
                $markets[] = new ListedMarket(
                    $pair['wsname'],
                    self::RENAMED[$base] ?? $base,
                    self::RENAMED[$quote] ?? $quote,
                    $kind,
                    isset($pair['costmin']) ? (string) $pair['costmin'] : null,
                    isset($pair['ordermin']) ? (string) $pair['ordermin'] : null,
                    isset($pair['lot_decimals']) ? DecimalHelper::fromFloat(10 ** -(int) $pair['lot_decimals']) : null,
                    isset($pair['tick_size']) ? (string) $pair['tick_size'] : null,
                    $leverage ? (float) max($leverage) : null,
                    $pair,
                );
            }
        }

        return $markets;
    }

    /**
     * How a market is asked by on its public endpoints: by its websocket name
     * or its other one (`XBT/USD`, `XBTUSD`), its slash taken out; a
     * tokenised share by its class too (`AAPLx/USD`), without which Kraken
     * does not find it.
     *
     * @return array<string, string>
     */
    private function pairQuery(string $symbol): array
    {
        [$base] = explode('/', $symbol);
        $query = ['pair' => str_replace('/', '', $symbol)];
        if (str_contains($symbol, '/') && 1 === preg_match(self::TOKENISED_BASE, $base)) {
            $query['asset_class'] = self::TOKENISED_CLASS;
        }

        return $query;
    }

    /**
     * Each asset's Kraken name and what everyone else calls it: its own
     * other name (`ZUSD` is `USD`, `XXBT` is `XBT`), renamed as elsewhere.
     *
     * @return array<string, string>
     */
    private function assetCodes(): array
    {
        $codes = [];
        foreach ($this->public('/0/public/Assets') as $name => $asset) {
            $code = (string) ($asset['altname'] ?? $name);
            $codes[(string) $name] = self::RENAMED[$code] ?? $code;
        }

        return $codes;
    }

    /**
     * The `result` of a public GET.
     *
     * @param array<string, scalar> $query
     *
     * @return array<mixed>
     *
     * @throws BrokerException out of reach, or refused
     */
    private function public(
        string $path,
        array $query = []
    ): array {
        return $this->ask('GET', $path, ['query' => $query]);
    }

    /**
     * The `result` of a private POST, signed with the key's private key.
     *
     * @param array<string, scalar> $body
     *
     * @return array<mixed>
     *
     * @throws BrokerException unconfigured, out of reach, or refused
     */
    private function signed(
        string $path,
        array $body = []
    ): array {
        if (! $this->isConfigured()) {
            throw new BrokerNotConfiguredException('Kraken is not configured: an API key and its private key are needed to read the account.');
        }
        $body = ['nonce' => self::nonce()] + $body;
        $text = http_build_query($body);
        $signature = hash_hmac('sha512', $path.hash('sha256', $body['nonce'].$text, true), (string) base64_decode((string) $this->apiSecret, true), true);

        return $this->ask('POST', $path, [
            'body' => $text,
            'headers' => ['API-Key' => (string) $this->apiKey, 'API-Sign' => base64_encode($signature), 'Content-Type' => 'application/x-www-form-urlencoded'],
        ]);
    }

    /**
     * The `result` of an answer; an `error` it names is a refusal, under any status.
     *
     * @param array<string, mixed> $options
     *
     * @return array<mixed>
     */
    private function ask(
        string $method,
        string $path,
        array $options
    ): array {
        return $this->request($method, rtrim($this->url, '/').$path, $options, static function (ResponseInterface $response) use ($path): array {
            $answer = $response->toArray(false);

            if ($answer['error'] ?? []) {
                throw new BrokerException(sprintf('Kraken refused %s: %s', $path, implode(', ', (array) $answer['error'])));
            }

            return $answer['result'] ?? [];
        });
    }

    /**
     * Ever greater from a request to the next, and above any nonce the same key was sent before: the time
     * in nanoseconds — Kraken keeps a key's greatest; one sent in nanoseconds by another client made every
     * one in microseconds too small, and the account unread for days (09/12/2026).
     */
    private static function nonce(): string
    {
        [$fraction, $seconds] = explode(' ', microtime());

        return $seconds.substr($fraction, 2, 6).'000';
    }
}
