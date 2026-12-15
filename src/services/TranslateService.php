<?php

declare(strict_types=1);

namespace weglot\craftweglot\services;

use craft\base\Component;
use weglot\craftweglot\helpers\HelperApi;
use weglot\craftweglot\helpers\HelperQueryString;
use weglot\craftweglot\Plugin;
use Weglot\Vendor\Weglot\Client\Api\Exception\ApiError;
use Weglot\Vendor\Weglot\Client\Api\LanguageEntry;
use Weglot\Vendor\WGSimpleHtmlDom\simple_html_dom_node;

use function Weglot\Vendor\WGSimpleHtmlDom\str_get_html;

class TranslateService extends Component
{
    /** Elements the disclaimer cannot be appended to: void elements, and raw-text ones where it would break the code or markup. */
    private const NO_TEXT_ELEMENTS = [
        'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr',
        'noscript', 'script', 'style', 'template', 'textarea', 'title',
    ];

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly LanguageService $languageService,
        private readonly RequestUrlService $requestUrlService,
        private readonly ParserService $parserService,
        private readonly ReplaceUrlService $replaceUrlService,
        private readonly OptionService $optionService,
        array $config = [],
    ) {
        parent::__construct($config);
    }

    private function isJson(string $string): bool
    {
        if (
            !str_starts_with($string, '[')
            && !str_starts_with($string, '{')
        ) {
            return false;
        }

        json_decode($string);

        return \JSON_ERROR_NONE === json_last_error();
    }

    private function isXml(string $string): bool
    {
        if (!str_contains($string, '<?xml')) {
            return false;
        }

        libxml_use_internal_errors(true);
        simplexml_load_string($string);
        $errors = libxml_get_errors();
        libxml_clear_errors();

        return [] === $errors;
    }

    private function getContentType(string $content): string
    {
        if ($this->isJson($content)) {
            return 'json';
        }

        if ($this->isXml($content)) {
            return 'xml';
        }

        return 'html';
    }

    /**
     * @param string $html the input HTML content to process
     *
     * @return string the processed HTML content, potentially translated or transformed,
     *                or the original input in case of certain conditions or errors
     */
    public function processResponse(string $html): string
    {
        if (\in_array(trim($html), ['', '0'], true)) {
            return $html;
        }

        // Sitemaps are rewritten once, on the response (ReplaceUrlService::rewriteSitemapResponse()),
        // whether a template or a controller produced them; they are not sent to the Weglot API.
        if ($this->replaceUrlService->isSitemap($html)) {
            return $html;
        }

        $originalLanguage = $this->languageService->getOriginalLanguage();
        $currentLanguage = $this->requestUrlService->getCurrentLanguage();
        $type = $this->getContentType($html);

        if ($this->requestUrlService->isCurrentPageExcluded($currentLanguage)
             || $originalLanguage->getInternalCode() === $currentLanguage->getInternalCode()) {
            if ('xml' === $type || 'json' === $type) {
                return $html;
            }

            return $this->weglotRenderDom($html);
        }

        $parser = $this->parserService->getParser();

        try {
            switch ($type) {
                case 'json':
                case 'xml':
                    // Sitemaps, the only XML carrying <loc> links, never reach this point (see above).
                    return $parser->translate($html, $originalLanguage->getInternalCode(), $currentLanguage->getInternalCode());
                case 'html':
                    // TODO: Manage filters for attribute escaping (HTML, Vue.js).

                    $html = $this->injectAiDisclaimer($html);

                    $translatedContent = $parser->translate($html, $originalLanguage->getInternalCode(), $currentLanguage->getInternalCode());

                    // TODO: Integrate URL proxying and other end-processing.
                    return $this->weglotRenderDom($translatedContent);
                default:
                    // TODO: Implement a Craft event for custom content types.
                    return $html;
            }
        } catch (ApiError $e) {
            if ('json' !== $type) {
                $html .= '<!--Weglot error API : '.$this->removeComments($this->redactedMessage($e)).'-->';
            }

            return $html;
        } catch (\Exception $e) {
            if ('json' !== $type) {
                $html .= '<!--Weglot error : '.$this->removeComments($this->redactedMessage($e)).'-->';
            }

            return $html;
        }
    }

    /**
     * The comment is served to every visitor and kept by full-page caches, and the scoped
     * weglot-php client quotes the request URL, `?api_key=` included, when it cannot connect.
     */
    private function redactedMessage(\Throwable $e): string
    {
        return HelperApi::redactApiKey($e->getMessage(), Plugin::getInstance()->getTypedSettings()->getResolvedApiKey());
    }

    /**
     * @param string $html the input HTML string to be processed
     *
     * @return string the processed HTML string with modifications applied, including updated canonical tags
     *                and translation attributes
     */
    public function weglotRenderDom(string $html): string
    {
        $originalLanguage = $this->languageService->getOriginalLanguage();
        $currentLanguage = $this->requestUrlService->getCurrentLanguage();

        if ($originalLanguage->getInternalCode() !== $currentLanguage->getInternalCode()) {
            $html = $this->replaceUrlService->replaceLinkInDom($html);
        }

        $html = preg_replace('/<link\b[^>]*\brel=(?:"|\')?canonical(?:"|\')?[^>]*>/i', '', $html);
        $weglotUrl = $this->requestUrlService->getWeglotUrl();

        // An excluded page is served as its source page, wherever it was reached from.
        $canonicalUrl = $this->requestUrlService->isCurrentPageExcluded($currentLanguage)
            ? $this->requestUrlService->getSourceUrl()
            : $weglotUrl->getForLanguage($currentLanguage, true);
        if (\is_string($canonicalUrl) && '' !== $canonicalUrl) {
            // Same full-page cache leak as the switcher links, and the canonical is read by crawlers.
            $canonicalUrl = HelperQueryString::removeTrackingParamsFromUrl($canonicalUrl);
            $canonicalTag = '<link rel="canonical" href="'.htmlspecialchars($canonicalUrl, \ENT_QUOTES, 'UTF-8').'" />';

            $replaced = 0;
            $html = preg_replace('/<\/head>/i', $canonicalTag."\n</head>", (string) $html, 1, $replaced);
            if (0 === $replaced) {
                $html = $canonicalTag."\n".$html;
            }
        }

        return preg_replace_callback(
            '/<html\b([^>]*)>/i',
            static function (array $m): string {
                $attrs = $m[1];
                if (preg_match('/\btranslate\s*=\s*(["\'])(?:no|yes)\1/i', $attrs)) {
                    return '<html'.$attrs.'>';
                }

                return '<html'.$attrs.' translate="no">';
            },
            $html,
            1
        );
    }

    /**
     * @param string $html the input string potentially containing HTML comments
     *
     * @return string the input string with all HTML comments removed
     */
    private function removeComments(string $html): string
    {
        $result = preg_replace('/<!--.*?-->/s', '', $html);

        return $result ?? $html;
    }

    /**
     * @param string $html the HTML content to process
     *
     * @return string the HTML with AI disclaimer injected if applicable
     */
    private function injectAiDisclaimer(string $html): string
    {
        $customSettings = $this->optionService->getOption('custom_settings');

        $aiDisclaimerSelector = null;

        if (\is_array($customSettings) && isset($customSettings['ai_disclaimer_selector'])) {
            $aiDisclaimerSelector = $customSettings['ai_disclaimer_selector'];
        }

        if (!\is_string($aiDisclaimerSelector) || '' === trim($aiDisclaimerSelector)) {
            return $html;
        }

        $selector = trim($aiDisclaimerSelector);
        $disclaimerText = 'Translated content on this website may be generated using artificial intelligence. Learn more about AI-generated translations';

        // Same parser and flags as the Weglot parser that translates this page next, so this round trip
        // adds no change of its own and the selector gets the same CSS support; unlike
        // DOMDocument::saveHTML(), it keeps inline script bodies intact (they contained "</div>").
        $dom = str_get_html($html, true, true, \WG_DEFAULT_TARGET_CHARSET, false);
        if (false === $dom) {
            return $html;
        }

        $target = $dom->find($selector, 0);
        if (!$target instanceof simple_html_dom_node || 'root' === $target->tag) {
            \Craft::warning(\sprintf('AI disclaimer selector "%s" matched no element', $selector), __METHOD__);

            return $html;
        }
        if (\in_array($target->tag, self::NO_TEXT_ELEMENTS, true)) {
            \Craft::warning(\sprintf('AI disclaimer selector "%s" matched a <%s>, which cannot take the disclaimer text', $selector, $target->tag), __METHOD__);

            return $html;
        }

        $target->innertext .= ' '.htmlspecialchars($disclaimerText, \ENT_QUOTES, 'UTF-8');
        $translated = $dom->save();
        $dom->clear();

        return $translated;
    }

    /**
     * Reverse translate a search query from current language to original language.
     * If current language is already original, returns the query unchanged.
     */
    public function reverseTranslateSearchQuery(
        string $query,
        ?LanguageEntry $currentLanguage = null,
        ?LanguageEntry $originalLanguage = null,
    ): string {
        $query = trim($query);
        if ('' === $query) {
            return $query;
        }

        if (mb_strlen($query) > 200) {
            $query = mb_substr($query, 0, 200);
        }

        $originalLanguage ??= $this->languageService->getOriginalLanguage();
        $currentLanguage ??= $this->requestUrlService->getCurrentLanguage();

        if (
            !$originalLanguage instanceof LanguageEntry
            || !$currentLanguage instanceof LanguageEntry
            || $originalLanguage->getInternalCode() === $currentLanguage->getInternalCode()
        ) {
            return $query;
        }

        $settings = Plugin::getInstance()->getTypedSettings();
        $apiKey = $settings->getResolvedApiKey();
        if ('' === $apiKey) {
            return $query;
        }

        $cacheKey = 'weglot_reverse_search_'.sha1(
            $currentLanguage->getInternalCode().'|'.$originalLanguage->getInternalCode().'|'.$query
        );

        $cached = \Craft::$app->getCache()->get($cacheKey);
        if (\is_string($cached) && '' !== $cached) {
            return $cached;
        }

        $url = \sprintf(
            '%s/translate?api_key=%s',
            HelperApi::getApiUrl(),
            $apiKey
        );

        $requestUrl = \Craft::$app->getRequest()->getAbsoluteUrl();

        $payload = [
            'l_from' => $currentLanguage->getInternalCode(),
            'l_to' => $originalLanguage->getInternalCode(),
            'request_url' => $requestUrl,
            'words' => [
                ['w' => $query, 't' => 1],
            ],
        ];

        try {
            $client = \Craft::createGuzzleClient();
            $response = $client->request('POST', $url, [
                'timeout' => 3,
                'headers' => [
                    'Content-Type' => 'application/json; charset=utf-8',
                ],
                'body' => json_encode($payload, \JSON_UNESCAPED_UNICODE),
            ]);

            $data = json_decode((string) $response->getBody(), true);

            $translated =
                $data['to_words'][0] ??
                $data['words'][0]['w'] ??
                null;

            if (\is_string($translated) && '' !== trim($translated)) {
                $translated = trim($translated);
                \Craft::$app->getCache()->set($cacheKey, $translated, 300);

                return $translated;
            }
        } catch (\Throwable $e) {
            \Craft::warning('Reverse translate search query failed: '.HelperApi::redactApiKey($e->getMessage(), $apiKey), __METHOD__);
        }

        return $query;
    }
}
