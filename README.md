<img src="assets/images/logo.svg" width="72" alt="">

# Theta Master

Theta Master is a browser game to practise options trading strategies. One round is one trading day. You trade American options on a made-up stock, or on a replay of a real stock whose name stays hidden until the game ends. A coach reviews each trade and suggests what to do next.

Play it at **https://thetamaster.coderoll.cc**. The game needs no account.

![The option chain with an iron condor loaded in the order ticket](docs/screenshot.png)

## Features

- **Two kinds of market.** The simulated market has volatility regimes, jumps and earnings reports. The historical market replays one of 42 large US stocks and funds, from about 2008 to today, with real daily prices on a shifted calendar. The stock gets a made-up name in its real sector, such as "Technologies" or "Restaurants", and "End game" shows which stock it was. A stock that starts below $50 has all its prices multiplied by 10, 100 or 1000.
- **American options with every greek**, from delta to ultima. Prices follow a volatility smile with skew, and a term structure in contango or backwardation.
- **Option chain** with weekly and monthly expiries. Click a bid to sell or an ask to buy. Drag a leg to another strike. Pick the greek columns you want.
- **Order ticket** for orders with several legs, typed in or built from 38 strategies (spreads, straddles, strangles, iron condors, butterflies, calendars, collars...). It shows the net price, margin, maximum profit and loss, breakevens, probability of profit and a payoff chart.
- **Risk-based margin**, early assignment, exercise at expiry, a margin call when the requirement is above net liquidation, and liquidation if the call is not met.
- **Coach.** Each trade and the whole portfolio get a green, yellow or red flag. Suggestions come in aggressive, neutral and defensive versions, and each one loads into the order ticket. The rules follow common habits for selling premium: open at about 45 days, take profit at 50%, manage at 21 days, roll for a credit and never for a debit, and keep buying power usage in line with implied volatility. When one side of a strangle is tested, it rolls the other side closer: halfway while the tested side is out of the money, then to a straddle, or past it to an inverted strangle when the credit covers the width. When implied volatility is high, a neutral plan also gets a short straddle and an iron butterfly; a bullish or bearish plan gets a broken wing butterfly. When implied volatility is low, it suggests a calendar spread instead of selling cheap premium, and a debit spread for a bullish or bearish plan. Once you hold the shares you wanted, it suggests a covered strangle. You set the goal (income, balanced or getting the stock cheaper), the target delta and the direction (neutral, bullish or bearish). To get the stock cheaper without a bullish view, the ideas add a call above the cash-secured put (a strangle, or a jade lizard with no upside risk), and a put ratio spread that buys the stock lower if it falls. A bearish income plan also gets a reverse jade lizard, with no downside risk.
- **Stress test.** One button repeats the crash of 2020 on your stock, from the next trading day. The stock makes the daily moves of SPY from 20 February to 23 March 2020 (down 34%), and implied volatility rises as the VIX did. The game then continues from the crash price.
- **Charts** for price and volatility, the term structure, portfolio risk across prices and dates, and the account.
- **Game settings:** the new game screen asks for the stock, the goal and the direction. Advanced settings, folded by default: starting cash, commissions, game length, stock price, volatility, interest rate, dividend yield, bid/ask spread, earnings, interest on cash (off by default) and a seed to replay the same market.

## How to play

1. Open the app and start a new game. The defaults give a simulated stock and $100,000.
2. Click a bid in the option chain to sell, or an ask to buy. The leg goes to the order ticket on the right. Check the price and the risk, then press "Send order".
3. Move time forward with "Next day", "+1 week" or "To next expiry". Each day the market moves, options decay, and expiring options are exercised or assigned.
4. Read the coach above the portfolio. A yellow or red flag comes with suggestions that you can load into the ticket.
5. "End game" finishes the game. In a historical game it shows the real stock and dates.

Keyboard shortcuts: N for next day, W for +1 week, E for next expiry, T to show or hide the order ticket.

## Requirements

- PHP 8.5 or later
- Composer
- The [Symfony CLI](https://symfony.com/download) (optional)

The app has no database. The game is stored in the session, which lasts 30 days.

## Install and run

```bash
git clone https://github.com/luklewluk/theta-master.git
cd theta-master
composer install
```

`composer install` also downloads the JavaScript packages (`importmap:install`).

Start a web server with the Symfony CLI:

```bash
symfony serve -d
```

Or with the PHP built-in server:

```bash
php -S 127.0.0.1:8000 -t public
```

Then open the URL that the command prints, for example http://127.0.0.1:8000.

## Tests

```bash
php bin/phpunit
```

The tests of historical games use fake market data (`tests/Support/HistoryResponses.php`), so they need no network.

## Deployment

GitHub Actions runs the tests on every push and pull request. After the tests pass on `master`, the workflow deploys the app to a server with nginx and PHP-FPM, using [Deployer](https://deployer.org) (`deploy.php`). The server details are secrets of the GitHub Environment `deployment`, and the repository variable `DEPLOY_ENABLED` switches deployment on.

The server's firewall closes port 22 to the internet. The deploy job adds a firewall rule for the runner's IP before Deployer connects, and removes it afterwards, even when the deployment fails. The job calls the firewall API with two more secrets of the Environment `deployment`: `FIREWALL_RULES_URL`, the URL of the firewall's rules endpoint, and `FIREWALL_TOKEN`, an API token that can only read and update firewalls.

## Market data for historical games

- Daily prices come from the Yahoo Finance chart endpoint. This endpoint is not an official API and can change.
- The volatility surface comes from Cboe index history: VIX9D, VIX, VIX3M, VIX6M and VIX1Y for the term structure, SKEW for the skew and VVIX for the smile. The levels are scaled to the stock with its own historical volatility.
- Downloaded data is cached for 7 days. When a new download fails, the app uses the last copy, for up to 60 days.

Limits:

- The 42 stocks and funds are large today. Companies that failed are missing: Yahoo Finance has almost no data for delisted companies. Selling puts therefore looks safer in the game than it was.
- Implied volatility does not rise before earnings or drop after them in historical games.
- The game calendar has no market holidays.
- Long-dated implied volatility can be high for stocks with large jumps.

## How it works

- American option prices use the Bjerksund-Stensland (2002) approximation. The greeks come from finite differences.
- The smile is an SSVI surface: the skew and the curvature come from the market state.
- The simulated market is a Heston model with jumps and volatility regimes.
- Historical games fit the term structure to the Cboe indexes on each day.
- A stress test adds the rise of the index's implied variance in 2020 to the stock's own. In a historical game the crash replaces the real days, and later real returns continue from the crash price while volatility goes back to its real level over 20 days.

## Project layout

| Path | Contents |
|---|---|
| `src/Pricing` | Option pricing and greeks |
| `src/Market` | Market simulation, volatility surface, quotes and calendar |
| `src/Trading` | Contracts, orders, portfolio, margin, settlement and strategies |
| `src/Game` | Game state, settings, engine and dashboard data |
| `src/Coach` | Trade grouping, flags and suggestions |
| `src/History` | Historical data download, cache and scenarios |
| `src/Controller` | Pages and the JSON API used by the order ticket |
| `assets/controllers` | Stimulus controllers for the chain, ticket, charts and panels |
| `templates/game` | Twig templates of the dashboard |

## Disclaimer

Theta Master is an educational game. It is not investment advice. Prices, models and market data can be wrong.

## License

MIT. See [LICENSE](LICENSE).
