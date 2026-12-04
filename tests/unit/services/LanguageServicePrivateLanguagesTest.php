<?php

declare(strict_types=1);

namespace weglot\craftweglot\tests\unit\services;

use craft\base\Component;
use PHPUnit\Framework\TestCase;
use weglot\craftweglot\Plugin;
use weglot\craftweglot\services\LanguageService;
use weglot\craftweglot\services\OptionService;
use weglot\craftweglot\services\RequestUrlService;
use Weglot\Vendor\Weglot\Client\Api\LanguageCollection;
use Weglot\Vendor\Weglot\Client\Api\LanguageEntry;

final class LanguageServicePrivateLanguagesTest extends TestCase
{
    private const REPLACED_COMPONENTS = ['language', 'option', 'requestUrlService'];

    /** @var array<string, Component> */
    private array $originalComponents = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::REPLACED_COMPONENTS as $id) {
            $component = Plugin::getInstance()->get($id);
            if ($component instanceof Component) {
                $this->originalComponents[$id] = $component;
            }
        }
        $this->injectLanguageCatalog(['en', 'fr', 'nl', 'ar', 'sv']);
    }

    protected function tearDown(): void
    {
        // Guarded: setUp() may have thrown before every component was captured.
        foreach ($this->originalComponents as $id => $component) {
            Plugin::getInstance()->set($id, $component);
        }
        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // The `languages` option, as the API returns it
    // -------------------------------------------------------------------------

    public function testPrivateLanguagesAreLeftOutForVisitors(): void
    {
        $this->injectOptions('languages', [
            ['language_to' => 'fr', 'enabled' => true],
            ['language_to' => 'nl', 'enabled' => false],
            ['language_to' => 'ar', 'enabled' => false],
        ]);

        self::assertSame(['fr'], $this->destinationCodes(false));
    }

    public function testPrivateLanguagesAreKeptWhenPrivateIsAllowed(): void
    {
        $this->injectOptions('languages', [
            ['language_to' => 'fr', 'enabled' => true],
            ['language_to' => 'nl', 'enabled' => false],
        ]);

        self::assertSame(['fr', 'nl'], $this->destinationCodes(true));
    }

    public function testPublicFlagIsReadWhenEnabledIsAbsent(): void
    {
        $this->injectOptions('languages', [
            ['language_to' => 'fr', 'public' => true],
            ['language_to' => 'nl', 'public' => false],
        ]);

        self::assertSame(['fr'], $this->destinationCodes(false));
    }

    public function testEnabledFlagWinsOverPublicFlag(): void
    {
        $this->injectOptions('languages', [
            ['language_to' => 'nl', 'enabled' => false, 'public' => true],
            ['language_to' => 'sv', 'enabled' => true, 'public' => false],
        ]);

        self::assertSame(['sv'], $this->destinationCodes(false));
    }

    public function testLanguageWithoutAnyFlagStaysPublic(): void
    {
        $this->injectOptions('languages', [
            ['language_to' => 'fr'],
            ['language_to' => 'nl', 'enabled' => null],
        ]);

        self::assertSame(['fr', 'nl'], $this->destinationCodes(false));
    }

    public function testZeroFlagValuesMeanPrivate(): void
    {
        $this->injectOptions('languages', [
            ['language_to' => 'fr', 'enabled' => 1],
            ['language_to' => 'nl', 'enabled' => 0],
            ['language_to' => 'ar', 'enabled' => '0'],
        ]);

        self::assertSame(['fr'], $this->destinationCodes(false));
    }

    public function testLegacyStringLanguagesStayPublic(): void
    {
        $this->injectOptions('languages', 'fr|nl');

        self::assertSame(['fr', 'nl'], $this->destinationCodes(false));
    }

    // -------------------------------------------------------------------------
    // The `destination_language` option
    // -------------------------------------------------------------------------

    public function testDestinationLanguageOptionIsFilteredToo(): void
    {
        $this->injectOptions('destination_language', [
            ['language_to' => 'fr', 'public' => true],
            ['language_to' => 'nl', 'public' => false],
        ]);

        self::assertSame(['fr'], $this->destinationCodes(false));
        self::assertSame(['fr', 'nl'], $this->destinationCodes(true));
    }

    // -------------------------------------------------------------------------
    // Default: ask the request
    // -------------------------------------------------------------------------

    public function testDefaultHidesPrivateLanguagesWhenTheRequestMayNotPreview(): void
    {
        $this->injectOptions('languages', [
            ['language_to' => 'fr', 'enabled' => true],
            ['language_to' => 'nl', 'enabled' => false],
        ]);
        $this->injectAllowedPrivate(false);

        self::assertSame(['fr'], $this->destinationCodes(null));
    }

    public function testDefaultShowsPrivateLanguagesWhenTheRequestMayPreview(): void
    {
        $this->injectOptions('languages', [
            ['language_to' => 'fr', 'enabled' => true],
            ['language_to' => 'nl', 'enabled' => false],
        ]);
        $this->injectAllowedPrivate(true);

        self::assertSame(['fr', 'nl'], $this->destinationCodes(null));
    }

    // -------------------------------------------------------------------------
    // Fixtures
    // -------------------------------------------------------------------------

    /** @return list<string> */
    private function destinationCodes(?bool $allowPrivate): array
    {
        return array_map(
            static fn (LanguageEntry $entry): string => $entry->getInternalCode(),
            array_values(Plugin::getInstance()->getLanguage()->getDestinationLanguages($allowPrivate))
        );
    }

    /**
     * @param array<int, array<string, mixed>>|string $languages
     */
    private function injectOptions(string $key, array|string $languages): void
    {
        Plugin::getInstance()->set('option', new class($key, $languages) extends OptionService {
            /** @param array<int, array<string, mixed>>|string $languages */
            public function __construct(private readonly string $key, private readonly array|string $languages)
            {
                parent::__construct();
            }

            public function getOption(string $key): string|array|null
            {
                return match ($key) {
                    $this->key => $this->languages,
                    'language_from' => 'en',
                    default => null,
                };
            }
        });
    }

    private function injectAllowedPrivate(bool $allowed): void
    {
        Plugin::getInstance()->set('requestUrlService', new class($allowed) extends RequestUrlService {
            public function __construct(private readonly bool $allowed)
            {
                parent::__construct();
            }

            public function isAllowedPrivate(): bool
            {
                return $this->allowed;
            }
        });
    }

    /**
     * @param list<string> $codes
     */
    private function injectLanguageCatalog(array $codes): void
    {
        Plugin::getInstance()->set('language', new class($codes) extends LanguageService {
            /** @param list<string> $codes */
            public function __construct(private readonly array $codes)
            {
                parent::__construct();
            }

            public function getAllLanguages(): LanguageCollection
            {
                $collection = new LanguageCollection();
                foreach ($this->codes as $code) {
                    $collection->addOne(new LanguageEntry($code, $code, $code, $code, false));
                }

                return $collection;
            }
        });
    }
}
