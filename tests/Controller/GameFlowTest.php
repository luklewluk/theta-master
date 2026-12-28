<?php

namespace App\Tests\Controller;

use App\Tests\Support\HistoryResponses;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

final class GameFlowTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::mockTime('2027-01-04 18:00:00');
    }

    protected function tearDown(): void
    {
        HistoryResponses::$fail = false;
        parent::tearDown();
    }

    public function testWithoutAGameTheDashboardAsksForANewOne(): void
    {
        $this->client->request('GET', '/');

        self::assertResponseRedirects('/new');
        $this->client->followRedirect();
        self::assertPageTitleSame('New game | Theta Master');
        self::assertSelectorTextSame('h1', 'Theta Master');
        self::assertSelectorExists('footer a[href="https://github.com/luklewluk/theta-master"]');
    }

    public function testALinkToTheGameShowsAPreview(): void
    {
        $crawler = $this->client->request('GET', '/new');

        $meta = static fn (string $property): ?string => $crawler->filter(sprintf('meta[property="%1$s"], meta[name="%1$s"]', $property))->attr('content');
        self::assertSame('Theta Master', $meta('og:title'));
        self::assertNotEmpty($meta('og:description'));
        self::assertSame($meta('og:description'), $meta('description'));
        self::assertStringStartsWith('http://localhost/assets/images/social-card-', $meta('og:image'), 'chat apps need an absolute image URL');
        self::assertSame('summary_large_image', $meta('twitter:card'));
    }

    public function testPlaysAGame(): void
    {
        $this->startGame();
        $crawler = $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.tape-spot', '100.00');
        self::assertSelectorExists('.strip dt[title]:contains("Skew 25Δ RR")');
        self::assertSelectorExists('.strip dt[title]:contains("Convexity 25Δ / 10Δ fly")');
        self::assertStringEndsWith('| Theta Master', $crawler->filter('title')->text());
        $html = (string) $this->client->getResponse()->getContent();
        self::assertLessThan(strpos($html, '<turbo-frame id="chain"'), strpos($html, 'class="sheet portfolio"'), 'the portfolio comes before the chain');
        self::assertSelectorExists('.chain-table [data-action="chain#trade"]');
        self::assertSelectorCount(2, '.chain-table thead th.c-iv', 'IV and Delta can hide to fit a narrow chain');
        self::assertSelectorCount(2, '.chain-table thead th.c-delta');
        self::assertSelectorExists('.chain [data-chain-target="fitNote"][hidden]');
        self::assertSelectorExists('details.charts:not([open]) #chart-price', 'the charts start collapsed: the price chart zooms on the wheel');
        self::assertSelectorTextContains('details.charts > summary', 'Charts');
        self::assertSelectorExists('.desk-main footer a[href="https://github.com/luklewluk/theta-master"]', 'the link stays clear of the order ticket panel');
        self::assertStringStartsWith('/assets/images/logo-', $crawler->filter('link[rel="icon"][type="image/svg+xml"]')->attr('href'));
        self::assertStringStartsWith('/assets/images/favicon-32-', $crawler->filter('link[rel="icon"][type="image/png"][sizes="32x32"]')->attr('href'), 'Safari shows no SVG favicon in its tabs');
        $expiry = $crawler->filter('.expiry')->eq(3)->attr('href');
        parse_str(parse_url($expiry, \PHP_URL_QUERY), $query);

        $legs = $this->json('/api/strategy', ['strategy' => 'iron_condor', 'expiry' => $query['expiry'], 'width' => 1, 'quantity' => 1])['legs'];
        self::assertCount(4, $legs);

        $analysis = $this->json('/api/analyze', ['legs' => $legs]);
        self::assertGreaterThan(0, $analysis['order']['netCash'], 'an iron condor is a credit');
        self::assertNull($analysis['order']['rejection']);
        self::assertCount(4, $analysis['legs']);

        $order = $this->json('/api/order', ['legs' => $legs]);
        self::assertTrue($order['filled']);

        $this->client->request('POST', '/advance', ['mode' => 'day']);
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertSelectorExists('.report');
        self::assertSelectorTextContains('.tape-figures', 'Trading day');

        $contracts = array_column(array_filter($legs, static fn (array $leg): bool => $leg['quantity'] < 0), 'contract');
        $roll = $this->json('/api/roll', ['contracts' => $contracts, 'expiryShift' => 1, 'strikeShift' => 0]);
        self::assertCount(4, $roll['legs']);
        self::assertTrue($this->json('/api/order', ['legs' => $roll['legs']])['filled']);

        $this->client->request('POST', '/advance', ['mode' => 'expiry']);
        self::assertResponseRedirects('/');
        $this->client->request('POST', '/advance', ['mode' => 'week']);
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    public function testChainRowsCarryTheirStrikeForDragging(): void
    {
        $this->startGame();

        $crawler = $this->client->request('GET', '/');

        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) $crawler->filter('.chain-table')->attr('data-expiry'));
        $rows = $crawler->filter('.chain-table tbody tr[data-strike]');
        self::assertGreaterThan(10, $rows->count());
        $rows->each(static function ($row): void {
            self::assertEqualsWithDelta((float) $row->filter('.strike-col')->text(), (float) $row->attr('data-strike'), 1e-9);
        });
    }

    public function testTheDayReportShowsOnceAfterADay(): void
    {
        $this->startGame();
        $this->client->request('POST', '/advance', ['mode' => 'day']);
        $crawler = $this->client->followRedirect();
        self::assertSelectorExists('.report');
        $page = $this->client->getRequest()->getUri();

        $put = $crawler->filter('.quote-bid button')->last()->attr('data-contract');
        self::assertTrue($this->json('/api/order', ['legs' => [['contract' => $put, 'quantity' => -1]]])['filled']);
        // The ticket reloads the page it is on after an order.
        $this->client->request('GET', $page);

        self::assertSelectorTextContains('.notice-ok', 'Order #1');
        self::assertSelectorNotExists('.report', 'the report would read as if the day passed after the order');
    }

    public function testRefusesAnOrderOverBuyingPower(): void
    {
        $this->startGame(['startingCash' => '2000']);
        $crawler = $this->client->request('GET', '/');
        $put = $crawler->filter('.quote-bid button')->last()->attr('data-contract');

        $this->client->jsonRequest('POST', '/api/order', ['legs' => [['contract' => $put, 'quantity' => -50]]]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('buying power', json_decode($this->client->getResponse()->getContent(), true)['message']);
    }

    public function testRejectsInvalidLegs(): void
    {
        $this->startGame();

        foreach (['X|bad', 'P|2027-13-01|100', 'P|2027-01-45|100'] as $contract) {
            $this->client->jsonRequest('POST', '/api/analyze', ['legs' => [['contract' => $contract, 'quantity' => 1]]]);

            self::assertResponseStatusCodeSame(422, $contract);
        }
    }

    public function testLegsThatCancelOutAreAnalysedAndRefused(): void
    {
        $this->startGame();
        $put = $this->client->request('GET', '/')->filter('.quote-bid button')->last()->attr('data-contract');
        $legs = [['contract' => $put, 'quantity' => -1], ['contract' => $put, 'quantity' => 1]];

        $analysis = $this->json('/api/analyze', ['legs' => $legs]);
        self::assertSame('The legs cancel out: there is nothing to trade.', $analysis['order']['rejection']);
        self::assertSame([], $analysis['legs']);
        self::assertNull($analysis['curve']);

        $this->client->jsonRequest('POST', '/api/order', ['legs' => $legs]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('cancel out', json_decode($this->client->getResponse()->getContent(), true)['message']);
    }

    public function testAnOldPageCannotTrade(): void
    {
        $this->startGame();
        $crawler = $this->client->request('GET', '/');
        $call = $crawler->filter('.quote-ask button')->first()->attr('data-contract');
        $round = $crawler->filter('[data-controller="ticket"]')->attr('data-ticket-round-value');
        self::assertSame($round, $crawler->filter('[data-controller="positions"]')->attr('data-positions-round-value'));
        $order = ['legs' => [['contract' => $call, 'quantity' => 1]], 'round' => $round];
        self::assertTrue($this->json('/api/order', $order)['filled']);
        self::assertTrue($this->json('/api/order', $order)['filled'], 'another order on the same day');

        // Another tab moves the game to the next day.
        $this->client->request('POST', '/advance', ['mode' => 'day']);
        $exercise = ['contract' => $call, 'quantity' => 1, 'round' => $round];
        foreach (['/api/order' => $order, '/api/exercise' => $exercise] as $url => $payload) {
            $this->client->jsonRequest('POST', $url, $payload);
            self::assertResponseStatusCodeSame(409);
            self::assertStringContainsString('Reload the page', json_decode($this->client->getResponse()->getContent(), true)['message']);
        }
        $crawler = $this->client->request('GET', '/');
        self::assertSelectorNotExists('.log-list li:contains("Order #3")');

        $order['round'] = $crawler->filter('[data-controller="ticket"]')->attr('data-ticket-round-value');
        self::assertTrue($this->json('/api/order', $order)['filled'], 'the reloaded page can trade');

        $this->startGame();
        $this->client->jsonRequest('POST', '/api/order', ['round' => $round] + $order);
        self::assertResponseStatusCodeSame(409, 'the first day of another game');
    }

    public function testTheWinRateCountsWholeTrades(): void
    {
        $this->startGame();
        $put = $this->client->request('GET', '/')->filter('.quote-bid button')->last()->attr('data-contract');
        $winRate = fn (): string => $this->client->request('GET', '/')->filterXPath('//dt[.="Winning trades"]/following-sibling::dd')->text();

        $this->json('/api/order', ['legs' => [['contract' => $put, 'quantity' => -2]]]);
        $this->json('/api/order', ['legs' => [['contract' => $put, 'quantity' => 1]]]);
        self::assertSame('– of 0', $winRate(), 'one contract is still open');

        $this->json('/api/order', ['legs' => [['contract' => $put, 'quantity' => 1]]]);
        self::assertSame('0% of 1', $winRate(), 'the spread and the commissions are lost');
    }

    public function testNewGameShowsTheStockAndThePlanAndFoldsTheRest(): void
    {
        $crawler = $this->client->request('GET', '/new');

        $advanced = $crawler->filter('.setup-form details.setup-advanced');
        self::assertCount(1, $advanced);
        self::assertNull($advanced->attr('open'), 'folded');
        $upFront = $crawler->filter('.setup-form select, .setup-form input')->reduce(static fn (Crawler $field): bool => null === $field->closest('details'));
        self::assertSame(['market', 'goal', 'direction'], $upFront->each(static fn (Crawler $field): ?string => $field->attr('name')));
        self::assertCount(1, $advanced->filter('input[name="startingCash"]'));
        self::assertCount(1, $advanced->filter('input[name="seed"]'));
        self::assertNull($advanced->filter('input[type="checkbox"][name="cashInterest"]')->attr('checked'), 'cash earns no interest by default');
    }

    public function testCashInterestCanBeTurnedOff(): void
    {
        $this->startGame(['cashInterest' => '0']);

        $this->client->request('POST', '/advance', ['mode' => 'week']);
        $crawler = $this->client->followRedirect();

        self::assertSame('$0.00', $crawler->filterXPath('//dt[.="Interest and dividends"]/following-sibling::dd')->text());
    }

    public function testNewGameReplacesTheCurrentOne(): void
    {
        $this->startGame(['seed' => '1']);
        $first = $this->client->request('GET', '/')->filter('.tape-ticker')->text();
        $this->startGame(['seed' => '2', 'startingPrice' => '50']);

        $crawler = $this->client->request('GET', '/');
        self::assertSelectorTextContains('.tape-spot', '50.00');
        self::assertNotSame('', $first);
        self::assertCount(1, $crawler->filter('.log-list li'), 'only the new game is in the log');
    }

    public function testTheOrderTicketIsAPanelOnTheRightThatRemembersWhenItIsHidden(): void
    {
        $this->startGame();
        $crawler = $this->client->request('GET', '/');
        self::assertSelectorExists('.dock:not(.is-closed) #ticket-panel .ticket');
        self::assertSelectorNotExists('.workspace-side');
        self::assertSame('true', $crawler->filter('.dock-rail')->attr('aria-expanded'));
        self::assertSame('ticket-panel', $crawler->filter('.dock-rail')->attr('aria-controls'));

        $this->client->getCookieJar()->set(new Cookie('ticket_panel', 'closed'));
        $crawler = $this->client->request('GET', '/');
        self::assertSelectorExists('.dock.is-closed .ticket');
        self::assertSame('false', $crawler->filter('.dock-rail')->attr('aria-expanded'));
        self::assertSame('Show order ticket', $crawler->filter('.dock-rail')->attr('aria-label'));
    }

    public function testTheCoachFollowsThePlan(): void
    {
        $this->startGame(['goal' => 'acquire', 'direction' => 'bullish', 'targetDelta' => '0.4']);
        $crawler = $this->client->request('GET', '/');
        self::assertSelectorExists('.coach-head .flag');
        self::assertSame('Portfolio', $crawler->filter('.advice-title')->first()->text());
        self::assertSame('On track', $crawler->filter('.advice .flag')->first()->text());
        self::assertSame('acquire', $crawler->filter('.coach-plan select[name="goal"] option[selected]')->attr('value'));
        self::assertSame('0.4', $crawler->filter('.coach-plan input[name="targetDelta"]')->attr('value'));

        $idea = $crawler->filter('.advice [data-action="coach#load"]')->last();
        $order = $this->json('/api/order', ['legs' => json_decode((string) $idea->attr('data-legs'), true)]);
        self::assertTrue($order['filled'], 'a suggestion is a valid order');
        $crawler = $this->client->request('GET', '/');
        self::assertCount($crawler->filter('.positions-table tbody tr')->count(), $crawler->filter('.positions-table .dot'), 'one flag per position');

        $this->client->request('POST', '/plan', ['goal' => 'income', 'direction' => 'neutral', 'targetDelta' => '']);
        self::assertResponseRedirects('/');
        $crawler = $this->client->followRedirect();
        self::assertSame('income', $crawler->filter('.coach-plan select[name="goal"] option[selected]')->attr('value'));
        self::assertSame('0.16', $crawler->filter('.coach-plan input[name="targetDelta"]')->attr('placeholder'));

        $this->client->request('POST', '/plan', ['goal' => 'income', 'direction' => 'neutral', 'targetDelta' => '0.9']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testTheGoalLabelShowsTheDeltaOfTheDirection(): void
    {
        $this->startGame(['goal' => 'acquire', 'direction' => 'bearish']);
        $crawler = $this->client->request('GET', '/');

        self::assertSame('Get the stock cheaper (0.30Δ)', $crawler->filter('.coach-plan option[value="acquire"]')->text());
        self::assertSame('0.30', $crawler->filter('.coach-plan input[name="targetDelta"]')->attr('placeholder'));
        self::assertSame(['neutral' => '0.45', 'bullish' => '0.45', 'bearish' => '0.30'], json_decode($crawler->filter('.coach-plan option[value="acquire"]')->attr('data-deltas'), true));
    }

    public function testHistoricalGameHidesTheStockUntilItEnds(): void
    {
        $this->startGame(['market' => 'historical', 'startingPrice' => '']);
        $this->client->request('POST', '/advance', ['mode' => 'week']);
        $active = (string) $this->client->request('GET', '/')->html();
        self::assertSelectorNotExists('.notice-reveal');
        self::assertSelectorTextContains('.log-list', 'a real stock and period');

        $this->client->request('POST', '/end');
        self::assertResponseRedirects('/');
        $crawler = $this->client->followRedirect();

        self::assertSelectorTextContains('.notice-info', 'The game is over after 5 trading days');
        self::assertSelectorNotExists('.tape-actions [formaction="/end"]');
        $name = $crawler->filter('.reveal-name')->getNode(0)->firstChild->textContent;
        $symbol = $crawler->filter('.reveal-symbol')->text();
        self::assertContains(trim($name), \App\History\Universe::SYMBOLS);
        self::assertMatchesRegularExpression('/New game: [A-Za-z]+ '.preg_quote(\App\History\Universe::SECTORS[$symbol], '/').'/', $active, 'the fictional name has the sector of the real stock');
        self::assertStringNotContainsString(trim($name), $active);
        self::assertStringNotContainsString('('.$symbol.')', $active);
        $dates = json_decode((string) $crawler->filter('[data-chart-kind-value="price"]')->attr('data-chart-data-value'), true)['dates'];
        self::assertLessThan('2010', end($dates), 'the price chart shows the real dates');
        self::assertStringNotContainsString(end($dates), $active);
    }

    public function testTheStressTestPanelStartsAndCancelsACrash(): void
    {
        $this->startGame();
        $this->client->request('GET', '/');
        $this->client->submitForm('Start a 2020 crash');
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.stress', 'The crash starts on the next trading day.');

        $this->client->submitForm('Cancel');
        $this->client->followRedirect();
        $this->client->submitForm('Start a 2020 crash');
        $this->client->request('POST', '/advance', ['mode' => 'week']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.stress', 'Crash day 5 of 23.');
        self::assertSelectorNotExists('.stress button');
        self::assertSelectorTextContains('.report', 'Stress test: the crash of 2020 starts.');

        $this->client->request('POST', '/stress', ['action' => 'other']);
        self::assertResponseStatusCodeSame(422);

        $this->client->request('POST', '/end');
        $this->client->followRedirect();
        self::assertSelectorNotExists('.stress');
    }

    public function testTheSetupHasNoNotesAboutTheMarketModel(): void
    {
        $this->client->request('GET', '/new');

        self::assertSelectorTextNotContains('main', 'The option chain is modelled');
        self::assertSelectorTextNotContains('main', 'Hidden from you and drawn at random');
    }

    public function testTheSetupSaysHowTheRealStocksWereChosen(): void
    {
        $crawler = $this->client->request('GET', '/new');

        self::assertStringContainsString('companies that are large today', $crawler->filter('[data-setup-target="historicalOnly"]')->text());
    }

    public function testHistoricalGameReportsAFailedDownload(): void
    {
        HistoryResponses::$fail = true;

        $this->client->request('POST', '/new', ['market' => 'historical', 'startingCash' => '100000', 'seed' => '7']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.setup-error', 'Could not download the data');
        self::assertSelectorExists('select[name="market"] option[value="historical"][selected]');
    }

    /**
     * @param array<string, string> $overrides
     */
    private function startGame(array $overrides = []): void
    {
        $this->client->request('POST', '/new', $overrides + [
            'startingCash' => '100000',
            'startingPrice' => '100',
            'commissionPerContract' => '0.65',
            'commissionPerShare' => '0',
            'gameLength' => '',
            'volatility' => 'medium',
            'riskFreeRate' => '4',
            'dividendYield' => '1',
            'spread' => 'normal',
            'earnings' => '1',
            'cashInterest' => '1',
            'seed' => '7',
        ]);
        self::assertResponseRedirects('/');
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function json(string $url, array $payload): array
    {
        $this->client->jsonRequest('POST', $url, $payload);
        self::assertResponseIsSuccessful(sprintf('%s: %s', $url, $this->client->getResponse()->getContent()));

        return json_decode($this->client->getResponse()->getContent(), true);
    }
}
