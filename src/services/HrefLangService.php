<?php

declare(strict_types=1);

namespace weglot\craftweglot\services;

use craft\base\Component;
use craft\web\View;
use weglot\craftweglot\Plugin;
use Weglot\Vendor\Weglot\Client\Api\LanguageEntry;

class HrefLangService extends Component
{
    public function generateHrefLangTags(): string
    {
        $render = "\n";

        try {
            $requestUrlService = Plugin::getInstance()->getRequestUrlService();
            $languageService = Plugin::getInstance()->getLanguage();

            $originalLanguage = $languageService->getOriginalLanguage();

            // Crawlers never preview private languages, so hreflang lists public ones whoever is viewing.
            $publicLanguages = [];
            foreach ($languageService->getDestinationLanguages(false) as $publicLanguage) {
                $publicLanguages[$publicLanguage->getInternalCode()] = true;
            }

            // Rows start from the source-language URL so custom URLs and slugs are applied per
            // language, and exclusion rules, written on source paths, match whichever URL the page
            // was reached from.
            $sourceUrl = $requestUrlService->getSourceWeglotUrl();
            $host = (string) $sourceUrl->getHost();

            $links = [];
            $hasTranslation = false;
            foreach ($sourceUrl->getAllUrls() as $url) {
                $language = $url['language'] ?? null;
                if (!$language instanceof LanguageEntry || true === $url['excluded']) {
                    continue;
                }

                $rawHref = \is_string($url['url']) ? $url['url'] : '';
                if ('' === $rawHref) {
                    continue;
                }

                $href = explode('?', $rawHref, 2)[0];
                if ('' === $href) {
                    continue;
                }

                $isOriginal = $originalLanguage instanceof LanguageEntry
                    && $language->getInternalCode() === $originalLanguage->getInternalCode();
                if (!$isOriginal && !isset($publicLanguages[$language->getInternalCode()])) {
                    continue;
                }
                $prefix = $host.'/'.$language->getExternalCode();
                if (!$isOriginal && str_starts_with($href, $prefix.'/')) {
                    $href = $prefix.$requestUrlService->getPathForLanguage(substr($href, \strlen($prefix)), $language);
                }

                $hasTranslation = $hasTranslation || !$isOriginal;

                $links[] = '<link rel="alternate" href="'.
                           htmlspecialchars($href, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8').
                           '" hreflang="'.
                           htmlspecialchars($language->getExternalCode(), \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8').
                           "\"/>\n";
            }

            // A page excluded in every language has no alternate to announce.
            if ($hasTranslation) {
                $render .= implode('', $links);
            }
        } catch (\Throwable $e) {
            \Craft::debug('HrefLangService: '.$e->getMessage(), __METHOD__);
        }

        return $render;
    }

    public function injectHrefLangTags(): void
    {
        $pluginSettings = Plugin::getInstance()->getTypedSettings();
        if ('' === $pluginSettings->getResolvedApiKey()) {
            return;
        }

        $html = $this->generateHrefLangTags();
        if ('' !== trim($html)) {
            \Craft::$app->getView()->registerHtml($html, View::POS_HEAD);
        }
    }
}
