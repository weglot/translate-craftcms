<?php

declare(strict_types=1);

namespace weglot\craftweglot\tests\unit\services;

use craft\base\Component;
use PHPUnit\Framework\TestCase;
use weglot\craftweglot\Plugin;
use weglot\craftweglot\services\LanguageService;
use weglot\craftweglot\services\OptionService;
use Weglot\Vendor\Weglot\Client\Api\LanguageCollection;
use Weglot\Vendor\Weglot\Client\Api\LanguageEntry;

final class LanguageServiceCustomNamesTest extends TestCase
{
    private ?Component $originalOption = null;

    protected function setUp(): void
    {
        parent::setUp();
        $option = Plugin::getInstance()->get('option');
        $this->originalOption = $option instanceof Component ? $option : null;
    }

    protected function tearDown(): void
    {
        // Guarded: setUp() may have thrown before the component was captured.
        if ($this->originalOption instanceof Component) {
            Plugin::getInstance()->set('option', $this->originalOption);
        }
        parent::tearDown();
    }

    public function testCustomNamesFromTheLanguagesOptionAreApplied(): void
    {
        $this->injectOptions([
            'languages' => [
                ['language_to' => 'fr', 'custom_name' => 'French (Canada)', 'custom_local_name' => 'Français (Canada)'],
            ],
        ]);

        $french = $this->languageService()->getLanguageFromInternal('fr');

        self::assertNotNull($french);
        self::assertSame('French (Canada)', $french->getEnglishName());
        self::assertSame('Français (Canada)', $french->getLocalName());
    }

    public function testCustomNameIsTheLocalNameWhenNoCustomLocalNameIsSet(): void
    {
        $this->injectOptions(['languages' => [['language_to' => 'fr', 'custom_name' => 'Québécois']]]);

        $french = $this->languageService()->getLanguageFromInternal('fr');

        self::assertNotNull($french);
        self::assertSame('Québécois', $french->getEnglishName());
        self::assertSame('Québécois', $french->getLocalName());
    }

    public function testDefinitionNamesAreKeptWithoutCustomNames(): void
    {
        $this->injectOptions(['languages' => [['language_to' => 'fr', 'enabled' => true, 'custom_name' => null, 'custom_local_name' => '']]]);

        $french = $this->languageService()->getLanguageFromInternal('fr');

        self::assertNotNull($french);
        self::assertSame('French', $french->getEnglishName());
        self::assertSame('Français', $french->getLocalName());
    }

    public function testCustomCodeDoesNotChangeTheExternalCode(): void
    {
        $this->injectOptions(['languages' => [['language_to' => 'pt-br', 'custom_code' => 'br', 'custom_name' => 'Brazilian']]]);

        $service = $this->languageService();
        $portuguese = $service->getLanguageFromInternal('pt-br');

        self::assertNotNull($portuguese);
        self::assertSame('Brazilian', $portuguese->getEnglishName());
        self::assertSame('pt-br', $portuguese->getExternalCode());
        self::assertNull($service->getLanguageFromExternal('br'));
    }

    public function testDestinationLanguageWinsOverLanguages(): void
    {
        $this->injectOptions([
            'destination_language' => [['language_to' => 'fr', 'custom_name' => 'From destination_language']],
            'languages' => [['language_to' => 'fr', 'custom_name' => 'From languages']],
        ]);

        $french = $this->languageService()->getLanguageFromInternal('fr');

        self::assertNotNull($french);
        self::assertSame('From destination_language', $french->getEnglishName());
    }

    public function testLanguagesIsReadWhenDestinationLanguageIsEmpty(): void
    {
        $this->injectOptions([
            'destination_language' => [],
            'languages' => [['language_to' => 'fr', 'custom_name' => 'From languages']],
        ]);

        $french = $this->languageService()->getLanguageFromInternal('fr');

        self::assertNotNull($french);
        self::assertSame('From languages', $french->getEnglishName());
    }

    public function testCodeIsNormalisedBeforeTheLookup(): void
    {
        $this->injectOptions(['languages' => [['language_to' => 'PT_BR', 'custom_name' => 'Brazilian']]]);

        $service = $this->languageService();
        $portuguese = $service->getLanguageFromInternal('pt-br');

        self::assertNotNull($portuguese);
        self::assertSame('Brazilian', $portuguese->getEnglishName());
        self::assertNull($service->getLanguageFromInternal('PT_BR'));
    }

    public function testUnknownCodeAddsNoLanguage(): void
    {
        $this->injectOptions(['languages' => [['language_to' => 'xx', 'custom_name' => 'Unknown']]]);

        $service = $this->languageService();

        self::assertNull($service->getLanguageFromInternal('xx'));
        self::assertCount(3, $service->getAllLanguages());
    }

    public function testCustomNamesAreTrimmed(): void
    {
        $this->injectOptions(['languages' => [['language_to' => 'fr', 'custom_name' => ' Québécois ', 'custom_local_name' => "\tQuébécois\n"]]]);

        $french = $this->languageService()->getLanguageFromInternal('fr');

        self::assertNotNull($french);
        self::assertSame('Québécois', $french->getEnglishName());
        self::assertSame('Québécois', $french->getLocalName());
    }

    public function testLegacyStringLanguagesLeaveTheDefinitionsUntouched(): void
    {
        $this->injectOptions(['languages' => 'fr|pt-br']);

        $french = $this->languageService()->getLanguageFromInternal('fr');

        self::assertNotNull($french);
        self::assertSame('French', $french->getEnglishName());
        self::assertSame('Français', $french->getLocalName());
    }

    /**
     * A fresh instance with a fixed catalogue: the shared component memoises its collection,
     * and the real fetch calls the Weglot API.
     */
    private function languageService(): LanguageService
    {
        return new class extends LanguageService {
            protected function fetchLanguagesFromApi(): LanguageCollection
            {
                $collection = new LanguageCollection();
                $collection->addOne(new LanguageEntry('en', 'en', 'English', 'English', false));
                $collection->addOne(new LanguageEntry('fr', 'fr', 'French', 'Français', false));
                $collection->addOne(new LanguageEntry('pt-br', 'pt-br', 'Brazilian Portuguese', 'Português Brasileiro', false));

                return $collection;
            }
        };
    }

    /**
     * @param array<string, array<mixed>|string> $options
     */
    private function injectOptions(array $options): void
    {
        Plugin::getInstance()->set('option', new class($options) extends OptionService {
            /** @param array<string, array<mixed>|string> $options */
            public function __construct(private readonly array $options)
            {
                parent::__construct();
            }

            public function getOption(string $key): string|array|null
            {
                return $this->options[$key] ?? ('language_from' === $key ? 'en' : null);
            }
        });
    }
}
