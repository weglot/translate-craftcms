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
use weglot\craftweglot\Plugin;
use weglot\craftweglot\services\LanguageService;
use weglot\craftweglot\services\OptionService;
use weglot\craftweglot\services\UserApiService;
use Weglot\Vendor\Weglot\Client\Api\LanguageEntry;
use Weglot\Vendor\Weglot\Util\Regex;
use Weglot\Vendor\Weglot\Util\Regex\RegexEnum;

final class OptionServiceTest extends TestCase
{
    private string $savedApiKey = '';

    private ?Component $savedLanguage = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedApiKey = Plugin::getInstance()->getTypedSettings()->apiKey;
        $language = Plugin::getInstance()->get('language');
        $this->savedLanguage = $language instanceof Component ? $language : null;
        \Craft::$app->getCache()->flush();
    }

    protected function tearDown(): void
    {
        // Guarded: setUp() may have thrown before the component was captured.
        if ($this->savedLanguage instanceof Component) {
            Plugin::getInstance()->set('language', $this->savedLanguage);
        }
        Plugin::getInstance()->getTypedSettings()->apiKey = $this->savedApiKey;
        \Craft::$app->getCache()->flush();
        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // Fixtures & factories
    // -------------------------------------------------------------------------

    /**
     * Build an OptionService stub whose getOptions() returns the default options
     * merged with $overrides — bypassing all API and cache calls.
     *
     * @param array<string,mixed> $overrides
     */
    private function makeSvc(array $overrides = []): OptionService
    {
        return new class($overrides) extends OptionService {
            /** @param array<string,mixed> $overrides */
            public function __construct(private readonly array $overrides)
            {
                parent::__construct();
            }

            /** @return array<string,mixed> */
            public function getOptions(): array
            {
                return array_merge($this->getOptionsDefault(), $this->overrides);
            }
        };
    }

    /**
     * Build an OptionService whose API call is stubbed, so the real getOptions()
     * merge against the defaults is exercised.
     *
     * @param array<string,mixed> $apiResult
     */
    private function makeApiSvc(array $apiResult): OptionService
    {
        Plugin::getInstance()->getTypedSettings()->apiKey = 'sk_test';

        return new class($apiResult) extends OptionService {
            /** @param array<string,mixed> $apiResult */
            public function __construct(private readonly array $apiResult)
            {
                parent::__construct();
            }

            /** @return array{success: true, result: array<string, mixed>} */
            public function getOptionsFromApiWithApiKey(string $apiKey): array
            {
                return ['success' => true, 'result' => $this->apiResult];
            }
        };
    }

    /**
     * Inject a minimal LanguageService stub so that getExcludeUrls() does not
     * attempt real API calls when it reads Plugin::getInstance()->getLanguage().
     */
    private function injectLangStub(): void
    {
        $stub = new class extends LanguageService {
            public function getOriginalLanguage(): LanguageEntry
            {
                return new LanguageEntry('en', 'en', 'English', 'English', false);
            }
        };
        Plugin::getInstance()->set('language', $stub);
    }

    // -------------------------------------------------------------------------
    // getExcludeBlocks
    // -------------------------------------------------------------------------

    public function testGetExcludeBlocksContainsAllHardcodedEntries(): void
    {
        $svc = $this->makeSvc();
        $blocks = $svc->getExcludeBlocks();

        foreach (['.menu-item-weglot a', '.material-icons', '.fas', '.far', '.fad', '#yii-debug-toolbar'] as $expected) {
            self::assertContains($expected, $blocks);
        }
    }

    public function testGetExcludeBlocksIncludesCustomBlockFromArrayValueFormat(): void
    {
        $svc = $this->makeSvc(['excluded_blocks' => [['value' => '.my-custom-class']]]);

        self::assertContains('.my-custom-class', $svc->getExcludeBlocks());
    }

    public function testGetExcludeBlocksIncludesCustomBlockFromStringFormat(): void
    {
        $svc = $this->makeSvc(['excluded_blocks' => ['.string-block']]);

        self::assertContains('.string-block', $svc->getExcludeBlocks());
    }

    public function testGetExcludeBlocksDeduplicatesDuplicatedHardcodedEntry(): void
    {
        // Supplying a hardcoded entry via options must not create a second copy.
        $svc = $this->makeSvc(['excluded_blocks' => ['.material-icons']]);

        self::assertSame(1, substr_count(implode(',', $svc->getExcludeBlocks()), '.material-icons'));
    }

    // -------------------------------------------------------------------------
    // getExcludeUrls
    // -------------------------------------------------------------------------

    public function testGetExcludeUrlsMatchesActionsUrls(): void
    {
        $this->injectLangStub();
        $entries = $this->makeSvc()->getExcludeUrls();

        $found = false;
        foreach ($entries as $entry) {
            if (\is_array($entry) && $entry[0] instanceof Regex && $entry[0]->match('/actions/my-action')) {
                $found = true;
                break;
            }
        }

        self::assertTrue($found);
    }

    public function testGetExcludeUrlsMatchesIndexPhpActionsUrls(): void
    {
        $this->injectLangStub();
        $entries = $this->makeSvc()->getExcludeUrls();

        $found = false;
        foreach ($entries as $entry) {
            if (\is_array($entry) && $entry[0] instanceof Regex && $entry[0]->match('/index.php/actions/my-action')) {
                $found = true;
                break;
            }
        }

        self::assertTrue($found);
    }

    public function testGetExcludeUrlsLetsSitemapXmlThrough(): void
    {
        $this->injectLangStub();

        self::assertFalse($this->isExcludedByDefault('/sitemap.xml'));
    }

    public function testGetExcludeUrlsMatchesSitemapXsl(): void
    {
        $this->injectLangStub();

        self::assertTrue($this->isExcludedByDefault('/sitemap.xsl'));
    }

    private function isExcludedByDefault(string $path): bool
    {
        foreach ($this->makeSvc()->getExcludeUrls() as $entry) {
            if (\is_array($entry) && $entry[0] instanceof Regex && $entry[0]->match($path)) {
                return true;
            }
        }

        return false;
    }

    public function testGetExcludeUrlsKeepsARuleOnAPrivateLanguageScopedToThatLanguage(): void
    {
        $italian = new LanguageEntry('it', 'it', 'Italian', 'Italiano', false);
        Plugin::getInstance()->set('language', new class($italian) extends LanguageService {
            public function __construct(private readonly LanguageEntry $italian)
            {
                parent::__construct();
            }

            /** @return list<LanguageEntry> */
            public function getDestinationLanguages(?bool $allowPrivate = null): array
            {
                $french = new LanguageEntry('fr', 'fr', 'French', 'Français', false);

                return true === $allowPrivate ? [$french, $this->italian] : [$french];
            }
        });

        $entries = $this->makeSvc(['excluded_paths' => [
            ['value' => '/shop', 'type' => RegexEnum::START_WITH, 'excluded_languages' => ['it']],
        ]])->getExcludeUrls();

        // null would mean "excluded in every language", French included.
        self::assertSame([$italian], $entries[0][1]);
    }

    public function testGetExcludeUrlsEachEntryHasRegexAtIndexZero(): void
    {
        $this->injectLangStub();
        $entries = $this->makeSvc()->getExcludeUrls();

        self::assertNotEmpty($entries);
        foreach ($entries as $entry) {
            self::assertIsArray($entry);
            self::assertInstanceOf(Regex::class, $entry[0]);
        }
    }

    // -------------------------------------------------------------------------
    // saveWeglotSettings — early exits (no HTTP required)
    // -------------------------------------------------------------------------

    public function testSaveWeglotSettingsReturnsFalseWhenCdnFetchFails(): void
    {
        $svc = new class extends OptionService {
            /** @return array{success: true, result: array<string, mixed>}|array{success: false, result: array<string, mixed>} */
            public function getOptionsFromApiWithApiKey(string $apiKey): array
            {
                return ['success' => false, 'result' => []];
            }
        };

        $result = $svc->saveWeglotSettings('wg_test_key', 'en', ['fr']);

        self::assertFalse($result['success']);
        self::assertSame('cdn_fetch_fail', $result['code'] ?? null);
    }

    public function testSaveWeglotSettingsReturnsFalseWhenApiKeyMissingFromOptions(): void
    {
        $svc = new class extends OptionService {
            /** @return array{success: true, result: array<string, mixed>}|array{success: false, result: array<string, mixed>} */
            public function getOptionsFromApiWithApiKey(string $apiKey): array
            {
                return ['success' => true, 'result' => ['api_key' => '']];
            }
        };

        $result = $svc->saveWeglotSettings('wg_test_key', 'en', ['fr']);

        self::assertFalse($result['success']);
        self::assertSame('missing_private_key', $result['code'] ?? null);
    }

    public function testSaveWeglotSettingsV1KeepsTheDashboardFieldsOfEachLanguage(): void
    {
        $fetched = [
            'api_key' => 'wg_test_key',
            'languages' => [
                ['language_to' => 'fr', 'enabled' => false, 'custom_name' => 'Québécois', 'custom_local_name' => 'Québécois', 'custom_code' => 'qc'],
                ['language_to' => 'de', 'enabled' => true],
                ['language_to' => 'pt_BR', 'custom_name' => 'Brasileiro'],
            ],
        ];
        /** @var list<array{request: RequestInterface}> $history */
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{}')]));
        $stack->push(Middleware::history($history));

        $svc = new class($fetched, new Client(['handler' => $stack])) extends OptionService {
            /** @param array<string, mixed> $fetched */
            public function __construct(private readonly array $fetched, private readonly ClientInterface $client)
            {
                parent::__construct();
            }

            /** @return array{success: true, result: array<string, mixed>}|array{success: false, result: array<string, mixed>} */
            public function getOptionsFromApiWithApiKey(string $apiKey): array
            {
                return ['success' => true, 'result' => $this->fetched];
            }

            protected function createHttpClient(): ClientInterface
            {
                return $this->client;
            }
        };

        $result = $svc->saveWeglotSettings('wg_test_key', 'en', ['fr', 'pt-br', 'es']);

        self::assertTrue($result['success']);
        self::assertCount(1, $history);
        $posted = json_decode((string) $history[0]['request']->getBody(), true);
        self::assertIsArray($posted);
        self::assertSame([
            ['language_to' => 'fr', 'enabled' => false, 'custom_name' => 'Québécois', 'custom_local_name' => 'Québécois', 'custom_code' => 'qc'],
            ['language_to' => 'pt-br', 'custom_name' => 'Brasileiro'],
            ['language_to' => 'es'],
        ], $posted['languages'] ?? null);
    }

    public function testFailedOptionsRequestLogsNoApiKey(): void
    {
        $url = 'https://api.weglot.com/projects/settings?api_key=wg_secret123';
        $svc = $this->serviceWithHttp([new ConnectException('cURL error 28: Operation timed out for '.$url, new Request('GET', $url))]);
        \Craft::getLogger()->flush();

        $result = $svc->getOptionsFromApiWithApiKey('wg_secret123');

        self::assertFalse($result['success']);
        $logged = $this->loggedMessages();
        self::assertStringContainsString('Operation timed out for https://api.weglot.com/projects/settings?api_key=[redacted]', $logged);
        self::assertStringNotContainsString('secret123', $logged);
    }

    public function testCdnConnectionFailureFallsBackWithoutLoggingTheKey(): void
    {
        Plugin::getInstance()->getTypedSettings()->apiKey = 'wg_secret123';
        $cdnUrl = 'https://cdn.weglot.com/projects-settings/secret123.json';
        $apiUrl = 'https://api.weglot.com/projects/settings?api_key=wg_secret123';
        $svc = $this->serviceWithHttp([
            new ConnectException('cURL error 6: Could not resolve host for '.$cdnUrl, new Request('GET', $cdnUrl), null, ['errno' => 6]),
            new ConnectException('cURL error 6: Could not resolve host for '.$apiUrl, new Request('GET', $apiUrl)),
        ]);
        \Craft::getLogger()->flush();

        $result = $svc->getOptionsFromCdnWithApiKey('wg_secret123');

        self::assertFalse($result['success']);
        $logged = $this->loggedMessages();
        self::assertStringContainsString('Weglot CDN options request failed: GuzzleHttp\\Exception\\ConnectException (cURL errno 6)', $logged);
        self::assertStringNotContainsString('secret123', $logged);
    }

    /**
     * @param list<ConnectException|Response> $responses
     */
    private function serviceWithHttp(array $responses): OptionService
    {
        $client = new Client(['handler' => HandlerStack::create(new MockHandler($responses))]);

        return new class($client) extends OptionService {
            public function __construct(private readonly ClientInterface $client)
            {
                parent::__construct();
            }

            protected function createHttpClient(): ClientInterface
            {
                return $this->client;
            }
        };
    }

    private function loggedMessages(): string
    {
        return implode("\n", array_map(
            static fn (array $message): string => \is_string($message[0]) ? $message[0] : '',
            \Craft::getLogger()->messages
        ));
    }

    public function testSaveWeglotSettingsV2SucceedsWithoutAPrivateKeyInOptions(): void
    {
        $fetched = ['public_key' => 'pk_test', 'api_base_url' => 'https://eu.api.weglot.dev', 'language_from' => 'en'];
        $svc = new class($fetched) extends OptionService {
            /** @param array<string, mixed> $fetched */
            public function __construct(private readonly array $fetched)
            {
                parent::__construct();
            }

            /** @return array{success: true, result: array<string, mixed>}|array{success: false, result: array<string, mixed>} */
            public function getOptionsFromApiWithApiKey(string $apiKey): array
            {
                return ['success' => true, 'result' => $this->fetched];
            }
        };

        $result = $svc->saveWeglotSettings('v2_test_key', 'en', ['fr']);

        self::assertTrue($result['success']);
        self::assertSame($fetched, $result['result'] ?? null);
    }

    public function testSaveWeglotSettingsV2ReturnsFalseWhenCdnFetchFails(): void
    {
        $svc = new class extends OptionService {
            /** @return array{success: true, result: array<string, mixed>}|array{success: false, result: array<string, mixed>} */
            public function getOptionsFromApiWithApiKey(string $apiKey): array
            {
                return ['success' => false, 'result' => []];
            }
        };

        $result = $svc->saveWeglotSettings('v2_test_key', 'en', ['fr']);

        self::assertFalse($result['success']);
        self::assertSame('cdn_fetch_fail', $result['code'] ?? null);
    }

    // -------------------------------------------------------------------------
    // getTranslationEngine
    // -------------------------------------------------------------------------

    public function testGetTranslationEngineFallsBackToThreeWhenTheApiOmitsIt(): void
    {
        // V2 project settings never carry `translation_engine`; the WordPress plugin
        // falls back to 3 in the same situation.
        self::assertSame(3, $this->makeSvc()->getTranslationEngine());
    }

    public function testGetTranslationEngineReturnsConfiguredValue(): void
    {
        self::assertSame(5, $this->makeSvc(['translation_engine' => 5])->getTranslationEngine());
    }

    // -------------------------------------------------------------------------
    // getPublicApiKey
    // -------------------------------------------------------------------------

    public function testGetPublicApiKeyReturnsEmptyStringWhenApiKeyOptionIsEmpty(): void
    {
        // Default options have 'api_key' => '' → method must return ''
        self::assertSame('', $this->makeSvc()->getPublicApiKey());
    }

    public function testGetPublicApiKeyReturnsValueFromOptions(): void
    {
        $svc = $this->makeSvc(['api_key' => 'wg_live_abc123']);

        self::assertSame('wg_live_abc123', $svc->getPublicApiKey());
    }

    public function testGetPublicApiKeyReadsTheV2PublicKeyField(): void
    {
        // V2 project settings carry `public_key` and no `api_key` at all.
        $svc = $this->makeSvc(['public_key' => 'pk_live_abc123']);

        self::assertSame('pk_live_abc123', $svc->getPublicApiKey());
    }

    public function testGetPublicApiKeyFallsBackToApiKeyWhenPublicKeyIsBlank(): void
    {
        $svc = $this->makeSvc(['public_key' => '', 'api_key' => 'wg_live_abc123']);

        self::assertSame('wg_live_abc123', $svc->getPublicApiKey());
    }

    // -------------------------------------------------------------------------
    // getOptions — merge against the defaults
    // -------------------------------------------------------------------------

    public function testEmptyCustomSettingsFromApiKeepsTheNestedDefaults(): void
    {
        // V2 project settings always return `custom_settings` as an empty object.
        $customSettings = $this->makeApiSvc(['custom_settings' => []])->getOption('custom_settings');

        self::assertIsArray($customSettings);
        self::assertArrayHasKey('button_style', $customSettings);
        self::assertArrayHasKey('ai_disclaimer_selector', $customSettings);
    }

    public function testCustomSettingsFromApiOverrideTheDefaultsWithoutDroppingThem(): void
    {
        $customSettings = $this->makeApiSvc([
            'custom_settings' => ['translate_search' => true],
        ])->getOption('custom_settings');

        self::assertIsArray($customSettings);
        self::assertTrue($customSettings['translate_search']);
        self::assertArrayHasKey('button_style', $customSettings);
    }

    public function testTopLevelApiValuesStillOverrideTheDefaults(): void
    {
        $svc = $this->makeApiSvc(['language_from' => 'fr', 'media_enabled' => true]);

        self::assertSame('fr', $svc->getOption('language_from'));
        self::assertTrue($svc->getOption('media_enabled'));
    }

    // -------------------------------------------------------------------------
    // resetOptions
    // -------------------------------------------------------------------------

    public function testResetOptionsClearsTheWorkspaceSlugCache(): void
    {
        Plugin::getInstance()->getTypedSettings()->apiKey = 'sk_abc123';
        $cacheKey = UserApiService::workspaceCacheKey('sk_abc123');
        \Craft::$app->getCache()->set($cacheKey, 'my-workspace');

        (new OptionService())->resetOptions();

        self::assertFalse(\Craft::$app->getCache()->get($cacheKey));
    }
}
