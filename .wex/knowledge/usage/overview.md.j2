## Configuration

```yaml
wexample_symfony_remote_market_broker_kraken:
    api_key: '%env(KRAKEN_API_KEY)%'
    api_secret: '%env(KRAKEN_API_SECRET)%'   # its private key, as Kraken gives it (base64)
    url: 'https://api.kraken.com'            # the default
```

The key defaults to the `KRAKEN_API_KEY` and `KRAKEN_API_SECRET` environment variables. Without it the account reads Unconfigured and is not read — every reading of it throws `BrokerNotConfiguredException`, a `BrokerException` —; markets, prices and bars are, all the same.

`options` takes php-api's `ClientOptions`, as every remote of symfony-remote does (`timeout`, in seconds). A private request is a POST, never tried again: its nonce is used once.

## What it reads

`KrakenBroker` (named `kraken`, the remote `market_broker_kraken`):

- `readMarkets()`: public — its cryptos and its tokenised shares and funds (`NVDAx/USD`), each named as its websocket names it (`XBT/USD`), its base and quote as everyone else writes them (`BTC`, `DOGE`).
- `readPrice($symbol)` and `readCandles(…)`: public — bars of its last 720 of a width only.
- `readBalance()`: with the key. Its worth is Kraken's own equivalent balance in dollars (`TradeBalance`), every asset it holds at Kraken's prices; what is free is its dollars.
- `readFills($from, $to)`: with the key — its trades' history, a page after another, oldest first.
- `readTransfers($from, $to)`: with the key — the deposits and withdrawals of its ledger.
- `readFees($kind)`: the account's own tier on a pair (`TradeVolume`), read on a crypto; without a key, Kraken's published first tier.
- `readCapabilities()`: spot alone, bought outright — nothing sold short, nothing lent.

What it holds is in its balance: it has no position to read. Its status signs a `Balance` request: up when the key works.
