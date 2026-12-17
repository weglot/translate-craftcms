<?php

declare(strict_types=1);

namespace weglot\craftweglot\services;

use craft\base\Component;
use craft\helpers\Json;
use craft\web\View;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\ResponseInterface;
use weglot\craftweglot\helpers\HelperApi;
use weglot\craftweglot\helpers\HelperFlagType;
use weglot\craftweglot\helpers\HelperQueryString;
use weglot\craftweglot\Plugin;
use Weglot\Vendor\Weglot\Client\Api\LanguageEntry;
use Weglot\Vendor\Weglot\Util\Regex;
use Weglot\Vendor\Weglot\Util\Regex\RegexEnum;
use Weglot\Vendor\Weglot\Util\Url;

class OptionService extends Component
{
    /**
     * @var string|array<string, mixed>|null
     */
    protected string|array|null $optionsCdn = null;

    /**
     * @var array<string, mixed>|null
     */
    protected ?array $optionsFromApi = null;

    /**
     * @var array<string, mixed>|null
     */
    private ?array $_options = null;

    public const NO_OPTIONS = 'OPTIONS_NOT_FOUND';
    private const CDN_CACHE_PREFIX = 'weglot_cache_cdn';

    /**
     * @var int
     */
    private const PUBLIC_API_KEY_CACHE_TTL = 86400;

    /**
     * @var array<string,mixed>
     */
    protected array $optionsDefault = [
        'api_key_private' => '',
        'api_key' => '',
        'language_from' => 'en',
        'languages' => [],
        'auto_switch' => false,
        'auto_switch_fallback' => null,
        'excluded_blocks' => [],
        'excluded_paths' => [],
        'custom_css' => '',
        'switchers' => [],
        'custom_settings' => [
            'translate_email' => false,
            'translate_amp' => false,
            'translate_search' => false,
            'ai_disclaimer_selector' => '',
            'button_style' => [
                'full_name' => true,
                'with_name' => true,
                'is_dropdown' => true,
                'with_flags' => true,
                'flag_type' => HelperFlagType::RECTANGLE_MAT,
                'custom_css' => '',
            ],
            'switchers' => [],
            'rtl_ltr_style' => '',
            'active_wc_reload' => true,
            'flag_css' => '',
        ],
        'media_enabled' => false,
        'external_enabled' => false,
        'page_views_enabled' => false,
        'allowed' => true,
        'has_first_settings' => true,
        'show_box_first_settings' => false,
        'version' => 1,
        // No `translation_engine` default on purpose: the API omits the field on V2
        // projects, and getTranslationEngine() falls back to 3 as the WordPress plugin
        // does. A default here would shadow that fallback and pin every project to it.
    ];

    /**
     * @var array<string,mixed>
     */
    protected array $optionsBddDefault = [
        'has_first_settings' => true,
        'show_box_first_settings' => false,
        'menu_switcher' => [],
        'custom_urls' => [],
        'flag_css' => '',
        'active_wc_reload' => true,
    ];

    /**
     * Scoped to the API key: with the key read from an environment variable, each environment
     * may resolve a different one, and a key change through .env never runs resetOptions().
     */
    public static function cdnCacheKey(string $apiKey): string
    {
        return self::CDN_CACHE_PREFIX.'_'.substr(sha1($apiKey), 0, 16);
    }

    /**
     * @return array<string,mixed>
     */
    public function getOptionsDefault(): array
    {
        return $this->optionsDefault;
    }

    /**
     * @return array<string,mixed>
     */
    public function getOptionsFromCdnWithApiKey(string $apiKey): array
    {
        if (self::NO_OPTIONS === $this->optionsCdn) {
            return ['success' => false];
        }
        if (\is_array($this->optionsCdn)) {
            return [
                'success' => true,
                'result' => $this->optionsCdn,
            ];
        }

        $cachedOptions = \Craft::$app->getCache()->get(self::cdnCacheKey($apiKey));
        if (false !== $cachedOptions) {
            if (self::NO_OPTIONS === $cachedOptions) {
                $this->optionsCdn = self::NO_OPTIONS;

                return ['success' => false];
            }
            if (\is_array($cachedOptions)) {
                $this->optionsCdn = $cachedOptions;

                return [
                    'success' => true,
                    'result' => $this->optionsCdn,
                ];
            }
        }

        $key = str_replace('wg_', '', $apiKey);
        $url = \sprintf('%s%s.json', HelperApi::getCdnUrlForKey($apiKey), $key);
        $client = $this->createHttpClient();

        try {
            $response = $client->request('GET', $url, ['timeout' => 3]);
            $statusCode = $response->getStatusCode();

            if (403 === $statusCode) {
                // Expires like a successful lookup, so a project the CDN did not know yet is
                // picked up again without a manual cache clear.
                \Craft::$app->getCache()->set(self::cdnCacheKey($apiKey), self::NO_OPTIONS, 300);
                $this->optionsCdn = self::NO_OPTIONS;

                return ['success' => false];
            }

            $body = json_decode($response->getBody()->getContents(), true);
            \Craft::$app->getCache()->set(self::cdnCacheKey($apiKey), $body, 300);

            $this->optionsCdn = $body;

            return [
                'success' => true,
                'result' => $body,
            ];
        } catch (GuzzleException $e) {
            if (!$e instanceof RequestException) {
                // A connection failure quotes the URL, whose path is the API key: log the class only.
                $errno = $e instanceof ConnectException ? ' (cURL errno '.($e->getHandlerContext()['errno'] ?? '?').')' : '';
                \Craft::warning('Weglot CDN options request failed: '.$e::class.$errno, __METHOD__);
            }
            $fallbackResponse = $this->getOptionsFromApiWithApiKey($this->getApiKeyPrivate()); // Assurez-vous que getApiKeyPrivate() existe

            return [
                'success' => $fallbackResponse['success'],
                'result' => $fallbackResponse['result'],
            ];
        }
    }

    /**
     * @return array{success: true, result: array<string, mixed>}|array{success: false, result: array<string, mixed>}
     */
    public function getOptionsFromApiWithApiKey(string $apiKey): array
    {
        if (null !== $this->optionsFromApi) {
            return [
                'success' => true,
                'result' => $this->optionsFromApi,
            ];
        }

        $client = $this->createHttpClient();

        if (HelperApi::isV2ApiKey($apiKey)) {
            return $this->fetchOptionsV2($client, $apiKey);
        }

        return $this->fetchOptionsV1($client, $apiKey);
    }

    /**
     * @return array{success: true, result: array<string, mixed>}|array{success: false, result: array<string, mixed>}
     */
    private function fetchOptionsV1(ClientInterface $client, string $apiKey): array
    {
        $url = \sprintf('%s/projects/settings?api_key=%s', HelperApi::getApiUrl(), $apiKey);

        try {
            $response = $client->request('GET', $url, ['timeout' => 3]);

            return $this->processOptionsResponse($response->getBody()->getContents(), $apiKey);
        } catch (\Exception $e) {
            \Craft::error('Error retrieving Weglot options from API (v1): '.HelperApi::redactApiKey($e->getMessage(), $apiKey), __METHOD__);

            return ['success' => false, 'result' => $this->getOptionsDefault()];
        }
    }

    /**
     * @return array{success: true, result: array<string, mixed>}|array{success: false, result: array<string, mixed>}
     */
    private function fetchOptionsV2(ClientInterface $client, string $apiKey): array
    {
        $url = \sprintf('%s/project-settings?api_key=%s', HelperApi::getApiUrl(), $apiKey);

        try {
            $response = $client->request('GET', $url, ['timeout' => 3]);

            return $this->processOptionsResponse($response->getBody()->getContents(), $apiKey);
        } catch (\Exception $e) {
            \Craft::error('Error retrieving Weglot options from API (v2): '.HelperApi::redactApiKey($e->getMessage(), $apiKey), __METHOD__);

            return ['success' => false, 'result' => $this->getOptionsDefault()];
        }
    }

    /**
     * @return array{success: true, result: array<string, mixed>}|array{success: false, result: array<string, mixed>}
     */
    private function processOptionsResponse(string $contents, string $apiKey): array
    {
        $body = json_decode($contents, true);

        if (!\is_array($body)) {
            return ['success' => false, 'result' => $this->getOptionsDefault()];
        }

        $options = array_merge($this->optionsBddDefault, $body);
        $options['api_key_private'] = $apiKey;

        $this->optionsFromApi = $options;
        \Craft::$app->getCache()->set(self::cdnCacheKey($apiKey), $options, 300);

        return ['success' => true, 'result' => $options];
    }

    /**
     * @return array<string, mixed>
     */
    public function getOptions(): array
    {
        if (null !== $this->_options) {
            return $this->_options;
        }

        $settings = Plugin::getInstance()->getTypedSettings();
        $apiKey = $settings->getResolvedApiKey();

        if ('' === $apiKey) {
            $this->_options = $this->getOptionsDefault();

            return $this->_options;
        }

        $response = $this->getOptionsFromApiWithApiKey($apiKey);

        $this->_options = $response['success'] ? $this->mergeWithDefaults($response['result']) : $this->getOptionsDefault();

        return $this->_options;
    }

    /**
     * Flat merge, except for `custom_settings`: V2 project settings always return it
     * as an empty object, which a flat merge would use to wipe the nested defaults.
     *
     * @param array<string,mixed> $result
     *
     * @return array<string,mixed>
     */
    private function mergeWithDefaults(array $result): array
    {
        $defaults = $this->getOptionsDefault();
        $options = array_merge($defaults, $result);

        $defaultCustomSettings = $defaults['custom_settings'] ?? null;
        $customSettings = $result['custom_settings'] ?? null;

        $options['custom_settings'] = array_merge(
            \is_array($defaultCustomSettings) ? $defaultCustomSettings : [],
            \is_array($customSettings) ? $customSettings : []
        );

        return $options;
    }

    /**
     * @return array<mixed>|null
     */
    public function getOption(string $key): string|array|int|bool|null
    {
        $options = $this->getOptions();

        return $options[$key] ?? null;
    }

    public function getVersion(): string
    {
        $options = $this->getOptions();

        return (string) ($options['versions']['translation'] ?? 1);
    }

    public function getTranslationEngine(): ?int
    {
        return (int) ($this->getOption('translation_engine') ?? 3);
    }

    private function getApiKeyPrivate(): string
    {
        return Plugin::getInstance()->getTypedSettings()->getResolvedApiKey();
    }

    public function resetOptions(): void
    {
        $cache = \Craft::$app->getCache();

        $settings = Plugin::getInstance()->getTypedSettings();
        $seed = $settings->getResolvedApiKey();

        $cache->delete(self::cdnCacheKey($seed));
        $cache->delete('weglot_public_api_key_'.substr(sha1($seed), 0, 16));
        $cache->delete('weglot_languages_limit_'.substr(sha1($seed), 0, 16));
        $cache->delete(UserApiService::workspaceCacheKey($seed));
        Plugin::getInstance()->getSlugV2()->clear($seed);

        $this->_options = null;
        $this->optionsCdn = null;
        $this->optionsFromApi = null;
    }

    /**
     * @return array<int,string>
     *
     * @throws \Exception
     */
    public function getExcludeBlocks(): array
    {
        $rawExcludeBlocks = $this->getOption('excluded_blocks') ?? [];
        $excludeBlocks = [];

        if (\is_array($rawExcludeBlocks)) {
            foreach ($rawExcludeBlocks as $block) {
                if (\is_array($block) && isset($block['value'])) {
                    $excludeBlocks[] = $block['value'];
                } elseif (\is_string($block)) {
                    $excludeBlocks[] = $block;
                }
            }
        }

        $excludeBlocks[] = '.menu-item-weglot a';

        $excludeBlocks[] = '.material-icons';
        $excludeBlocks[] = '.fas';
        $excludeBlocks[] = '.far';
        $excludeBlocks[] = '.fad';
        $excludeBlocks[] = '#yii-debug-toolbar';

        // TODO: Replace `apply_filters` with a Craft event to allow extensibility.

        return array_values(array_unique($excludeBlocks));
    }

    /**
     * @return array<int,mixed>
     *
     * @throws \Exception
     */
    public function getExcludeUrls(): array
    {
        $languageService = Plugin::getInstance()->getLanguage();

        $listExcludeUrls = $this->getOption('excluded_paths') ?? [];
        $excludeUrls = [];

        if (\is_array($listExcludeUrls) && [] !== $listExcludeUrls) {
            foreach ($listExcludeUrls as $item) {
                if (\is_array($item) && isset($item['value'], $item['type'])) {
                    $excludedLanguages = null;
                    if (isset($item['excluded_languages']) && \is_array($item['excluded_languages']) && [] !== $item['excluded_languages']) {
                        // A rule describes the project, not the viewer: an unmatched code would leave
                        // the rule at null, which the Url object reads as "every language".
                        $destinationLanguages = $languageService->getDestinationLanguages(true);
                        foreach ($item['excluded_languages'] as $excludedLanguageCode) {
                            foreach ($destinationLanguages as $langEntry) {
                                if ($langEntry->getInternalCode() === $excludedLanguageCode) {
                                    $excludedLanguages[] = $langEntry;
                                    break;
                                }
                            }
                        }
                    }

                    $regex = new Regex($item['type'], $item['value']);

                    $excludeUrls[] = [
                        $regex,
                        $excludedLanguages,
                        $item['exclusion_behavior'] ?? null,
                        $item['language_button_displayed'] ?? null,
                    ];
                }
            }
        }

        $cpTrigger = \Craft::$app->getConfig()->getGeneral()->cpTrigger;

        if (null !== $cpTrigger && '' !== $cpTrigger) {
            $excludeUrls[] = [new Regex(RegexEnum::START_WITH, '/'.$cpTrigger), null];
        }

        $excludeUrls[] = [new Regex(RegexEnum::START_WITH, '/actions/'), null];
        $excludeUrls[] = [new Regex(RegexEnum::START_WITH, '/index.php/actions/'), null];

        $excludeUrls[] = [new Regex(RegexEnum::IS_EXACTLY, '/sitemap.xsl'), null];

        // TODO: Replace with a Craft event to allow third-party extensibility.

        return $excludeUrls;
    }

    /**
     * @return string The public API key. Returns an empty string if no valid API key is found.
     */
    public function getPublicApiKey(): string
    {
        $settings = Plugin::getInstance()->getTypedSettings();
        $cacheKey = 'weglot_public_api_key_'.substr(sha1($settings->getResolvedApiKey()), 0, 16);

        $cache = \Craft::$app->getCache();
        $cached = $cache->get($cacheKey);
        if (\is_string($cached) && '' !== $cached) {
            return $cached;
        }

        // V2 project settings expose the public key as `public_key`; V1 calls it `api_key`.
        $value = $this->getOption('public_key');
        if (!\is_string($value) || '' === trim($value)) {
            $value = $this->getOption('api_key');
        }

        $publicKey = \is_string($value) ? trim($value) : '';

        if ('' !== $publicKey) {
            $cache->set($cacheKey, $publicKey, self::PUBLIC_API_KEY_CACHE_TTL);
        }

        return $publicKey;
    }

    public function generateWeglotData(): void
    {
        $apiKey = Plugin::getInstance()->getTypedSettings()->getResolvedApiKey();
        if ('' === $apiKey) {
            return;
        }

        $cache = \Craft::$app->getCache();
        $settings = $cache->get(self::cdnCacheKey($apiKey));

        if (!\is_array($settings) || [] === $settings) {
            $settings = $this->getOptions();
        }

        $toUnset = [
            'deleted_at',
            'api_key',
            'api_key_private',
            'technology_id',
            'category',
            'versions',
            'wp_user_version',
            'page_views_enabled',
            'external_enabled',
            'media_enabled',
            'translate_amp',
            'translate_search',
            'translate_email',
            'button_style',
            'translation_engine',
            'auto_switch_fallback',
            'auto_switch',
            'dynamics',
            'technology_name',
        ];
        foreach ($toUnset as $k) {
            if (\array_key_exists($k, $settings)) {
                unset($settings[$k]);
            }
            if (isset($settings['custom_settings'][$k])) {
                unset($settings['custom_settings'][$k]);
            }
        }

        try {
            $currentLanguage = Plugin::getInstance()->getRequestUrlService()->getCurrentLanguage();
            if (null !== $currentLanguage) {
                $settings['current_language'] = $currentLanguage->getInternalCode();
            }
        } catch (\Throwable) {
        }

        // The CDN switcher hides a language whose `enabled` is false unless `private_mode` is set.
        if (Plugin::getInstance()->getRequestUrlService()->isAllowedPrivate()) {
            $settings['private_mode'] = true;
        }

        $settings['switcher_links'] = [];
        try {
            foreach ($this->buildSwitcherLinks() as $switcherLink) {
                $settings['switcher_links'][$switcherLink['language']->getInternalCode()] = $switcherLink['url'];
            }

            $settings['original_path'] = Plugin::getInstance()->getRequestUrlService()->getSourcePath();
        } catch (\Throwable) {
        }

        if (!\is_array($settings['custom_settings'] ?? null)) {
            $settings['custom_settings'] = [];
        }
        if (($settings['custom_settings']['switchers'] ?? []) === []) {
            $settings['custom_settings']['switchers'] = [
                [
                    'name' => 'default',
                ],
            ];
        }

        $json = Json::htmlEncode($settings);
        $html = '<script type="application/json" id="weglot-data">'.$json.'</script>';
        \Craft::$app->getView()->registerHtml($html, View::POS_HEAD);
    }

    /**
     * The languages of the current page for a switcher rendered in a template, original first.
     *
     * `hreflang` and `lang` carry the external code, as the hreflang alternate tags do. The
     * `attributes` keep the link out of the plugin's link rewriting (`data-wg-excluded-link`) and
     * the language name out of translation (`data-wg-notranslate`).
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
     *
     * @throws \Exception
     */
    public function getSwitcherLanguages(): array
    {
        $requestUrlService = Plugin::getInstance()->getRequestUrlService();
        $originalCode = Plugin::getInstance()->getLanguage()->getOriginalLanguage()?->getInternalCode();
        $currentCode = $requestUrlService->getCurrentLanguage()?->getInternalCode() ?? $originalCode;

        $languages = [];
        foreach ($this->buildSwitcherLinks() as $switcherLink) {
            $language = $switcherLink['language'];
            $isCurrent = $language->getInternalCode() === $currentCode;

            // As in the hreflang tags: a language the current page is excluded from would link to
            // a redirect, a 404 or an untranslated page.
            if (!$isCurrent && $language->getInternalCode() !== $originalCode && $requestUrlService->isCurrentPageExcluded($language)) {
                continue;
            }

            $attributes = [
                'href' => $switcherLink['url'],
                'hreflang' => $language->getExternalCode(),
                'lang' => $language->getExternalCode(),
                'data-wg-notranslate' => true,
                'data-wg-excluded-link' => true,
            ];
            if ($isCurrent) {
                $attributes['aria-current'] = 'page';
            }

            $languages[] = [
                'code' => $language->getInternalCode(),
                'externalCode' => $language->getExternalCode(),
                'name' => $language->getLocalName(),
                'englishName' => $language->getEnglishName(),
                'url' => $switcherLink['url'],
                'current' => $isCurrent,
                'attributes' => $attributes,
            ];
        }

        return $languages;
    }

    /**
     * The switcher link of every language the visitor can see, original first.
     *
     * @return list<array{language: LanguageEntry, url: string}>
     *
     * @throws \Exception
     */
    private function buildSwitcherLinks(): array
    {
        $languageService = Plugin::getInstance()->getLanguage();
        $requestUrlService = Plugin::getInstance()->getRequestUrlService();
        $requestUrl = $requestUrlService->getWeglotUrl();
        $original = $languageService->getOriginalLanguage();
        $autoRedirect = (bool) ($this->getOption('auto_redirect') ?? $this->getOption('auto_switch') ?? false);
        $sourcePath = $requestUrlService->getSourcePath();

        $languages = $languageService->getDestinationLanguages();
        if (null !== $original) {
            array_unshift($languages, $original);
        }

        $switcherLinks = [];
        foreach ($languages as $language) {
            $link = $this->buildSwitcherLink($requestUrl, $language, $original, $sourcePath);

            if ($autoRedirect && null !== $original) {
                $isOrig = ($language->getInternalCode() === $original->getInternalCode()) ? 'true' : 'false';
                if (str_contains($link, '?')) {
                    $link = str_replace('?', "?wg-choose-original=$isOrig&", $link);
                } else {
                    $link .= "?wg-choose-original=$isOrig";
                }
            }

            $switcherLinks[] = ['language' => $language, 'url' => $link];
        }

        return $switcherLinks;
    }

    /**
     * Build the switcher link for a single language, always starting from the
     * source-language path so cross-language links use the correct per-language slug.
     */
    private function buildSwitcherLink(Url $requestUrl, LanguageEntry $lang, ?LanguageEntry $original, string $sourcePath): string
    {
        $isOriginal = $original instanceof LanguageEntry && $lang->getInternalCode() === $original->getInternalCode();

        if ($isOriginal) {
            $path = $sourcePath;
        } else {
            $externalCode = strtolower(trim($lang->getExternalCode()));
            $translatedPath = Plugin::getInstance()->getRequestUrlService()->getPathForLanguage($sourcePath, $lang);
            $path = '/'.$externalCode.$translatedPath;
        }

        // The Url object decodes its path while a slug from the API may already be encoded:
        // decoding first keeps an encoded slug from being encoded twice.
        $path = implode('/', array_map(
            static fn (string $segment): string => rawurlencode(rawurldecode($segment)),
            explode('/', $path)
        ));

        $link = $requestUrl->getHost().$path;

        // Tracking params belong to the visitor who landed here: a full-page cache would serve
        // them to every later visitor through the switcher links.
        $query = HelperQueryString::removeTrackingParams($requestUrl->getQuery() ?? '');
        if ('' !== $query) {
            $link .= '?'.$query;
        }

        $fragment = $requestUrl->getFragment();
        if (null !== $fragment && '' !== $fragment) {
            $link .= '#'.$fragment;
        }

        return $link;
    }

    /**
     * @param array<string>|string $destinationLanguages
     *
     * @return array{success:bool, result?:array<string,mixed>, code?:string, message?:string}
     */
    public function saveWeglotSettings(string $apiKey, string $languageFrom, array|string $destinationLanguages): array
    {
        if (HelperApi::isV2ApiKey($apiKey)) {
            return $this->saveWeglotSettingsV2($apiKey);
        }

        return $this->saveWeglotSettingsV1($apiKey, $languageFrom, $this->normalizeLanguageCodes($destinationLanguages));
    }

    /**
     * @param string[] $codes
     *
     * @return array{success:bool, result?:array<string,mixed>, code?:string, message?:string}
     */
    private function saveWeglotSettingsV1(string $apiKey, string $languageFrom, array $codes): array
    {
        $cdn = $this->getOptionsFromApiWithApiKey($apiKey);

        if (false === $cdn['success']) {
            return ['success' => false, 'code' => 'cdn_fetch_fail', 'message' => 'Unable to retrieve options from Weglot API.'];
        }

        $options = array_replace_recursive($this->getOptionsDefault(), $cdn['result']);

        if ('' === ($options['api_key'] ?? '')) {
            return ['success' => false, 'code' => 'missing_private_key', 'message' => 'Weglot private key not found in options.'];
        }

        $options['language_from'] = $languageFrom;
        $options['languages'] = $this->mergeDestinationLanguages($options['languages'] ?? [], $codes);

        $jsonBody = json_encode($options, \JSON_UNESCAPED_UNICODE);
        if (false === $jsonBody) {
            return ['success' => false, 'code' => 'json_encode_fail', 'message' => 'Failed to JSON encode options.'];
        }

        $url = \sprintf('%s/projects/settings?api_key=%s', HelperApi::getApiUrl(), $apiKey);

        try {
            $response = $this->createHttpClient()->request('POST', $url, [
                'timeout' => 60,
                'headers' => [
                    'technology' => 'craft',
                    'Content-Type' => 'application/json; charset=utf-8',
                ],
                'body' => $jsonBody,
            ]);

            return $this->handleSaveResponse($response, $options, $apiKey);
        } catch (\Throwable $e) {
            \Craft::error('Error while saving Weglot (v1): '.HelperApi::redactApiKey($e->getMessage(), $apiKey), __METHOD__);

            return ['success' => false, 'code' => 'api_save_exception', 'message' => 'Exception while saving Weglot options.'];
        }
    }

    /**
     * Keeps what the dashboard set on each language still selected (`enabled`, custom names
     * and code): the settings are POSTed whole, so a bare `language_to` would erase them.
     *
     * @param string[] $codes
     *
     * @return list<array<mixed>>
     */
    private function mergeDestinationLanguages(mixed $fetched, array $codes): array
    {
        $existing = [];
        foreach (\is_array($fetched) ? $fetched : [] as $item) {
            $code = \is_array($item) ? ($item['language_to'] ?? null) : null;
            if (\is_string($code)) {
                $existing[self::languageCodeKey($code)] = $item;
            }
        }

        return array_map(
            static fn (string $code): array => ['language_to' => $code] + ($existing[self::languageCodeKey($code)] ?? []),
            $codes
        );
    }

    private static function languageCodeKey(string $code): string
    {
        return strtolower(str_replace('_', '-', $code));
    }

    protected function createHttpClient(): ClientInterface
    {
        return \Craft::createGuzzleClient();
    }

    /**
     * @return array{success:bool, result?:array<string,mixed>, code?:string, message?:string}
     */
    private function saveWeglotSettingsV2(string $apiKey): array
    {
        $cdn = $this->getOptionsFromApiWithApiKey($apiKey);

        if (false === $cdn['success']) {
            return ['success' => false, 'code' => 'cdn_fetch_fail', 'message' => 'Unable to retrieve options from Weglot API.'];
        }

        // V2 project settings are owned by the Weglot dashboard and Craft edits none of them, so nothing is pushed back.
        return ['success' => true, 'result' => $cdn['result']];
    }

    /**
     * @param array<string,mixed> $options
     *
     * @return array{success:bool, result?:array<string,mixed>, code?:string, message?:string}
     */
    private function handleSaveResponse(ResponseInterface $response, array $options, string $apiKey): array
    {
        $status = $response->getStatusCode();
        $body = (string) $response->getBody();
        $decoded = json_decode($body, true);

        if ($status >= 400) {
            return ['success' => false, 'code' => 'api_save_http_error', 'message' => "HTTP error $status while saving Weglot."];
        }

        \Craft::$app->getCache()->set(self::cdnCacheKey($apiKey), $options, 300);
        $this->optionsCdn = $options;
        $this->optionsFromApi = null;
        $this->_options = null;

        return ['success' => true, 'result' => \is_array($decoded) ? $decoded : ['raw' => $body]];
    }

    /**
     * @param array<string>|string $destinationLanguages
     *
     * @return string[]
     */
    private function normalizeLanguageCodes(array|string $destinationLanguages): array
    {
        $items = \is_array($destinationLanguages) ? $destinationLanguages : [$destinationLanguages];
        $codes = [];

        foreach ($items as $item) {
            $parts = preg_split('/[|,]/', $item);
            if (false === $parts) {
                continue;
            }
            foreach ($parts as $part) {
                $part = trim($part);
                if ('' !== $part) {
                    $codes[] = $part;
                }
            }
        }

        return array_values(array_unique($codes));
    }

    public function getLanguagesLimit(?string $apiKey = null): ?int
    {
        try {
            $currentApiKey = $apiKey;
            if (null === $currentApiKey || '' === $currentApiKey) {
                $settings = Plugin::getInstance()->getTypedSettings();
                $currentApiKey = $settings->getResolvedApiKey();
            }
            if ('' === $currentApiKey) {
                return null;
            }

            $cacheKey = 'weglot_languages_limit_'.substr(sha1($currentApiKey), 0, 16);
            $cached = \Craft::$app->getCache()->get($cacheKey);
            if (\is_int($cached)) {
                return $cached;
            }

            $resp = Plugin::getInstance()->getUserApi()->getUserInfo($currentApiKey);

            if (isset($resp['succeeded']) && 1 !== (int) $resp['succeeded']) {
                return null;
            }
            $payload = $resp['answer'] ?? $resp;

            $limitRaw = $payload['languages_limit'] ?? null;
            if (null === $limitRaw) {
                return null;
            }

            $limit = (int) $limitRaw;
            if ($limit < 0) {
                $limit = 0;
            }

            \Craft::$app->getCache()->set($cacheKey, $limit, 300);

            return $limit;
        } catch (\Throwable $e) {
            \Craft::error('Error while gettingLanguagesLimit '.$e->getMessage(), __METHOD__);

            return null;
        }
    }
}
