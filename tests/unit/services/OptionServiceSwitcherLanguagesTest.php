<?php

declare(strict_types=1);

namespace weglot\craftweglot\tests\unit\services;

use craft\base\Component;
use craft\helpers\Html;
use PHPUnit\Framework\TestCase;
use weglot\craftweglot\Plugin;
use weglot\craftweglot\services\LanguageService;
use weglot\craftweglot\services\OptionService;
use weglot\craftweglot\services\RequestUrlService;
use weglot\craftweglot\services\SlugService;
use Weglot\Vendor\Weglot\Client\Api\LanguageEntry;
use Weglot\Vendor\Weglot\Util\Regex;
use Weglot\Vendor\Weglot\Util\Regex\RegexEnum;
use Weglot\Vendor\Weglot\Util\Url;

final class OptionServiceSwitcherLanguagesTest extends TestCase
{
    private const REPLACED_COMPONENTS = ['requestUrlService', 'language', 'slug', 'option'];

    private LanguageEntry $en;
    private LanguageEntry $fr;
    private LanguageEntry $it;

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
        $this->it = new LanguageEntry('it', 'it', 'Italian', 'Italiano', false);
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

    public function testListsTheOriginalLanguageFirstWithItsLinkAndNames(): void
    {
        $languages = $this->switcherLanguagesFor('https://example.com/page');

        self::assertSame(['en', 'fr'], array_column($languages, 'code'));
        self::assertSame(['en', 'fr'], array_column($languages, 'externalCode'));
        self::assertSame(['English', 'Français'], array_column($languages, 'name'));
        self::assertSame(['English', 'French'], array_column($languages, 'englishName'));
        self::assertSame(['https://example.com/page', 'https://example.com/fr/page'], array_column($languages, 'url'));
    }

    public function testMarksTheOriginalLanguageCurrentOnASourcePage(): void
    {
        $languages = $this->switcherLanguagesFor('https://example.com/page');

        self::assertSame(['en' => true, 'fr' => false], array_column($languages, 'current', 'code'));
    }

    public function testMarksTheDestinationLanguageCurrentOnATranslatedPage(): void
    {
        $languages = $this->switcherLanguagesFor('https://example.com/fr/page');

        self::assertSame(['en' => false, 'fr' => true], array_column($languages, 'current', 'code'));
        self::assertSame(['https://example.com/page', 'https://example.com/fr/page'], array_column($languages, 'url'));
    }

    public function testLeavesPrivateLanguagesOutForPublicVisitors(): void
    {
        $languages = $this->switcherLanguagesFor('https://example.com/page');

        self::assertSame(['en', 'fr'], array_column($languages, 'code'));
    }

    public function testListsPrivateLanguagesForVisitorsAllowedToPreviewThem(): void
    {
        $languages = $this->switcherLanguagesFor('https://example.com/page', allowedPrivate: true);

        self::assertSame(['en', 'fr', 'it'], array_column($languages, 'code'));
    }

    public function testLeavesOutLanguagesTheCurrentPageIsExcludedFrom(): void
    {
        $languages = $this->switcherLanguagesFor('https://example.com/checkout', excludedUrls: $this->checkoutExcludedFromFrench());

        self::assertSame(['en'], array_column($languages, 'code'));
    }

    public function testKeepsTheCurrentLanguageWhenThePageIsExcludedFromIt(): void
    {
        $languages = $this->switcherLanguagesFor(
            'https://example.com/fr/checkout',
            excludedUrls: $this->checkoutExcludedFromFrench(),
            sourceUrl: 'https://example.com/checkout',
        );

        self::assertSame(['en' => false, 'fr' => true], array_column($languages, 'current', 'code'));
    }

    public function testAttributesRenderAnExcludedUntranslatedLinkWithAriaCurrentOnlyOnTheCurrentLanguage(): void
    {
        $languages = $this->switcherLanguagesFor('https://example.com/page');

        self::assertSame(
            ' href="https://example.com/page" hreflang="en" lang="en" data-wg-notranslate data-wg-excluded-link aria-current="page"',
            Html::renderTagAttributes($languages[0]['attributes'])
        );
        self::assertSame(
            ' href="https://example.com/fr/page" hreflang="fr" lang="fr" data-wg-notranslate data-wg-excluded-link',
            Html::renderTagAttributes($languages[1]['attributes'])
        );
    }

    public function testLinksEachLanguageToItsHomepageOnABareLanguagePath(): void
    {
        $languages = $this->switcherLanguagesForRequest('https://example.com/fr');

        self::assertSame(['en' => false, 'fr' => true], array_column($languages, 'current', 'code'));
        self::assertSame(['https://example.com/', 'https://example.com/fr/'], array_column($languages, 'url'));
    }

    /**
     * @param list<array{Regex, list<LanguageEntry>|null}> $excludedUrls
     *
     * @return list<array{
     *     code: string,
     *     externalCode: string,
     *     name: string,
     *     englishName: string,
     *     url: string,
     *     current: bool,
     *     attributes: array<string, string|true>,
     * }>
     */
    private function switcherLanguagesFor(string $requestUrl, bool $allowedPrivate = false, array $excludedUrls = [], ?string $sourceUrl = null): array
    {
        $destinations = [$this->fr, $this->it];
        $url = new Url($requestUrl, $this->en, $destinations, '', $excludedUrls, []);
        $source = new Url($sourceUrl ?? $requestUrl, $this->en, $destinations, '', $excludedUrls, []);

        Plugin::getInstance()->set('requestUrlService', new class($url, $source, $allowedPrivate) extends RequestUrlService {
            public function __construct(
                private readonly Url $url,
                private readonly Url $source,
                private readonly bool $allowedPrivate,
            ) {
                parent::__construct();
            }

            public function getSourceWeglotUrl(): Url
            {
                return $this->source;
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

        $this->registerLanguageAndSlugStubs();

        $service = new class extends OptionService {
            /** @return array<string, mixed> */
            public function getOptions(): array
            {
                return $this->getOptionsDefault();
            }
        };

        return $service->getSwitcherLanguages();
    }

    private function registerLanguageAndSlugStubs(): void
    {
        // Honours $allowPrivate like the real service, so a caller forcing private languages fails the tests.
        Plugin::getInstance()->set('language', new class($this->en, $this->fr, $this->it) extends LanguageService {
            public function __construct(
                private readonly LanguageEntry $original,
                private readonly LanguageEntry $public,
                private readonly LanguageEntry $private,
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
                $allowPrivate ??= Plugin::getInstance()->getRequestUrlService()->isAllowedPrivate();

                return $allowPrivate ? [$this->public, $this->private] : [$this->public];
            }
        });

        // No slug mapping in either direction keeps getSourcePath() and getPathForLanguage() off the network.
        Plugin::getInstance()->set('slug', new class extends SlugService {
            public function getRedirectPathIfUntranslated(string $apiKey, array $destinationLanguages, string $languageTo, string $pathWithoutLangPrefix): ?string
            {
                return null;
            }

            public function getInternalPathIfTranslatedSlug(string $apiKey, array $destinationLanguages, string $languageTo, string $pathWithoutLangPrefix): ?string
            {
                return null;
            }
        });
    }

    /**
     * Through the real RequestUrlService::createUrlObject(): only the request URL, the private
     * preview check and the components it reads are stubbed.
     *
     * @return list<array<string, mixed>>
     */
    private function switcherLanguagesForRequest(string $requestUrl): array
    {
        Plugin::getInstance()->set('requestUrlService', new class($requestUrl) extends RequestUrlService {
            public function __construct(private readonly string $requestUrl)
            {
                parent::__construct();
            }

            public function getFullUrl(bool $useForwardedHost = false): string
            {
                return $this->requestUrl;
            }

            public function isAllowedPrivate(): bool
            {
                return false;
            }
        });
        $this->registerLanguageAndSlugStubs();

        // Registered as the component too: createUrlObject() reads its exclusions and custom URLs.
        $service = new class extends OptionService {
            /** @return array<string, mixed> */
            public function getOptions(): array
            {
                return $this->getOptionsDefault();
            }
        };
        Plugin::getInstance()->set('option', $service);

        return $service->getSwitcherLanguages();
    }

    /**
     * @return list<array{Regex, list<LanguageEntry>}>
     */
    private function checkoutExcludedFromFrench(): array
    {
        return [[new Regex(RegexEnum::START_WITH, '/checkout'), [$this->fr]]];
    }
}
