<?php

declare(strict_types=1);

namespace weglot\craftweglot\tests\unit\variables;

use craft\web\Request;
use craft\web\twig\variables\CraftVariable;
use PHPUnit\Framework\TestCase;
use weglot\craftweglot\Plugin;
use weglot\craftweglot\services\OptionService;
use weglot\craftweglot\variables\WeglotVariable;

final class WeglotVariableTest extends TestCase
{
    private const LANGUAGES = [[
        'code' => 'en',
        'externalCode' => 'en',
        'name' => 'English',
        'englishName' => 'English',
        'url' => 'https://example.com/',
        'current' => true,
        'attributes' => ['href' => 'https://example.com/'],
    ]];

    private ?OptionService $originalOption = null;

    private ?bool $originalIsCpRequest = null;

    private ?bool $originalIsConsoleRequest = null;

    private string $savedApiKey = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalOption = Plugin::getInstance()->getOption();
        $this->originalIsCpRequest = $this->request()->getIsCpRequest();
        $this->originalIsConsoleRequest = $this->request()->getIsConsoleRequest();
        // PHPUnit runs on the CLI, which Yii reports as a console request unless told otherwise.
        $this->request()->setIsConsoleRequest(false);
        $this->request()->setIsCpRequest(false);
        $this->savedApiKey = Plugin::getInstance()->getTypedSettings()->apiKey;
        Plugin::getInstance()->getTypedSettings()->apiKey = 'wg_test';
    }

    protected function tearDown(): void
    {
        // Guarded: setUp() may have thrown before the properties were assigned.
        if ($this->originalOption instanceof OptionService) {
            Plugin::getInstance()->set('option', $this->originalOption);
        }
        if (null !== $this->originalIsCpRequest) {
            $this->request()->setIsCpRequest($this->originalIsCpRequest);
        }
        if (null !== $this->originalIsConsoleRequest) {
            $this->request()->setIsConsoleRequest($this->originalIsConsoleRequest);
        }
        Plugin::getInstance()->getTypedSettings()->apiKey = $this->savedApiKey;
        parent::tearDown();
    }

    public function testIsRegisteredAsCraftWeglot(): void
    {
        self::assertInstanceOf(WeglotVariable::class, (new CraftVariable())->get('weglot'));
    }

    public function testReturnsTheSwitcherLanguagesOnASiteRequest(): void
    {
        $this->useOptionService(self::LANGUAGES);

        self::assertSame(self::LANGUAGES, (new WeglotVariable())->getLanguages());
    }

    public function testReturnsNothingWithoutAnApiKey(): void
    {
        $this->useOptionService(self::LANGUAGES);
        Plugin::getInstance()->getTypedSettings()->apiKey = '';

        self::assertSame([], (new WeglotVariable())->getLanguages());
    }

    public function testReturnsNothingOnAControlPanelRequest(): void
    {
        $this->useOptionService(self::LANGUAGES);
        $this->request()->setIsCpRequest(true);

        self::assertSame([], (new WeglotVariable())->getLanguages());
    }

    public function testReturnsNothingOnAConsoleRequest(): void
    {
        $this->useOptionService(self::LANGUAGES);
        $this->request()->setIsConsoleRequest(true);

        self::assertSame([], (new WeglotVariable())->getLanguages());
    }

    public function testReturnsNothingWhenTheLanguagesCannotBeResolved(): void
    {
        $this->useOptionService(new \RuntimeException('API down'));

        self::assertSame([], (new WeglotVariable())->getLanguages());
    }

    /**
     * @param list<array<string, mixed>>|\Throwable $result
     */
    private function useOptionService(array|\Throwable $result): void
    {
        Plugin::getInstance()->set('option', new class($result) extends OptionService {
            /**
             * @param list<array<string, mixed>>|\Throwable $result
             */
            public function __construct(private readonly array|\Throwable $result)
            {
                parent::__construct();
            }

            public function getSwitcherLanguages(): array
            {
                if ($this->result instanceof \Throwable) {
                    throw $this->result;
                }

                return $this->result;
            }
        });
    }

    private function request(): Request
    {
        $request = \Craft::$app->getRequest();
        self::assertInstanceOf(Request::class, $request);

        return $request;
    }
}
