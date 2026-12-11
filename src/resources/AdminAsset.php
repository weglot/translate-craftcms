<?php

declare(strict_types=1);

namespace weglot\craftweglot\resources;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;
use craft\web\View;

class AdminAsset extends AssetBundle
{
    /**
     * Every Craft.t('weglot', …) key used in js/admin.js: Craft only sends the browser the
     * translations a view registers, so a key missing here stays English whatever the translation files hold.
     */
    private const JS_TRANSLATIONS = [
        'Please enter an API key.',
        'Checking...',
        'Communication error with the server.',
        'Success! The API key is valid.',
        'The API key is invalid.',
        'Resetting…',
        'An error occurred. Please try again.',
        'Yes, reset',
    ];

    public function init(): void
    {
        $this->sourcePath = __DIR__;

        $this->depends = [
            CpAsset::class,
        ];

        if (\defined('YII_DEBUG')) {
            $this->publishOptions = ['forceCopy' => true];
        }

        $this->css = [
            'vendor/selectize/selectize.css',
            'vendor/selectize/selectize.default.css',
            'css/style.css',
        ];

        $this->js = [
            'vendor/selectize/selectize.min.js',
            'vendor/xhook.min.js',
            'js/admin.js',
        ];

        parent::init();
    }

    /**
     * @param \yii\web\View $view
     *
     * @phpstan-ignore-next-line typeCoverage.paramTypeCoverage
     */
    public function registerAssetFiles($view): void
    {
        parent::registerAssetFiles($view);

        if ($view instanceof View) {
            $view->registerTranslations('weglot', self::JS_TRANSLATIONS);
        }
    }
}
