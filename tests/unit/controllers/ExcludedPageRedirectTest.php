<?php

declare(strict_types=1);

namespace weglot\craftweglot\tests\unit\controllers;

use craft\base\Component;
use craft\web\Response;
use PHPUnit\Framework\TestCase;
use weglot\craftweglot\controllers\RouterController;
use weglot\craftweglot\Plugin;
use weglot\craftweglot\services\LanguageService;
use weglot\craftweglot\services\OptionService;
use weglot\craftweglot\services\RequestUrlService;
use weglot\craftweglot\services\SlugService;
use Weglot\Vendor\Weglot\Client\Api\LanguageEntry;
use Weglot\Vendor\Weglot\Util\Regex;
use Weglot\Vendor\Weglot\Util\Regex\RegexEnum;
use Weglot\Vendor\Weglot\Util\Url;
use yii\web\NotFoundHttpException;

/**
 * Exclusion rules are written on source paths: a page reached through its translated slugs must be
 * excluded like its source page, and the REDIRECT behaviour must send it to the source page.
 */
final class ExcludedPageRedirectTest extends TestCase
{
    private const REPLACED_COMPONENTS = ['language', 'option', 'slug', 'requestUrlService'];

    private LanguageEntry $en;
    private LanguageEntry $es;
    private LanguageEntry $it;

    /** @var array<string, Component> */
    private array $originalComponents = [];

    private ?string $savedApiKey = null;

    private bool $savedEnableTranslatedSlugs = true;

    private ?\yii\web\Response $savedResponse = null;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::REPLACED_COMPONENTS as $id) {
            $component = Plugin::getInstance()->get($id);
            if ($component instanceof Component) {
                $this->originalComponents[$id] = $component;
            }
        }
        // The router writes its redirect on the shared app's response: give each test its own.
        $this->savedResponse = \Craft::$app->getResponse();
        \Craft::$app->set('response', new Response());
        $settings = Plugin::getInstance()->getTypedSettings();
        $this->savedApiKey = $settings->apiKey;
        $this->savedEnableTranslatedSlugs = $settings->enableTranslatedSlugs;
        $settings->apiKey = 'wg_test';
        $settings->enableTranslatedSlugs = true;

        $this->en = new LanguageEntry('en', 'en', 'English', 'English', false);
        $this->es = new LanguageEntry('es', 'es', 'Spanish', 'Español', false);
        $this->it = new LanguageEntry('it', 'it', 'Italian', 'Italiano', false);
        $this->injectLanguages();
        $this->injectSlugs([
            'es' => ['private-notes' => 'notas-privadas', 'café' => 'cafe-es', 'contact-us' => 'contacto'],
            'it' => [],
        ]);
    }

    protected function tearDown(): void
    {
        // Guarded: setUp() may have thrown before every component was captured.
        foreach ($this->originalComponents as $id => $component) {
            Plugin::getInstance()->set($id, $component);
        }
        $settings = Plugin::getInstance()->getTypedSettings();
        if (null !== $this->savedApiKey) {
            $settings->apiKey = $this->savedApiKey;
        }
        $settings->enableTranslatedSlugs = $this->savedEnableTranslatedSlugs;
        if ($this->savedResponse instanceof \yii\web\Response) {
            \Craft::$app->set('response', $this->savedResponse);
        }
        parent::tearDown();
    }

    public function testRedirectRuleOnTheSourcePathRedirectsATranslatedSlugUrl(): void
    {
        $this->request('https://example.com/es/notas-privadas?ref=menu', $this->rule('/private-notes', 'REDIRECT'));

        self::assertTrue(Plugin::getInstance()->getRequestUrlService()->isCurrentPageExcluded($this->es));
        self::assertSame('https://example.com/private-notes?ref=menu', Plugin::getInstance()->handleExcludedUrlRedirects($this->es));
    }

    public function testRedirectTargetIsPercentEncoded(): void
    {
        $this->request('https://example.com/es/cafe-es', $this->rule('/café', 'REDIRECT'));

        self::assertSame('https://example.com/caf%C3%A9', Plugin::getInstance()->handleExcludedUrlRedirects($this->es));
    }

    public function testRedirectRuleRedirectsAnUntranslatedSlugUrl(): void
    {
        $this->request('https://example.com/it/private-notes', $this->rule('/private-notes', 'REDIRECT'));

        self::assertSame('https://example.com/private-notes', Plugin::getInstance()->handleExcludedUrlRedirects($this->it));
    }

    public function testNotTranslatedRuleServesThePageUntranslatedWithoutRedirect(): void
    {
        $this->request('https://example.com/es/notas-privadas', $this->rule('/private-notes', 'NOT_TRANSLATED'));

        self::assertTrue(Plugin::getInstance()->getRequestUrlService()->isCurrentPageExcluded($this->es));
        self::assertNull(Plugin::getInstance()->handleExcludedUrlRedirects($this->es));
    }

    public function testNotFoundRuleAnswers404OnATranslatedSlugUrl(): void
    {
        $this->request('https://example.com/es/notas-privadas', $this->rule('/private-notes', 'NOT_FOUND'));

        $this->expectException(NotFoundHttpException::class);
        Plugin::getInstance()->handleExcludedUrlRedirects($this->es);
    }

    public function testRuleLimitedToOneLanguageLeavesTheOthersTranslated(): void
    {
        $rule = $this->rule('/private-notes', 'REDIRECT', [$this->es]);

        $this->request('https://example.com/es/notas-privadas', $rule);
        self::assertSame('https://example.com/private-notes', Plugin::getInstance()->handleExcludedUrlRedirects($this->es));

        $this->request('https://example.com/it/private-notes', $rule);
        self::assertFalse(Plugin::getInstance()->getRequestUrlService()->isCurrentPageExcluded($this->it));
        self::assertNull(Plugin::getInstance()->handleExcludedUrlRedirects($this->it));
    }

    public function testOtherPagesAreNotExcluded(): void
    {
        $this->request('https://example.com/es/contacto', $this->rule('/private-notes', 'REDIRECT'));

        self::assertFalse(Plugin::getInstance()->getRequestUrlService()->isCurrentPageExcluded($this->es));
        self::assertNull(Plugin::getInstance()->handleExcludedUrlRedirects($this->es));
    }

    public function testARuleMatchingOnlyTheTranslatedSlugExcludesNothing(): void
    {
        $this->request('https://example.com/es/notas-privadas', $this->rule('/notas-privadas', 'REDIRECT'));

        self::assertFalse(Plugin::getInstance()->getRequestUrlService()->isCurrentPageExcluded($this->es));
        self::assertNull(Plugin::getInstance()->handleExcludedUrlRedirects($this->es));
    }

    public function testOriginalLanguageIsNeverRedirected(): void
    {
        $this->request('https://example.com/private-notes', $this->rule('/private-notes', 'REDIRECT'));

        self::assertNull(Plugin::getInstance()->handleExcludedUrlRedirects($this->en));
    }

    public function testRouterAnswersARootRelative301CachedForADay(): void
    {
        $this->request('https://example.com/es/notas-privadas?ref=menu', $this->rule('/private-notes', 'REDIRECT'));

        $response = $this->withMethod('GET', fn (): mixed => $this->forward('es', 'notas-privadas'));

        self::assertInstanceOf(Response::class, $response);
        self::assertSame(301, $response->getStatusCode());
        self::assertSame('/private-notes?ref=menu', $response->getHeaders()->get('Location'));
        self::assertStringContainsString('max-age=86400', (string) $response->getHeaders()->get('Cache-Control'));
    }

    /**
     * The source slug of a translated page is normally sent to the translated one: an excluded page
     * must reach its exclusion behaviour first.
     */
    public function testExclusionRedirectComesBeforeTheSlugRedirect(): void
    {
        $this->request('https://example.com/es/private-notes', $this->rule('/private-notes', 'REDIRECT'));

        $response = $this->withMethod('GET', fn (): mixed => $this->forward('es', 'private-notes'));

        self::assertInstanceOf(Response::class, $response);
        self::assertSame('/private-notes', $response->getHeaders()->get('Location'));
    }

    public function testNotTranslatedPageIsNotSentToItsTranslatedSlugs(): void
    {
        $this->request('https://example.com/es/private-notes', $this->rule('/private-notes', 'NOT_TRANSLATED'));

        $this->withMethod('GET', function (): void {
            try {
                $this->forward('es', 'private-notes');
            } catch (\Throwable) {
                // Craft routing runs next and has no site to resolve under the test bootstrap.
            }
        });

        self::assertNotSame(301, \Craft::$app->getResponse()->getStatusCode());
    }

    public function testSourceSlugOfATranslatedPageIsStillSentToItsTranslatedSlugs(): void
    {
        $this->request('https://example.com/es/contact-us', $this->rule('/private-notes', 'REDIRECT'));

        $response = $this->withMethod('GET', fn (): mixed => $this->forward('es', 'contact-us'));

        self::assertInstanceOf(Response::class, $response);
        self::assertSame('/es/contacto', $response->getHeaders()->get('Location'));
    }

    public function testRouterDoesNotRedirectAForm(): void
    {
        $this->request('https://example.com/es/notas-privadas', $this->rule('/private-notes', 'REDIRECT'));

        $this->withMethod('POST', function (): void {
            try {
                $this->forward('es', 'notas-privadas');
            } catch (\Throwable) {
                // Craft routing runs next and has no site to resolve under the test bootstrap.
            }
        });

        self::assertNotSame(301, \Craft::$app->getResponse()->getStatusCode());
    }

    public function testRouterServesThePageWhenTheExclusionCheckFails(): void
    {
        Plugin::getInstance()->set('requestUrlService', new class extends RequestUrlService {
            public function getSourceWeglotUrl(): Url
            {
                throw new \RuntimeException('slug maps unreadable');
            }
        });

        $this->withMethod('GET', function (): void {
            try {
                $this->forward('es', 'notas-privadas');
            } catch (\Throwable $e) {
                self::assertNotSame('slug maps unreadable', $e->getMessage());
            }
        });

        self::assertNotSame(301, \Craft::$app->getResponse()->getStatusCode());
    }

    public function testRouterKeepsThe404OfANotFoundRule(): void
    {
        $this->request('https://example.com/es/notas-privadas', $this->rule('/private-notes', 'NOT_FOUND'));

        $this->expectException(NotFoundHttpException::class);
        $this->withMethod('GET', fn (): mixed => $this->forward('es', 'notas-privadas'));
    }

    /**
     * @param list<LanguageEntry>|null $languages null = every language
     *
     * @return list<array{0: Regex, 1: list<LanguageEntry>|null, 2: string, 3: null}>
     */
    private function rule(string $path, string $behaviour, ?array $languages = null): array
    {
        return [[new Regex(RegexEnum::START_WITH, $path), $languages, $behaviour, null]];
    }

    /**
     * A RequestUrlService on a fixed URL; the source Url object goes through the real
     * createUrlObject(), so exclusions reach it through the option service like in production.
     *
     * @param list<array{0: Regex, 1: list<LanguageEntry>|null, 2: string, 3: null}> $excludeUrls
     */
    private function request(string $requestUrl, array $excludeUrls): void
    {
        Plugin::getInstance()->set('option', new class($excludeUrls) extends OptionService {
            /** @param array<int, mixed> $excludeUrls */
            public function __construct(private readonly array $excludeUrls)
            {
                parent::__construct();
            }

            /** @return array<int, mixed> */
            public function getExcludeUrls(): array
            {
                return $this->excludeUrls;
            }

            public function getOption(string $key): string|array|null
            {
                return null;
            }
        });

        $url = new Url($requestUrl, $this->en, [$this->es, $this->it], '', $excludeUrls, []);
        Plugin::getInstance()->set('requestUrlService', new class($url) extends RequestUrlService {
            public function __construct(private readonly Url $url)
            {
                parent::__construct();
            }

            public function getWeglotUrl(): Url
            {
                return $this->url;
            }
        });
    }

    private function injectLanguages(): void
    {
        Plugin::getInstance()->set('language', new class($this->en, [$this->es, $this->it]) extends LanguageService {
            /** @param list<LanguageEntry> $destinations */
            public function __construct(private readonly LanguageEntry $original, private readonly array $destinations)
            {
                parent::__construct();
            }

            public function getOriginalLanguage(): LanguageEntry
            {
                return $this->original;
            }

            /** @return list<LanguageEntry> */
            public function getDestinationLanguages(?bool $allowPrivate = null): array
            {
                return $this->destinations;
            }

            public function getLanguageFromExternal(string $externalCode): ?LanguageEntry
            {
                foreach ([$this->original, ...$this->destinations] as $language) {
                    if ($language->getExternalCode() === $externalCode) {
                        return $language;
                    }
                }

                return null;
            }
        });
    }

    /**
     * @param array<string, array<string, string>> $forward language code => [source slug => translated slug]
     */
    private function injectSlugs(array $forward): void
    {
        Plugin::getInstance()->set('slug', new class($forward) extends SlugService {
            /** @param array<string, array<string, string>> $forward */
            public function __construct(private readonly array $forward)
            {
                parent::__construct();
            }

            public function getSlugMapsFromCacheWithApiKey(string $apiKey, array $destinationLanguages): array
            {
                $maps = [];
                foreach ($this->forward as $code => $map) {
                    $maps[$code] = ['forward' => $map, 'reverse' => array_flip($map)];
                }

                return $maps;
            }
        });
    }

    private function forward(string $lang, string $rest): mixed
    {
        // No Craft site exists under the test bootstrap: the slug redirects need a base path.
        $controller = new class('router', Plugin::getInstance()) extends RouterController {
            protected function languageRedirectBasePath(): string
            {
                return '';
            }
        };

        return $controller->actionForward($lang, $rest);
    }

    /**
     * @param \Closure(): mixed $call
     */
    private function withMethod(string $method, \Closure $call): mixed
    {
        $originalMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        $_SERVER['REQUEST_METHOD'] = $method;
        try {
            return $call();
        } finally {
            if (null === $originalMethod) {
                unset($_SERVER['REQUEST_METHOD']);
            } else {
                $_SERVER['REQUEST_METHOD'] = $originalMethod;
            }
        }
    }
}
