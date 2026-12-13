<?php

namespace Wexample\SymfonyRemoteMarketBrokerKraken\Service;

use DateTimeImmutable;
use DateTimeInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Wexample\PhpRemote\Class\RemoteStatus;
use Wexample\PhpRemote\Interface\RemoteInterface;
use Wexample\SymfonyRemoteMarketBroker\Class\AccountBalance;
use Wexample\SymfonyRemoteMarketBroker\Class\AccountFill;
use Wexample\SymfonyRemoteMarketBroker\Class\BrokerCapabilities;
use Wexample\SymfonyRemoteMarketBroker\Class\BrokerFees;
use Wexample\SymfonyRemoteMarketBroker\Class\ListedMarket;
use Wexample\SymfonyRemoteMarketBroker\Enum\FillSide;
use Wexample\SymfonyRemoteMarketBroker\Enum\MarginMode;
use Wexample\SymfonyRemoteMarketBroker\Enum\MarketKind;
use Wexample\SymfonyRemoteMarketBroker\Enum\OrderType;
use Wexample\SymfonyRemoteMarketBroker\Enum\PositionMode;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerException;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerNotConfiguredException;
use Wexample\SymfonyRemoteMarketBroker\Helper\DecimalHelper;
use Wexample\SymfonyRemoteMarketBroker\Interface\AccountBalanceReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\CapabilityReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\FeeReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\FillReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\MarketListReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\PriceReaderInterface;

/**
 * A Kraken spot account. Its markets and their prices are public and read
 * without a key: its cryptos, and its tokenised shares and funds (`NVDAx/USD`),
 * each named as its websocket names it (`XBT/USD`), its base and quote as
 * everyone else writes them (`BTC`, `DOGE`).
 *
 * With a key, the account is read: its worth is Kraken's own equivalent
 * balance in dollars (`TradeBalance`), every asset it holds at Kraken's
 * prices; what is free is its dollars. Its fills are its trades' history, a
 * page after another. Its fees are the account's own tier on a pair
 * (`TradeVolume`), read on a crypto — its API lists no schedule of their own
 * for tokenised shares —; without a key, Kraken's published first tier.
 *
 * What it holds bought outright is in its balance: it has no position to read.
 *
 * A private request is a POST carrying a nonce, signed with the key's private
 * key: HMAC-SHA512 of the path and the SHA-256 of the nonce and the body.
 */
class KrakenBroker implements CapabilityReaderInterface, AccountBalanceReaderInterface, FillReaderInterface, FeeReaderInterface, PriceReaderInterface, MarketListReaderInterface, RemoteInterface
{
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

    public function __construct(
        private readonly ?HttpClientInterface $httpClient = null,
        private readonly string $url = self::DEFAULT_URL,
        private readonly ?string $apiKey = null,
        private readonly ?string $apiSecret = null,
    ) {
    }

    public function getName(): string
    {
        return 'kraken';
    }

    public function getKey(): string
    {
        return 'market_broker_kraken';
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

    public function checkStatus(): RemoteStatus
    {
        if (! $this->isConfigured()) {
            return RemoteStatus::unconfigured('No Kraken API key or private key: markets and prices only.');
        }
        $this->signed('/0/private/Balance');

        return RemoteStatus::up();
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
        // Asked by the pair's websocket name or its other one: `XBT/USD`, `XBTUSD`.
        [$base] = explode('/', $symbol);
        $query = ['pair' => str_replace('/', '', $symbol)];
        if (str_contains($symbol, '/') && 1 === preg_match(self::TOKENISED_BASE, $base)) {
            $query['asset_class'] = self::TOKENISED_CLASS;
        }
        $ticker = current($this->public('/0/public/Ticker', $query));

        return (string) ($ticker['c'][0] ?? throw new BrokerException(sprintf('Kraken has no market %s.', $symbol)));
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
        return $this->request('GET', $path, ['query' => $query]);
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

        return $this->request('POST', $path, [
            'body' => $text,
            'headers' => ['API-Key' => (string) $this->apiKey, 'API-Sign' => base64_encode($signature), 'Content-Type' => 'application/x-www-form-urlencoded'],
        ]);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<mixed>
     */
    private function request(
        string $method,
        string $path,
        array $options
    ): array {
        if (null === $this->httpClient) {
            throw new BrokerException('Kraken cannot be asked: no HTTP client.');
        }

        try {
            $answer = $this->httpClient->request($method, rtrim($this->url, '/').$path, $options)->toArray(false);
        } catch (ExceptionInterface $exception) {
            throw new BrokerException('Kraken is out of reach: '.$exception->getMessage(), 0, $exception);
        }
        if ($answer['error'] ?? []) {
            throw new BrokerException(sprintf('Kraken refused %s: %s', $path, implode(', ', (array) $answer['error'])));
        }

        return $answer['result'] ?? [];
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

    private function isConfigured(): bool
    {
        return null !== $this->httpClient && '' !== (string) $this->apiKey && '' !== (string) $this->apiSecret;
    }
}
