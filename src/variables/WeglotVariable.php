<?php

declare(strict_types=1);

namespace weglot\craftweglot\variables;

use weglot\craftweglot\helpers\HelperApi;
use weglot\craftweglot\Plugin;

/**
 * `craft.weglot` in templates.
 */
class WeglotVariable
{
    /**
     * The languages of the current page, for a language switcher rendered in the template.
     * Empty outside site requests, without an API key, or when the languages cannot be resolved:
     * a switcher must never break the page it is on.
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
    public function getLanguages(): array
    {
        $request = \Craft::$app->getRequest();
        if ($request->getIsConsoleRequest() || $request->getIsCpRequest()) {
            return [];
        }

        $apiKey = Plugin::getInstance()->getTypedSettings()->getResolvedApiKey();
        if ('' === $apiKey) {
            return [];
        }

        try {
            return Plugin::getInstance()->getOption()->getSwitcherLanguages();
        } catch (\Throwable $e) {
            \Craft::warning('Language switcher languages could not be resolved: '.HelperApi::redactApiKey($e->getMessage(), $apiKey), __METHOD__);

            return [];
        }
    }
}
