<?php

declare(strict_types=1);

namespace weglot\craftweglot\tests\unit\services;

use PHPUnit\Framework\TestCase;
use weglot\craftweglot\helpers\HelperApi;
use weglot\craftweglot\helpers\HelperSwitcher;
use weglot\craftweglot\Plugin;
use weglot\craftweglot\services\FrontEndScriptsService;
use weglot\craftweglot\services\OptionService;

final class FrontEndScriptsServiceTest extends TestCase
{
    private ?OptionService $originalOption = null;

    private ?bool $savedEnableWeglotSwitcher = null;

    /** @var array<mixed>|null */
    private ?array $savedJsFiles = null;

    /** @var array<mixed>|null */
    private ?array $savedCssFiles = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalOption = Plugin::getInstance()->getOption();
        $this->savedEnableWeglotSwitcher = Plugin::getInstance()->getTypedSettings()->enableWeglotSwitcher;

        $view = \Craft::$app->getView();
        $this->savedJsFiles = $view->jsFiles;
        $this->savedCssFiles = $view->cssFiles;
        $view->jsFiles = [];
        $view->cssFiles = [];

        // Answers the switcher versions lookup from the cache, so the default switcher never hits the network.
        \Craft::$app->getCache()->set(HelperSwitcher::versionsCacheKey(), [
            'templates' => [['name' => 'default', 'hash' => 'abc123']],
        ]);

        Plugin::getInstance()->set('option', new class extends OptionService {
            /** @return array<string, mixed> */
            public function getOptions(): array
            {
                return $this->getOptionsDefault();
            }
        });
    }

    protected function tearDown(): void
    {
        // Guarded: setUp() may have thrown before every property was assigned.
        if ($this->originalOption instanceof OptionService) {
            Plugin::getInstance()->set('option', $this->originalOption);
        }
        if (null !== $this->savedEnableWeglotSwitcher) {
            Plugin::getInstance()->getTypedSettings()->enableWeglotSwitcher = $this->savedEnableWeglotSwitcher;
        }
        $view = \Craft::$app->getView();
        if (null !== $this->savedJsFiles) {
            $view->jsFiles = $this->savedJsFiles;
        }
        if (null !== $this->savedCssFiles) {
            $view->cssFiles = $this->savedCssFiles;
        }
        \Craft::$app->getCache()->delete(HelperSwitcher::versionsCacheKey());
        parent::tearDown();
    }

    public function testLoadsTheDefaultSwitcherWhenEnabled(): void
    {
        Plugin::getInstance()->getTypedSettings()->enableWeglotSwitcher = true;

        (new FrontEndScriptsService())->injectSwitcherAssets();

        self::assertStringContainsString(
            rtrim(HelperApi::getTplSwitchersUrl(), '/').'/default.abc123.min.js',
            $this->registeredFiles(\Craft::$app->getView()->jsFiles)
        );
        self::assertStringContainsString('weglot.min.css', $this->registeredFiles(\Craft::$app->getView()->cssFiles));
    }

    public function testLoadsNoSwitcherAssetWhenDisabled(): void
    {
        Plugin::getInstance()->getTypedSettings()->enableWeglotSwitcher = false;

        (new FrontEndScriptsService())->injectSwitcherAssets();

        self::assertSame([], \Craft::$app->getView()->jsFiles);
        self::assertSame([], \Craft::$app->getView()->cssFiles);
    }

    /**
     * @param array<mixed> $files
     */
    private function registeredFiles(array $files): string
    {
        $html = '';
        array_walk_recursive($files, static function (mixed $tag) use (&$html): void {
            $html .= \is_string($tag) ? $tag : '';
        });

        return $html;
    }
}
