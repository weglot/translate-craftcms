<?php

declare(strict_types=1);

namespace weglot\craftweglot\tests\unit\services;

use craft\base\Component;
use craft\web\View;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use weglot\craftweglot\Plugin;
use weglot\craftweglot\services\LanguageService;
use weglot\craftweglot\services\OptionService;
use weglot\craftweglot\services\RequestUrlService;
use weglot\craftweglot\services\SlugService;
use Weglot\Vendor\Weglot\Client\Api\LanguageEntry;
use Weglot\Vendor\Weglot\Util\Url;

final class OptionServiceSwitcherLinksTest extends TestCase
{
    private const REPLACED_COMPONENTS = ['requestUrlService', 'language', 'slug'];

    private LanguageEntry $en;
    private LanguageEntry $fr;

    /** @var array<string, Component> */
    private array $originalComponents = [];

    private string $savedApiKey = '';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::REPLACED_COMPONENTS as $id) {
            $component = Plugin::getInstance()->get($id);
            if ($component instanceof Component) {
                $this->originalComponents[$id] = $component;
            }
        }
        $this->savedApiKey = Plugin::getInstance()->getTypedSettings()->apiKey;
        Plugin::getInstance()->getTypedSettings()->apiKey = 'wg_test';
        \Craft::$app->getCache()->flush();

        $this->en = new LanguageEntry('en', 'en', 'English', 'English', false);
        $this->fr = new LanguageEntry('fr', 'fr', 'French', 'Français', false);
    }

    protected function tearDown(): void
    {
        // Guarded: setUp() may have thrown before every component was captured.
        foreach ($this->originalComponents as $id => $component) {
            Plugin::getInstance()->set($id, $component);
        }
        Plugin::getInstance()->getTypedSettings()->apiKey = $this->savedApiKey;
        \Craft::$app->getCache()->flush();
        parent::tearDown();
    }

    public function testSwitcherLinksDropTrackingParamsAndKeepTheOthers(): void
    {
        $links = $this->switcherLinksFor('https://example.com/page?page=2&gad_source=1&gad_campaignid=123', false);

        self::assertSame('https://example.com/page?page=2', $links['en']);
        self::assertSame('https://example.com/fr/page?page=2', $links['fr']);
    }

    public function testSwitcherLinksHaveNoQuestionMarkWhenOnlyTrackingParams(): void
    {
        $links = $this->switcherLinksFor('https://example.com/page?gclid=abc&utm_source=ads', false);

        self::assertSame('https://example.com/page', $links['en']);
        self::assertSame('https://example.com/fr/page', $links['fr']);
    }

    public function testAutoRedirectMarkerStartsTheQueryWhenOnlyTrackingParams(): void
    {
        $links = $this->switcherLinksFor('https://example.com/page?gclid=abc', true);

        self::assertSame('https://example.com/page?wg-choose-original=true', $links['en']);
        self::assertSame('https://example.com/fr/page?wg-choose-original=false', $links['fr']);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function encodedPathProvider(): iterable
    {
        yield 'space' => ['https://example.com/my%20page', 'https://example.com/my%20page', 'https://example.com/fr/my%20page'];
        yield 'question mark' => ['https://example.com/what%3F', 'https://example.com/what%3F', 'https://example.com/fr/what%3F'];
        yield 'hash' => ['https://example.com/a%23b', 'https://example.com/a%23b', 'https://example.com/fr/a%23b'];
        yield 'non-ASCII' => ['https://example.com/caf%C3%A9', 'https://example.com/caf%C3%A9', 'https://example.com/fr/caf%C3%A9'];
    }

    #[DataProvider('encodedPathProvider')]
    public function testSwitcherLinksKeepPathSegmentsEncoded(string $requestUrl, string $expectedEn, string $expectedFr): void
    {
        $links = $this->switcherLinksFor($requestUrl, false);

        self::assertSame($expectedEn, $links['en']);
        self::assertSame($expectedFr, $links['fr']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function translatedSlugProvider(): iterable
    {
        yield 'decoded slug' => ['page-française'];
        yield 'encoded slug' => ['page-fran%C3%A7aise'];
    }

    #[DataProvider('translatedSlugProvider')]
    public function testTranslatedSlugIsEncodedOnce(string $translatedSlug): void
    {
        $links = $this->switcherLinksFor('https://example.com/page', false, $translatedSlug);

        self::assertSame('https://example.com/page', $links['en']);
        self::assertSame('https://example.com/fr/page-fran%C3%A7aise', $links['fr']);
    }

    public function testPrivateModeIsSentWhenTheVisitorMayPreviewPrivateLanguages(): void
    {
        $data = $this->weglotDataFor('https://example.com/page', false, allowedPrivate: true);

        self::assertTrue($data['private_mode'] ?? null);
    }

    public function testPrivateModeIsNotSentToOtherVisitors(): void
    {
        $data = $this->weglotDataFor('https://example.com/page', false, allowedPrivate: false);

        self::assertArrayNotHasKey('private_mode', $data);
    }

    /**
     * @return array<string, string>
     */
    private function switcherLinksFor(string $requestUrl, bool $autoRedirect, ?string $translatedSlug = null): array
    {
        $data = $this->weglotDataFor($requestUrl, $autoRedirect, allowedPrivate: false, translatedSlug: $translatedSlug);
        self::assertIsArray($data['switcher_links']);
        // generateWeglotData() swallows a stub failure and leaves switcher_links empty.
        self::assertArrayHasKey('en', $data['switcher_links']);
        self::assertArrayHasKey('fr', $data['switcher_links']);

        /** @var array<string, string> $links */
        $links = $data['switcher_links'];

        return $links;
    }

    /**
     * @return array<mixed>
     */
    private function weglotDataFor(string $requestUrl, bool $autoRedirect, bool $allowedPrivate, ?string $translatedSlug = null): array
    {
        $this->injectStubs($requestUrl, $allowedPrivate, $translatedSlug);

        $service = new class($autoRedirect) extends OptionService {
            public function __construct(private readonly bool $autoRedirect)
            {
                parent::__construct();
            }

            /** @return array<string, mixed> */
            public function getOptions(): array
            {
                return array_merge($this->getOptionsDefault(), ['auto_redirect' => $this->autoRedirect]);
            }
        };

        $view = \Craft::$app->getView();
        $view->startHtmlBuffer();
        $service->generateWeglotData();
        $buffered = $view->clearHtmlBuffer();
        self::assertIsArray($buffered);
        self::assertArrayHasKey(View::POS_HEAD, $buffered);
        $html = implode('', $buffered[View::POS_HEAD]);

        self::assertSame(1, preg_match('#<script type="application/json" id="weglot-data">(.*)</script>#s', $html, $matches));
        $data = json_decode($matches[1], true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    private function injectStubs(string $requestUrl, bool $allowedPrivate, ?string $translatedSlug): void
    {
        $url = new Url($requestUrl, $this->en, [$this->fr], '', [], []);

        Plugin::getInstance()->set('requestUrlService', new class($url, $allowedPrivate) extends RequestUrlService {
            public function __construct(private readonly Url $url, private readonly bool $allowedPrivate)
            {
                parent::__construct();
            }

            public function isAllowedPrivate(): bool
            {
                return $this->allowedPrivate;
            }

            public function getWeglotUrl(): Url
            {
                return $this->url;
            }
        });

        Plugin::getInstance()->set('language', new class($this->en, $this->fr) extends LanguageService {
            public function __construct(
                private readonly LanguageEntry $original,
                private readonly LanguageEntry $destination,
            ) {
                parent::__construct();
            }

            public function getOriginalLanguage(): LanguageEntry
            {
                return $this->original;
            }

            /** @return list<LanguageEntry> */
            public function getDestinationLanguages(?bool $allowPrivate = null): array
            {
                return [$this->destination];
            }
        });

        // A fixed slug mapping keeps getPathForLanguage() off the network.
        Plugin::getInstance()->set('slug', new class($translatedSlug) extends SlugService {
            public function __construct(private readonly ?string $translatedSlug)
            {
                parent::__construct();
            }

            public function getRedirectPathIfUntranslated(string $apiKey, array $destinationLanguages, string $languageTo, string $pathWithoutLangPrefix): ?string
            {
                return $this->translatedSlug;
            }
        });
    }
}
