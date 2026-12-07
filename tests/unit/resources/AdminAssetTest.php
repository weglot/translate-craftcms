<?php

declare(strict_types=1);

namespace weglot\craftweglot\tests\unit\resources;

use craft\web\View;
use PHPUnit\Framework\TestCase;
use weglot\craftweglot\resources\AdminAsset;

final class AdminAssetTest extends TestCase
{
    private string $savedLanguage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedLanguage = \Craft::$app->language;
    }

    protected function tearDown(): void
    {
        \Craft::$app->language = $this->savedLanguage;
        parent::tearDown();
    }

    public function testRegistersAdminJsTranslationsForTheCpLanguage(): void
    {
        \Craft::$app->language = 'fr';
        $view = new View();

        $this->bundleWithoutFiles()->registerAssetFiles($view);

        $registeredJs = implode("\n", $view->js[View::POS_BEGIN] ?? []);
        self::assertStringContainsString(
            'Craft.translations["weglot"]["Checking..."] = "Vérification…";',
            $registeredJs
        );
    }

    public function testRegistersNothingWhenTheCpLanguageIsTheSourceLanguage(): void
    {
        \Craft::$app->language = 'en-US';
        $view = new View();

        $this->bundleWithoutFiles()->registerAssetFiles($view);

        self::assertArrayNotHasKey(View::POS_BEGIN, $view->js);
    }

    /**
     * The bundle's own JS / CSS files would need a published asset path the headless test app does not
     * have; emptying them leaves registerAssetFiles() with only the translation registration to do.
     */
    private function bundleWithoutFiles(): AdminAsset
    {
        return new class extends AdminAsset {
            public function init(): void
            {
                parent::init();
                $this->js = [];
                $this->css = [];
            }
        };
    }
}
