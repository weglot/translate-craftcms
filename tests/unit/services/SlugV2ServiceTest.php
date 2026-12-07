<?php

declare(strict_types=1);

namespace weglot\craftweglot\tests\unit\services;

use craft\base\Component;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use weglot\craftweglot\helpers\HelperApi;
use weglot\craftweglot\jobs\RefreshWeglotSlugsJob;
use weglot\craftweglot\Plugin;
use weglot\craftweglot\services\LanguageService;
use weglot\craftweglot\services\OptionService;
use weglot\craftweglot\services\SlugV2Service;
use Weglot\Vendor\Weglot\Client\Api\LanguageEntry;
use yii\caching\ArrayCache;
use yii\mutex\Mutex;
use yii\queue\Queue;

final class SlugV2ServiceTest extends TestCase
{
    private const API_KEY = 'private-v2-key';
    private const API_BASE_URL = 'https://eu.api.weglot.test';
    private const REPLACED_COMPONENTS = ['option', 'language'];
    private const START = 1_800_000_000.0;

    /** @var array<string, Component> */
    private array $originalComponents = [];

    /** @var array<string, mixed> */
    private array $originalAppComponents = [];

    private ?string $originalApiKey = null;

    /** @var array<string, mixed> */
    private array $options = [];

    /** @var list<LanguageEntry> */
    private array $languages = [];

    /** @var list<array{request: RequestInterface, options: array<string, mixed>}> */
    private array $requests = [];

    public float $clock = self::START;

    /**
     * Seconds each HTTP request takes.
     */
    private float $tick = 0.0;

    /**
     * held lists the languages whose lock another process holds ('*' = all of them).
     *
     * @var array{held: list<string>, acquired: list<array{string, int}>, released: int, whileWaiting: (\Closure(): void)|null}
     */
    private array $lock = ['held' => [], 'acquired' => [], 'released' => 0, 'whileWaiting' => null];

    /** @var array{refused: list<string>, entries: array<string, mixed>} refused: key suffixes the cache refuses to store */
    private array $cache = ['refused' => [], 'entries' => []];

    /** @var array{pushed: list<RefreshWeglotSlugsJob>, status: int, broken: bool} */
    private array $queue = ['pushed' => [], 'status' => Queue::STATUS_WAITING, 'broken' => false];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::REPLACED_COMPONENTS as $id) {
            $component = Plugin::getInstance()->get($id);
            if ($component instanceof Component) {
                $this->originalComponents[$id] = $component;
            }
        }
        $definitions = \Craft::$app->getComponents();
        foreach (['mutex', 'cache', 'queue'] as $id) {
            $this->originalAppComponents[$id] = $definitions[$id] ?? null;
        }
        $this->originalApiKey = Plugin::getInstance()->getTypedSettings()->apiKey;
        Plugin::getInstance()->getTypedSettings()->apiKey = self::API_KEY;

        $this->options = [
            'api_base_url' => self::API_BASE_URL,
            'versions' => ['slugTranslations' => 1000],
        ];
        $this->languages = [
            new LanguageEntry('fr', 'fr', 'French', 'Français', false),
        ];
        $this->stubComponents();
    }

    protected function tearDown(): void
    {
        // Guarded: setUp() may have thrown before every component was captured.
        foreach ($this->originalComponents as $id => $component) {
            Plugin::getInstance()->set($id, $component);
        }
        foreach ($this->originalAppComponents as $id => $definition) {
            \Craft::$app->set($id, $definition);
        }
        if (null !== $this->originalApiKey) {
            Plugin::getInstance()->getTypedSettings()->apiKey = $this->originalApiKey;
        }
        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // Fetching
    // -------------------------------------------------------------------------

    public function testFetchesSlugsAndReversesThem(): void
    {
        $maps = $this->service([$this->ok(['guestbook' => 'livre-de-bronze'])])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertSame(['guestbook' => 'livre-de-bronze'], $maps['fr']['forward']);
        self::assertSame(['livre-de-bronze' => 'guestbook'], $maps['fr']['reverse']);
    }

    public function testRequestsTheFirstPageWithTheKeyHeaderAndTheInternalCode(): void
    {
        $this->languages[] = new LanguageEntry('de', 'de', 'German', 'Deutsch', false);

        $this->service([$this->ok(['guestbook' => 'livre-de-bronze']), $this->ok(['guestbook' => 'gaestebuch'])])
            ->getSlugMaps(self::API_KEY, ['fr', 'de']);

        self::assertCount(2, $this->requests);
        foreach (['fr', 'de'] as $i => $code) {
            $request = $this->requests[$i]['request'];
            self::assertSame('GET', $request->getMethod());
            self::assertSame(self::API_BASE_URL.SlugV2Service::ROUTE.'?language='.$code.'&v=1000&page=1&per_page=1000', (string) $request->getUri());
            self::assertSame('Key '.self::API_KEY, $request->getHeaderLine('Authorization'));
            self::assertLessThanOrEqual(3.0, $this->requests[$i]['options']['timeout']);
        }
    }

    public function testPercentEncodedSlugsAreDecodedToMatchTheRequestPath(): void
    {
        $maps = $this->service([$this->ok(['cafe' => 'caf%C3%A9'], ['ancien-caf%C3%A9' => 'caf%C3%A9'])])
            ->getSlugMaps(self::API_KEY, ['fr']);

        self::assertSame(['café' => 'cafe'], $maps['fr']['reverse']);
        self::assertSame(['ancien-café' => 'café'], $maps['fr']['redirects']);
    }

    public function testMapsAreMemoisedPerApiKey(): void
    {
        $service = $this->service([$this->ok(['guestbook' => 'livre-d-or']), $this->ok(['guestbook' => 'livre-de-bronze'])]);

        $service->getSlugMaps(self::API_KEY, ['fr']);
        $service->getSlugMaps(self::API_KEY, ['fr']);
        $maps = $service->getSlugMaps('other-v2-key', ['fr']);

        self::assertCount(2, $this->requests);
        self::assertSame(['livre-de-bronze' => 'guestbook'], $maps['fr']['reverse']);
    }

    public function testCustomExternalCodeSendsTheInternalCode(): void
    {
        $this->languages = [new LanguageEntry('pt-br', 'br', 'Portuguese (Brazil)', 'Português', false)];

        $maps = $this->service([$this->ok(['about' => 'sobre'])])->getSlugMaps(self::API_KEY, ['br']);

        self::assertSame('language=pt-br&v=1000&page=1&per_page=1000', $this->requests[0]['request']->getUri()->getQuery());
        self::assertSame(['sobre' => 'about'], $maps['br']['reverse']);
    }

    public function testUnknownVersionIsNotSent(): void
    {
        $this->options['versions'] = [];

        $this->service([$this->ok(['guestbook' => 'livre-de-bronze'])])->getSlugMaps(self::API_KEY, ['fr']);

        parse_str($this->requests[0]['request']->getUri()->getQuery(), $query);
        self::assertSame(['language' => 'fr', 'page' => '1', 'per_page' => '1000'], $query);
    }

    public function testMixedCaseExternalCodeIsMatched(): void
    {
        $this->languages = [new LanguageEntry('pt-br', 'pt-BR', 'Portuguese (Brazil)', 'Português', false)];

        $maps = $this->service([$this->ok(['about' => 'sobre'])])->getSlugMaps(self::API_KEY, ['pt-BR']);

        self::assertSame(['sobre' => 'about'], $maps['pt-br']['reverse']);
    }

    public function testSlugsAreServedWhateverTheAutoTranslationSetting(): void
    {
        $this->options['auto_slug_translation_enabled'] = false;

        $maps = $this->service([$this->ok(['guestbook' => 'livre-de-bronze'])])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertCount(1, $this->requests);
        self::assertSame(['livre-de-bronze' => 'guestbook'], $maps['fr']['reverse']);
    }

    public function testNothingIsRequestedForAWeglot1Key(): void
    {
        self::assertSame([], $this->service([])->getSlugMaps('wg_v1key', ['fr']));
        self::assertSame([], $this->requests);
    }

    public function testFallsBackToTheDefaultWeglot2HostWithoutApiBaseUrl(): void
    {
        unset($this->options['api_base_url']);

        $this->service([$this->ok(['guestbook' => 'livre-de-bronze'])])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertStringStartsWith(HelperApi::getApiUrlV2().SlugV2Service::ROUTE, (string) $this->requests[0]['request']->getUri());
    }

    public function testOnlyTheRequestedLanguageIsFetched(): void
    {
        $this->languages[] = new LanguageEntry('de', 'de', 'German', 'Deutsch', false);

        $this->service([$this->ok(['guestbook' => 'livre-de-bronze'])])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertCount(1, $this->requests);
        self::assertStringContainsString('language=fr', $this->requests[0]['request']->getUri()->getQuery());
    }

    public function testAmbiguousSlugsAreLeftOut(): void
    {
        $maps = $this->service([$this->ok([
            'about' => 'shared',   // shared by two pages
            'team' => 'shared',
            'news' => 'contact',   // another page's original slug
            'contact' => 'nous-contacter',
        ])])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertSame(['nous-contacter' => 'contact'], $maps['fr']['reverse']);
        self::assertSame(['contact' => 'nous-contacter'], $maps['fr']['forward']);
    }

    public function testEmptyIdenticalAndMultiSegmentEntriesAreDropped(): void
    {
        $maps = $this->service([$this->ok([
            'empty' => '',
            'same' => 'same',
            'blog' => 'blog/fr',
            'about' => 'a-propos',
        ])])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertSame(['a-propos' => 'about'], $maps['fr']['reverse']);
    }

    public function testRedirectsKeepOnlyFormerSlugsPointingToACurrentOne(): void
    {
        $maps = $this->service([$this->ok(
            ['guestbook' => 'livre-de-bronze', 'golden-book' => 'livre-d-or'],
            [
                'livre-d-or' => 'livre-de-bronze',      // now page B's current slug: B wins
                'livre-dargent' => 'livre-de-bronze',   // kept
                'ancien' => 'disparu',                  // target no longer current
            ]
        )])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertSame(['livre-dargent' => 'livre-de-bronze'], $maps['fr']['redirects']);
    }

    // -------------------------------------------------------------------------
    // Pages
    // -------------------------------------------------------------------------

    public function testFollowsNextPageAndLaterPagesWinKeyByKey(): void
    {
        $maps = $this->service([
            $this->ok(['about' => 'a-propos', '2024' => 'annee-2024'], [], 2),
            $this->ok(['2024' => 'archives-2024', 'team' => 'equipe'], ['ancien' => 'equipe'], 3),
            $this->ok(['news' => 'actualites']),
        ])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertSame(['1', '2', '3'], $this->requestedPages());
        $forward = $maps['fr']['forward'];
        self::assertArrayHasKey(2024, $forward);
        self::assertSame('archives-2024', $forward['2024'] ?? null);
        self::assertSame(['about', 2024, 'team', 'news'], array_keys($forward));
        self::assertSame('2024', $maps['fr']['reverse']['archives-2024']);
        self::assertSame(['ancien' => 'equipe'], $maps['fr']['redirects']);
    }

    public function testCachedSlugsAreReadBackWithTheirNumericKeys(): void
    {
        $this->service([
            $this->ok(['about' => 'a-propos', '2024' => 'archives-2024'], ['ancien' => 'a-propos'], 2),
            $this->ok(['team' => 'equipe']),
        ])->getSlugMaps(self::API_KEY, ['fr']);

        $maps = $this->service([])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertCount(2, $this->requests);
        self::assertSame(['about', 2024, 'team'], array_keys($maps['fr']['forward']));
        self::assertSame('2024', $maps['fr']['reverse']['archives-2024']);
        self::assertSame(['ancien' => 'a-propos'], $maps['fr']['redirects']);
    }

    public function testInvalidUtf8SlugDoesNotLoseTheLanguage(): void
    {
        $this->service([$this->ok(['about' => 'a-propos', 'broken' => 'cass%FF'])])->getSlugMaps(self::API_KEY, ['fr']);

        $maps = $this->service([])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertCount(1, $this->requests);
        self::assertSame('a-propos', $maps['fr']['forward']['about'] ?? null);
    }

    public function testNullNextPageCompletesTheLanguage(): void
    {
        $maps = $this->service([$this->ok(['about' => 'a-propos'], [], null, true)])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertCount(1, $this->requests);
        self::assertSame(['a-propos' => 'about'], $maps['fr']['reverse']);
    }

    public function testUnexpectedNextPageDropsTheProgress(): void
    {
        $maps = $this->service([$this->ok(['about' => 'a-propos'], [], 2), $this->ok(['team' => 'equipe'], [], 5)])
            ->getSlugMaps(self::API_KEY, ['fr']);
        self::assertSame([], $maps);

        $this->clock += 301;
        $this->service([$this->ok(['about' => 'a-propos'])])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertSame(['1', '2', '1'], $this->requestedPages());
    }

    public function testCrawlStopsAfterAThousandPages(): void
    {
        $pages = [];
        for ($page = 1; $page <= 1000; ++$page) {
            $pages[] = $this->ok(['slug-'.$page => 'traduit-'.$page], [], $page + 1);
        }

        $maps = $this->service($pages)->getSlugMaps(self::API_KEY, ['fr']);
        self::assertSame([], $maps);
        self::assertCount(1000, $this->requests);

        $this->clock += 301;
        $this->service([$this->ok(['about' => 'a-propos'])])->getSlugMaps(self::API_KEY, ['fr']);
        self::assertSame('1', $this->requestedPages()[1000]);
    }

    // -------------------------------------------------------------------------
    // Request budget
    // -------------------------------------------------------------------------

    public function testColdLanguageStopsAtTheBudgetAndTheNextRequestResumes(): void
    {
        $this->tick = 2.5;

        $first = $this->service([$this->ok(['about' => 'a-propos'], [], 2), $this->ok(['team' => 'equipe'], [], 3)]);
        self::assertSame([], $first->getSlugMaps(self::API_KEY, ['fr']));
        self::assertSame(['1', '2'], $this->requestedPages());

        $maps = $this->service([$this->ok(['news' => 'actualites'])])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertSame(['1', '2', '3'], $this->requestedPages());
        self::assertSame(['a-propos' => 'about', 'equipe' => 'team', 'actualites' => 'news'], $maps['fr']['reverse']);
    }

    public function testSecondLookupInTheSameRequestNeitherCrawlsNorLocksAgain(): void
    {
        $this->tick = 2.5;
        $service = $this->service([$this->ok(['about' => 'a-propos'], [], 2), $this->ok(['team' => 'equipe'], [], 3), $this->ok(['news' => 'actualites'])]);
        $service->getSlugMaps(self::API_KEY, ['fr']);
        $locks = \count($this->lock['acquired']);

        self::assertSame([], $service->getSlugMaps(self::API_KEY, ['fr']));
        self::assertCount(2, $this->requests);
        self::assertCount($locks, $this->lock['acquired']);
    }

    public function testBudgetIsSharedByTheLanguagesOfARequest(): void
    {
        $this->tick = 2.5;
        $this->languages[] = new LanguageEntry('de', 'de', 'German', 'Deutsch', false);
        $this->languages[] = new LanguageEntry('it', 'it', 'Italian', 'Italiano', false);

        $maps = $this->service([$this->ok(['about' => 'a-propos']), $this->ok(['about' => 'ueber-uns']), $this->ok(['about' => 'chi-siamo'])])
            ->getSlugMaps(self::API_KEY, ['fr', 'de', 'it']);

        // Italian found no budget left, and is fetched by the next request.
        self::assertSame(['fr', 'de'], array_keys($maps));
        self::assertCount(2, $this->requests);
    }

    public function testResumingLanguageIsCrawledFirst(): void
    {
        $this->tick = 2.5;
        $this->languages = [
            new LanguageEntry('de', 'de', 'German', 'Deutsch', false),
            new LanguageEntry('fr', 'fr', 'French', 'Français', false),
        ];
        $this->service([$this->ok(['about' => 'a-propos'], [], 2), $this->ok(['team' => 'equipe'], [], 3)])->getSlugMaps(self::API_KEY, ['fr']);

        $this->service([$this->ok(['news' => 'actualites']), $this->ok(['about' => 'ueber-uns'])])->getSlugMaps(self::API_KEY, ['de', 'fr']);

        self::assertStringContainsString('language=fr', $this->requests[2]['request']->getUri()->getQuery());
        self::assertSame('3', $this->requestedPages()[2]);
    }

    public function testProgressOlderThanAnHourRestartsAtPageOne(): void
    {
        $this->tick = 2.5;
        $this->service([$this->ok(['about' => 'a-propos'], [], 2), $this->ok(['team' => 'equipe'], [], 3)])->getSlugMaps(self::API_KEY, ['fr']);

        $this->clock += 3601;
        $this->service([$this->ok(['about' => 'a-propos'])])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertSame(['1', '2', '1'], $this->requestedPages());
    }

    public function testNewVersionDiscardsTheProgress(): void
    {
        $this->tick = 2.5;
        $this->service([$this->ok(['about' => 'a-propos'], [], 2), $this->ok(['team' => 'equipe'], [], 3)])->getSlugMaps(self::API_KEY, ['fr']);

        $this->options['versions'] = ['slugTranslations' => 2000];
        $this->service([$this->ok(['about' => 'a-propos'])])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertSame(['1', '2', '1'], $this->requestedPages());
    }

    // -------------------------------------------------------------------------
    // Outdated languages
    // -------------------------------------------------------------------------

    public function testSameVersionMakesNoCallAndQueuesNothing(): void
    {
        $this->service([$this->ok(['guestbook' => 'livre-de-bronze'])])->getSlugMaps(self::API_KEY, ['fr']);
        $this->requests = [];

        $service = $this->service([]);
        $maps = $service->getSlugMaps(self::API_KEY, ['fr']);
        $service->pushPendingRefresh();

        self::assertSame([], $this->requests);
        self::assertSame([], $this->queue['pushed']);
        self::assertSame(['livre-de-bronze' => 'guestbook'], $maps['fr']['reverse']);
    }

    public function testNewVersionServesTheOldSlugsAndQueuesARefresh(): void
    {
        $this->service([$this->ok(['guestbook' => 'livre-d-or'])])->getSlugMaps(self::API_KEY, ['fr']);
        $this->options['versions'] = ['slugTranslations' => 2000];

        $service = $this->service([]);
        $maps = $service->getSlugMaps(self::API_KEY, ['fr']);
        $service->pushPendingRefresh();

        self::assertCount(1, $this->requests);
        self::assertSame(['livre-d-or' => 'guestbook'], $maps['fr']['reverse']);
        self::assertCount(1, $this->queue['pushed']);
        self::assertSame(substr(sha1(self::API_KEY), 0, 16), $this->queue['pushed'][0]->apiKeyHash);
    }

    public function testEntryOlderThanADayQueuesARefresh(): void
    {
        $this->service([$this->ok(['guestbook' => 'livre-d-or'])])->getSlugMaps(self::API_KEY, ['fr']);
        $this->clock += 86401;

        $service = $this->service([]);
        $service->getSlugMaps(self::API_KEY, ['fr']);
        $service->pushPendingRefresh();

        self::assertCount(1, $this->queue['pushed']);
    }

    public function testSingularWeglot1VersionFieldIsIgnored(): void
    {
        $this->service([$this->ok(['guestbook' => 'livre-d-or'])])->getSlugMaps(self::API_KEY, ['fr']);
        $this->options['versions'] = ['slugTranslations' => 1000, 'slugTranslation' => 9999];

        $service = $this->service([]);
        $service->getSlugMaps(self::API_KEY, ['fr']);
        $service->pushPendingRefresh();

        self::assertSame([], $this->queue['pushed']);
    }

    public function testCacheOfAnotherApiKeyIsIgnored(): void
    {
        $this->service([$this->ok(['guestbook' => 'livre-d-or'])])->getSlugMaps('another-v2-key', ['fr']);

        $maps = $this->service([$this->ok(['guestbook' => 'livre-de-bronze'])])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertCount(2, $this->requests);
        self::assertSame(['livre-de-bronze' => 'guestbook'], $maps['fr']['reverse']);
    }

    public function testOneJobIsQueuedUntilItsStatusSaysItIsGone(): void
    {
        $this->service([$this->ok(['guestbook' => 'livre-d-or'])])->getSlugMaps(self::API_KEY, ['fr']);
        $this->options['versions'] = ['slugTranslations' => 2000];
        $outdatedRequest = function (): void {
            $service = $this->service([]);
            $service->getSlugMaps(self::API_KEY, ['fr']);
            $service->pushPendingRefresh();
        };

        $outdatedRequest();
        $outdatedRequest();
        self::assertCount(1, $this->queue['pushed']);

        // Running for over an hour: left alone.
        $this->clock += 3601;
        $this->queue['status'] = Queue::STATUS_RESERVED;
        $outdatedRequest();
        self::assertCount(1, $this->queue['pushed']);

        // Still waiting: its runner may never have started, so it is queued again.
        $this->clock += 3601;
        $this->queue['status'] = Queue::STATUS_WAITING;
        $outdatedRequest();
        self::assertCount(2, $this->queue['pushed']);

        $this->clock += 3601;
        $this->queue['status'] = Queue::STATUS_DONE;
        $outdatedRequest();
        self::assertCount(3, $this->queue['pushed']);
    }

    public function testQueueFailureDoesNotBreakThePage(): void
    {
        $this->service([$this->ok(['guestbook' => 'livre-d-or'])])->getSlugMaps(self::API_KEY, ['fr']);
        $this->options['versions'] = ['slugTranslations' => 2000];
        $this->queue['broken'] = true;

        $service = $this->service([]);
        $maps = $service->getSlugMaps(self::API_KEY, ['fr']);
        $service->pushPendingRefresh();

        self::assertSame(['livre-d-or' => 'guestbook'], $maps['fr']['reverse']);
        self::assertSame([], $this->queue['pushed']);
    }

    public function testNoJobIsQueuedForAFailedColdLanguage(): void
    {
        $service = $this->service([new Response(503)]);
        $service->getSlugMaps(self::API_KEY, ['fr']);
        $service->pushPendingRefresh();

        self::assertSame([], $this->queue['pushed']);
    }

    public function testColdLanguageLeftUnfinishedIsQueued(): void
    {
        $this->tick = 2.5;
        $service = $this->service([$this->ok(['about' => 'a-propos'], [], 2), $this->ok(['team' => 'equipe'], [], 3)]);
        $service->getSlugMaps(self::API_KEY, ['fr']);
        $service->pushPendingRefresh();

        self::assertCount(1, $this->queue['pushed']);
    }

    // -------------------------------------------------------------------------
    // Locks
    // -------------------------------------------------------------------------

    public function testLockIsTakenPerLanguageAndReleased(): void
    {
        $this->service([$this->ok(['guestbook' => 'livre-de-bronze'])])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertSame([['weglot_slugs_v2_'.substr(sha1(self::API_KEY), 0, 16).'_fr', 0]], $this->lock['acquired']);
        self::assertSame(1, $this->lock['released']);
    }

    public function testLanguageLockedElsewhereDoesNotBlockAnother(): void
    {
        $this->languages[] = new LanguageEntry('de', 'de', 'German', 'Deutsch', false);
        $this->lock['held'] = ['de'];

        $maps = $this->service([$this->ok(['guestbook' => 'livre-de-bronze'])])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertSame(['livre-de-bronze' => 'guestbook'], $maps['fr']['reverse']);
    }

    public function testColdLanguageWaitsForTheLockThenNeverCrawls(): void
    {
        $this->lock['held'] = ['*'];

        $maps = $this->service([$this->ok(['guestbook' => 'livre-de-bronze'])])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertSame([], $this->requests);
        self::assertSame([0, 5], array_column($this->lock['acquired'], 1));
        self::assertSame([], $maps);
    }

    public function testWaiterServesWhatTheLockHolderPublished(): void
    {
        $this->lock['held'] = ['*'];
        $this->lock['whileWaiting'] = function (): void {
            $this->lock['whileWaiting'] = null;
            $this->lock['held'] = [];
            $this->service([$this->ok(['guestbook' => 'livre-de-bronze'])])->getSlugMaps(self::API_KEY, ['fr']);
            $this->lock['held'] = ['*'];
        };

        $maps = $this->service([])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertCount(1, $this->requests);
        self::assertSame(['livre-de-bronze' => 'guestbook'], $maps['fr']['reverse']);
    }

    public function testWaiterThatGetsTheLockReleasesItWithoutCrawling(): void
    {
        $this->lock['held'] = ['*'];
        $this->lock['whileWaiting'] = function (): void {
            $this->lock['held'] = [];
        };

        $maps = $this->service([$this->ok(['guestbook' => 'livre-de-bronze'])])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertSame([], $this->requests);
        self::assertSame([], $maps);
        self::assertSame(1, $this->lock['released']);
    }

    public function testCrawlSpanningRequestsIsNotWaitedFor(): void
    {
        $this->tick = 2.5;
        $this->service([$this->ok(['about' => 'a-propos'], [], 2), $this->ok(['team' => 'equipe'], [], 3)])->getSlugMaps(self::API_KEY, ['fr']);
        $this->lock = ['held' => ['*'], 'acquired' => [], 'released' => 0, 'whileWaiting' => null];

        $maps = $this->service([])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertSame([], $maps);
        self::assertSame([0], array_column($this->lock['acquired'], 1));
    }

    public function testLockWaitsShareTheRequestBudget(): void
    {
        $this->languages[] = new LanguageEntry('de', 'de', 'German', 'Deutsch', false);
        $this->languages[] = new LanguageEntry('it', 'it', 'Italian', 'Italiano', false);
        $this->lock['held'] = ['*'];

        $this->service([])->getSlugMaps(self::API_KEY, ['fr', 'de', 'it']);

        self::assertSame([0, 5, 0, 0], array_column($this->lock['acquired'], 1));
    }

    public function testNoCrawlAfterTheBudgetWasSpentWaiting(): void
    {
        $this->languages[] = new LanguageEntry('de', 'de', 'German', 'Deutsch', false);
        $this->lock['held'] = ['fr'];

        $maps = $this->service([$this->ok(['guestbook' => 'gaestebuch'])])->getSlugMaps(self::API_KEY, ['fr', 'de']);

        self::assertSame([], $this->requests);
        self::assertSame([], $maps);
    }

    public function testJobAnnouncesItsCrawlBeforeTheFirstPage(): void
    {
        $announced = null;
        $this->service([function () use (&$announced): Response {
            // What a visitor arriving during page 1 checks before deciding not to wait
            // (testCrawlSpanningRequestsIsNotWaitedFor).
            $announced = [] !== array_filter(array_keys($this->cache['entries']), static fn (string $key): bool => str_ends_with($key, '_fr_progress'));

            return $this->ok(['about' => 'a-propos']);
        }])->refreshInQueue($this->hash());

        self::assertTrue($announced);
    }

    public function testRequestCrawlDoesNotAnnounceASmallLanguage(): void
    {
        $announced = null;
        $this->service([function () use (&$announced): Response {
            $announced = [] !== array_filter(array_keys($this->cache['entries']), static fn (string $key): bool => str_ends_with($key, '_fr_progress'));

            return $this->ok(['about' => 'a-propos']);
        }])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertFalse($announced);
    }

    public function testOneServiceRunsSeveralJobs(): void
    {
        $service = $this->service([
            new ConnectException('cURL error 28: timed out', new Request('GET', self::API_BASE_URL)),
            $this->ok(['about' => 'a-propos']),
        ]);

        $service->refreshInQueue($this->hash());
        $this->clock += 301;
        $service->refreshInQueue($this->hash());

        self::assertCount(2, $this->requests);
    }

    // -------------------------------------------------------------------------
    // Failures
    // -------------------------------------------------------------------------

    public function testServerErrorKeepsTheProgressAndWaitsBeforeRetrying(): void
    {
        $this->service([$this->ok(['about' => 'a-propos'], [], 2), new Response(503)])->getSlugMaps(self::API_KEY, ['fr']);

        $this->service([])->getSlugMaps(self::API_KEY, ['fr']);
        self::assertCount(2, $this->requests);

        $this->clock += 301;
        $maps = $this->service([$this->ok(['team' => 'equipe'])])->getSlugMaps(self::API_KEY, ['fr']);
        self::assertSame(['1', '2', '2'], $this->requestedPages());
        self::assertSame(['a-propos' => 'about', 'equipe' => 'team'], $maps['fr']['reverse']);
    }

    public function testClientErrorDropsTheProgress(): void
    {
        $this->service([$this->ok(['about' => 'a-propos'], [], 2), new Response(404)])->getSlugMaps(self::API_KEY, ['fr']);

        $this->clock += 301;
        $this->service([$this->ok(['about' => 'a-propos'])])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertSame(['1', '2', '1'], $this->requestedPages());
    }

    public function testTooManyRequestsWaitsForRetryAfter(): void
    {
        $this->service([new Response(429, ['Retry-After' => '900'])])->getSlugMaps(self::API_KEY, ['fr']);

        $this->clock += 301;
        $this->service([])->getSlugMaps(self::API_KEY, ['fr']);
        self::assertCount(1, $this->requests);

        $this->clock += 600;
        $this->service([$this->ok(['about' => 'a-propos'])])->getSlugMaps(self::API_KEY, ['fr']);
        self::assertCount(2, $this->requests);
    }

    public function testNonJsonBodyIsRetriedLater(): void
    {
        $maps = $this->service([new Response(200, [], '<html>maintenance</html>')])->getSlugMaps(self::API_KEY, ['fr']);
        self::assertSame([], $maps);

        $this->service([])->getSlugMaps(self::API_KEY, ['fr']);
        self::assertCount(1, $this->requests);
    }

    public function testUnreachableApiPostponesEveryRemainingLanguage(): void
    {
        $this->languages[] = new LanguageEntry('de', 'de', 'German', 'Deutsch', false);
        $unreachable = new ConnectException('cURL error 28: timed out', new Request('GET', self::API_BASE_URL));

        $this->service([$unreachable, $this->ok(['guestbook' => 'not-reached'])])->getSlugMaps(self::API_KEY, ['fr', 'de']);
        self::assertCount(1, $this->requests);

        $this->service([])->getSlugMaps(self::API_KEY, ['fr', 'de']);
        self::assertCount(1, $this->requests);
    }

    public function testRefusedProgressWriteWaitsInsteadOfRestartingEveryRequest(): void
    {
        $this->tick = 2.5;
        $this->cache['refused'] = ['_progress'];

        $this->service([$this->ok(['about' => 'a-propos'], [], 2), $this->ok(['team' => 'equipe'], [], 3)])->getSlugMaps(self::API_KEY, ['fr']);
        $this->service([])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertCount(2, $this->requests);
    }

    public function testRefusedDataWriteWaitsInsteadOfRestartingEveryRequest(): void
    {
        $this->cache['refused'] = ['_data'];

        $maps = $this->service([$this->ok(['about' => 'a-propos'])])->getSlugMaps(self::API_KEY, ['fr']);
        $this->service([])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertSame([], $maps);
        self::assertCount(1, $this->requests);
    }

    public function testEvictedDataMakesTheLanguageCold(): void
    {
        $this->service([$this->ok(['guestbook' => 'livre-d-or'])])->getSlugMaps(self::API_KEY, ['fr']);
        $this->evict('_fr_data');

        $maps = $this->service([$this->ok(['guestbook' => 'livre-de-bronze'])])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertCount(2, $this->requests);
        self::assertSame(['livre-de-bronze' => 'guestbook'], $maps['fr']['reverse']);
    }

    // -------------------------------------------------------------------------
    // Queue job
    // -------------------------------------------------------------------------

    public function testJobRefreshesAnOutdatedLanguage(): void
    {
        $this->service([$this->ok(['guestbook' => 'livre-d-or'])])->getSlugMaps(self::API_KEY, ['fr']);
        $this->options['versions'] = ['slugTranslations' => 2000];

        $this->service([$this->ok(['guestbook' => 'livre-de-bronze'])])->refreshInQueue($this->hash());
        $maps = $this->service([])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertCount(2, $this->requests);
        self::assertSame(10.0, $this->requests[1]['options']['timeout']);
        self::assertSame(['livre-de-bronze' => 'guestbook'], $maps['fr']['reverse']);
    }

    public function testJobFailureKeepsThePreviousSlugsAndWaitsBeforeRetrying(): void
    {
        $this->service([$this->ok(['guestbook' => 'livre-d-or'])])->getSlugMaps(self::API_KEY, ['fr']);
        $this->options['versions'] = ['slugTranslations' => 2000];

        $this->service([new Response(503)])->refreshInQueue($this->hash());
        $this->service([])->refreshInQueue($this->hash());
        $maps = $this->service([])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertCount(2, $this->requests);
        self::assertSame(['livre-d-or' => 'guestbook'], $maps['fr']['reverse']);
    }

    public function testJobFinishesALanguageTooLargeForARequest(): void
    {
        $this->tick = 2.5;
        $this->service([$this->ok(['about' => 'a-propos'], [], 2), $this->ok(['team' => 'equipe'], [], 3)])->getSlugMaps(self::API_KEY, ['fr']);

        $this->service([$this->ok(['news' => 'actualites'], [], 4), $this->ok(['blog' => 'journal'])])->refreshInQueue($this->hash());
        $maps = $this->service([])->getSlugMaps(self::API_KEY, ['fr']);

        self::assertSame(['1', '2', '3', '4'], $this->requestedPages());
        self::assertCount(4, $maps['fr']['forward']);
        self::assertSame([], $this->queue['pushed']);
    }

    public function testJobQueuesAnotherWhenItsBudgetRunsOut(): void
    {
        $this->tick = 60.0;

        $this->service([$this->ok(['about' => 'a-propos'], [], 2), $this->ok(['team' => 'equipe'], [], 3)])->refreshInQueue($this->hash());

        self::assertSame(['1', '2'], $this->requestedPages());
        self::assertCount(1, $this->queue['pushed']);
    }

    public function testJobForAnotherApiKeyDoesNothing(): void
    {
        $this->service([$this->ok(['about' => 'a-propos'])])->refreshInQueue(substr(sha1('former-key'), 0, 16));

        self::assertSame([], $this->requests);
    }

    public function testJobSkipsPostponedAndLockedLanguages(): void
    {
        $this->languages[] = new LanguageEntry('de', 'de', 'German', 'Deutsch', false);
        $this->service([new Response(503)])->getSlugMaps(self::API_KEY, ['fr']);
        $this->lock['held'] = ['de'];

        $this->service([$this->ok(['about' => 'a-propos'])])->refreshInQueue($this->hash());

        self::assertCount(1, $this->requests);
    }

    // -------------------------------------------------------------------------
    // Reset
    // -------------------------------------------------------------------------

    public function testClearDropsEveryEntryOfTheKeyOnly(): void
    {
        $this->service([$this->ok(['guestbook' => 'livre-d-or']), $this->ok(['guestbook' => 'livre-d-or'])])
            ->getSlugMaps(self::API_KEY, ['fr']);
        $this->service([$this->ok(['guestbook' => 'livre-d-or'])])->getSlugMaps('another-v2-key', ['fr']);

        $this->service([])->clear(self::API_KEY);

        $this->service([])->getSlugMaps('another-v2-key', ['fr']);
        $this->service([$this->ok(['guestbook' => 'livre-de-bronze'])])->getSlugMaps(self::API_KEY, ['fr']);
        self::assertCount(3, $this->requests);
    }

    public function testResetOptionsClearsTheSlugs(): void
    {
        $this->service([$this->ok(['guestbook' => 'livre-d-or'])])->getSlugMaps(self::API_KEY, ['fr']);

        (new OptionService())->resetOptions();

        $this->service([$this->ok(['guestbook' => 'livre-de-bronze'])])->getSlugMaps(self::API_KEY, ['fr']);
        self::assertCount(2, $this->requests);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function stubComponents(): void
    {
        $test = $this;

        Plugin::getInstance()->set('option', new class($test) extends OptionService {
            public function __construct(private readonly SlugV2ServiceTest $test)
            {
                parent::__construct();
            }

            public function getOption(string $key): string|array|int|bool|null
            {
                return $this->test->option($key);
            }
        });

        Plugin::getInstance()->set('language', new class($test) extends LanguageService {
            public function __construct(private readonly SlugV2ServiceTest $test)
            {
                parent::__construct();
            }

            public function getDestinationLanguages(?bool $allowPrivate = null): array
            {
                return $this->test->destinationLanguages();
            }
        });

        $lock = &$this->lock;
        \Craft::$app->set('mutex', new class($lock, $test) extends Mutex {
            /** @param array{held: list<string>, acquired: list<array{string, int}>, released: int, whileWaiting: (\Closure(): void)|null} $lock */
            public function __construct(private array &$lock, private readonly SlugV2ServiceTest $test)
            {
                parent::__construct();
            }

            /**
             * @param string $name
             * @param int    $timeout
             *
             * @phpstan-ignore-next-line typeCoverage.paramTypeCoverage
             */
            protected function acquireLock($name, $timeout = 0): bool
            {
                $this->lock['acquired'][] = [$name, $timeout];
                if ($timeout > 0 && null !== $this->lock['whileWaiting']) {
                    ($this->lock['whileWaiting'])();
                }

                foreach ($this->lock['held'] as $language) {
                    if ('*' === $language || str_ends_with($name, '_'.$language)) {
                        // A wait that fails lasts its whole timeout.
                        $this->test->clock += $timeout;

                        return false;
                    }
                }

                return true;
            }

            /**
             * @param string $name
             *
             * @phpstan-ignore-next-line typeCoverage.paramTypeCoverage
             */
            protected function releaseLock($name): bool
            {
                ++$this->lock['released'];

                return true;
            }
        });

        $cache = &$this->cache;
        \Craft::$app->set('cache', new class($cache) extends ArrayCache {
            /** @param array{refused: list<string>, entries: array<string, mixed>} $cache */
            public function __construct(private array &$cache)
            {
                parent::__construct();
            }

            /**
             * Readable keys, so a test can refuse or evict an entry by its suffix.
             *
             * @param mixed $key
             *
             * @phpstan-ignore-next-line typeCoverage.paramTypeCoverage
             */
            public function buildKey($key): string
            {
                return \is_string($key) ? $key : md5(serialize($key));
            }

            /**
             * ArrayCache answers from its own private storage.
             *
             * @param mixed $key
             *
             * @phpstan-ignore-next-line typeCoverage.paramTypeCoverage
             */
            public function exists($key): bool
            {
                return false !== $this->getValue($this->buildKey($key));
            }

            /**
             * @param string $key
             * @param mixed  $value
             * @param int    $duration
             *
             * @phpstan-ignore-next-line typeCoverage.paramTypeCoverage
             */
            protected function setValue($key, $value, $duration): bool
            {
                foreach ($this->cache['refused'] as $suffix) {
                    if (str_ends_with($key, $suffix)) {
                        return false;
                    }
                }
                $this->cache['entries'][$key] = $value;

                return true;
            }

            /**
             * @param string $key
             *
             * @phpstan-ignore-next-line typeCoverage.paramTypeCoverage
             */
            protected function getValue($key): mixed
            {
                return $this->cache['entries'][$key] ?? false;
            }

            /**
             * @param string $key
             *
             * @phpstan-ignore-next-line typeCoverage.paramTypeCoverage
             */
            protected function deleteValue($key): bool
            {
                unset($this->cache['entries'][$key]);

                return true;
            }

            protected function flushValues(): bool
            {
                $this->cache['entries'] = [];

                return true;
            }
        });

        $queue = &$this->queue;
        \Craft::$app->set('queue', new class($queue) extends Queue {
            /** @param array{pushed: list<RefreshWeglotSlugsJob>, status: int, broken: bool} $queue */
            public function __construct(private array &$queue)
            {
                parent::__construct();
            }

            /**
             * @param mixed $job
             *
             * @phpstan-ignore-next-line typeCoverage.paramTypeCoverage
             */
            public function push($job): string
            {
                if ($this->queue['broken']) {
                    throw new \RuntimeException('SQLSTATE[HY000] [2002] Connection refused');
                }
                if ($job instanceof RefreshWeglotSlugsJob) {
                    $this->queue['pushed'][] = $job;
                }

                return (string) \count($this->queue['pushed']);
            }

            /**
             * @param string $id
             *
             * @phpstan-ignore-next-line typeCoverage.paramTypeCoverage
             */
            public function status($id): int
            {
                return $this->queue['status'];
            }

            /**
             * @param string $message
             * @param int    $ttr
             * @param int    $delay
             * @param mixed  $priority
             *
             * @phpstan-ignore-next-line typeCoverage.paramTypeCoverage
             */
            protected function pushMessage($message, $ttr, $delay, $priority): string
            {
                return '';
            }
        });
    }

    /**
     * @return string|array<mixed>|int|bool|null
     */
    public function option(string $key): string|array|int|bool|null
    {
        $value = $this->options[$key] ?? null;

        return \is_string($value) || \is_array($value) || \is_int($value) || \is_bool($value) ? $value : null;
    }

    /**
     * @return list<LanguageEntry>
     */
    public function destinationLanguages(): array
    {
        return $this->languages;
    }

    /**
     * A new service is a new request: nothing memoised. Each HTTP request moves the clock by $tick.
     *
     * @param list<Response|ConnectException|\Closure(): Response> $responses
     */
    private function service(array $responses): SlugV2Service
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->requests));
        $stack->push(Middleware::tap(null, function (): void {
            $this->clock += $this->tick;
        }));

        return new class(new Client(['handler' => $stack]), $this) extends SlugV2Service {
            public function __construct(private readonly ClientInterface $client, private readonly SlugV2ServiceTest $test)
            {
                parent::__construct();
            }

            protected function createHttpClient(): ClientInterface
            {
                return $this->client;
            }

            protected function now(): float
            {
                return $this->test->clock;
            }
        };
    }

    /**
     * @param array<int|string, string> $slugs
     * @param array<string, string>     $redirects
     * @param int|null                  $nextPage  sent only when not null, unless $sendNull
     */
    private function ok(array $slugs, array $redirects = [], ?int $nextPage = null, bool $sendNull = false): Response
    {
        $body = ['slugs' => (object) $slugs, 'redirects' => (object) $redirects];
        if (null !== $nextPage || $sendNull) {
            $body['next_page'] = $nextPage;
        }

        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    /**
     * @return list<string>
     */
    private function requestedPages(): array
    {
        return array_map(static function (array $sent): string {
            parse_str($sent['request']->getUri()->getQuery(), $query);

            return \is_string($query['page'] ?? null) ? $query['page'] : '';
        }, $this->requests);
    }

    private function evict(string $suffix): void
    {
        foreach (array_keys($this->cache['entries']) as $key) {
            if (str_ends_with($key, $suffix)) {
                unset($this->cache['entries'][$key]);
            }
        }
    }

    private function hash(): string
    {
        return substr(sha1(self::API_KEY), 0, 16);
    }
}
