<?php

declare(strict_types=1);

namespace weglot\craftweglot;

use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\events\RegisterUrlRulesEvent;
use craft\events\TemplateEvent;
use craft\web\Request;
use craft\web\twig\variables\CraftVariable;
use craft\web\UrlManager;
use craft\web\View;
use weglot\craftweglot\helpers\DashboardHelper;
use weglot\craftweglot\helpers\HelperApi;
use weglot\craftweglot\models\Settings;
use weglot\craftweglot\services\DomCheckersService;
use weglot\craftweglot\services\DynamicsService;
use weglot\craftweglot\services\FrontEndScriptsService;
use weglot\craftweglot\services\HrefLangService;
use weglot\craftweglot\services\LanguageService;
use weglot\craftweglot\services\OptionService;
use weglot\craftweglot\services\PageViewsService;
use weglot\craftweglot\services\ParserService;
use weglot\craftweglot\services\RedirectService;
use weglot\craftweglot\services\RegexCheckersService;
use weglot\craftweglot\services\ReplaceLinkService;
use weglot\craftweglot\services\ReplaceUrlService;
use weglot\craftweglot\services\RequestUrlService;
use weglot\craftweglot\services\SlugService;
use weglot\craftweglot\services\SlugV2Service;
use weglot\craftweglot\services\TranslateService;
use weglot\craftweglot\services\UserApiService;
use weglot\craftweglot\services\VersionService;
use weglot\craftweglot\variables\WeglotVariable;
use weglot\craftweglot\web\WeglotVirtualRequest;
use Weglot\Vendor\Weglot\Client\Api\LanguageEntry;
use yii\base\Event;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class Plugin extends BasePlugin
{
    public string $schemaVersion = '1.0.0';
    public bool $hasCpSettings = true;
    public string $icon = '@weglot/craftweglot/resources/icon.svg';

    private ?Request $weglotOriginalRequest = null;

    private static bool $savingSettings = false;

    /**
     * Configures and returns an array of components and their respective services.
     *
     * @return array{
     *     components: array<string, array{'class': class-string}>
     * }
     */
    public const EVENT_REGISTER_WHITELIST_SELECTORS = 'registerWhitelistSelectors';
    public const EVENT_REGISTER_DYNAMICS_SELECTORS = 'registerDynamicsSelectors';

    /**
     * @return array{components: array<string, array{class: class-string}>}
     */
    public static function config(): array
    {
        return [
            'components' => [
                'domCheckersService' => ['class' => DomCheckersService::class],
                'frontEndScripts' => ['class' => FrontEndScriptsService::class],
                'userApi' => ['class' => UserApiService::class],
                'option' => ['class' => OptionService::class],
                'slug' => ['class' => SlugService::class],
                'slugV2' => ['class' => SlugV2Service::class],
                'language' => ['class' => LanguageService::class],
                'translateService' => ['class' => TranslateService::class],
                'parserService' => ['class' => ParserService::class],
                'regexCheckersService' => ['class' => RegexCheckersService::class],
                'requestUrlService' => ['class' => RequestUrlService::class],
                'replaceUrlService' => ['class' => ReplaceUrlService::class],
                'replaceLinkService' => ['class' => ReplaceLinkService::class],
                'hrefLangService' => ['class' => HrefLangService::class],
                'dashboardHelper' => ['class' => DashboardHelper::class],
                'pageViews' => ['class' => PageViewsService::class],
                'redirectService' => ['class' => RedirectService::class],
                'dynamics' => ['class' => DynamicsService::class],
                'versionService' => ['class' => VersionService::class],
            ],
        ];
    }

    /**
     * Initializes the plugin by setting up autoloading, aliases, and event handlers.
     */
    public function init(): void
    {
        parent::init();
        \Craft::setAlias('@weglot/craftweglot', $this->getBasePath());
        $this->attachEventHandlers();
    }

    /**
     * Synchronizes settings with Weglot after saving.
     */
    public function afterSaveSettings(): void
    {
        parent::afterSaveSettings();

        if (self::$savingSettings) {
            return;
        }

        self::$savingSettings = true;

        try {
            $settings = $this->getTypedSettings();

            $apiKey = $settings->getResolvedApiKey();
            $languageFrom = $settings->languageFrom;
            $languages = $settings->languages;
            $normalized = [];
            foreach ($languages as $item) {
                if (preg_match('/[|,\s]/', $item)) {
                    $splitResult = preg_split('/[|,\s]+/', $item, -1, \PREG_SPLIT_NO_EMPTY);
                    $parts = false !== $splitResult ? $splitResult : [];
                    foreach ($parts as $p) {
                        $cleaned = strtolower(trim($p));
                        if (preg_match('/^[a-z]{2}(-[a-z]{2})?$/i', $cleaned)) {
                            $normalized[] = $cleaned;
                        }
                    }
                } elseif ('' !== $item) {
                    $cleaned = strtolower(trim($item));
                    if (preg_match('/^[a-z]{2}(-[a-z]{2})?$/i', $cleaned)) {
                        $normalized[] = $cleaned;
                    }
                }
            }
            $languages = array_values(array_unique(array_filter($normalized)));

            if ('' === $apiKey) {
                return;
            }

            if (HelperApi::isV2ApiKey($apiKey)) {
                $apiResult = self::getInstance()->getOption()->getOptionsFromApiWithApiKey($apiKey);
                if ($apiResult['success']) {
                    $data = $apiResult['result'];
                    $languageFrom = \is_string($data['language_from'] ?? null) ? $data['language_from'] : $languageFrom;
                    $fetched = array_values(array_filter(array_column($data['languages'] ?? [], 'language_to')));
                    if ([] !== $fetched) {
                        $languages = $fetched;
                    }
                    $settings->languageFrom = $languageFrom;
                    $settings->languages = $languages;
                    \Craft::$app->getPlugins()->savePluginSettings($this, $settings->toArray());
                }
            }

            $result = self::getInstance()->getOption()->saveWeglotSettings(
                $apiKey,
                $languageFrom,
                $languages
            );

            $success = (true === $result['success']);

            if ($success) {
                if (false === $settings->hasFirstSettings) {
                    $settings->hasFirstSettings = true;
                    $settings->showBoxFirstSettings = false;

                    \Craft::$app->getPlugins()->savePluginSettings($this, $settings->toArray());

                    \Craft::$app->getSession()->set('weglot_show_first_settings_popup', true);
                }
                \Craft::$app->getSession()->setNotice(\Craft::t('weglot', 'Weglot settings synchronized successfully.'));
            } else {
                $code = $result['code'] ?? 'unknown';
                \Craft::$app->getSession()->setError(\Craft::t('weglot', 'Weglot synchronization failed ({code}).', ['code' => $code]));
            }
        } catch (\Throwable $e) {
            \Craft::error('Weglot synchronization after saving settings failed: '.$e->getMessage(), __METHOD__);
            \Craft::$app->getSession()->setError(\Craft::t('weglot', 'Error while synchronizing Weglot.'));
        } finally {
            self::$savingSettings = false;
        }
    }

    /**
     * Attaches event handlers for handling virtual requests, URL rules, and specific rendering behaviors.
     */
    private function attachEventHandlers(): void
    {
        $request = \Craft::$app->getRequest();

        // Registered for every request type so a template using `craft.weglot` never fails;
        // the variable itself returns nothing outside site requests.
        Event::on(
            CraftVariable::class,
            CraftVariable::EVENT_INIT,
            static function (Event $event): void {
                $variable = $event->sender;
                if ($variable instanceof CraftVariable) {
                    $variable->set('weglot', WeglotVariable::class);
                }
            }
        );

        Event::on(
            View::class,
            View::EVENT_BEFORE_RENDER_PAGE_TEMPLATE,
            function (TemplateEvent $event) {
                $app = \Craft::$app;
                $req = $app->getRequest();

                if (!$req->getIsSiteRequest() || $req->getIsAjax()) {
                    return;
                }

                if ($req instanceof WeglotVirtualRequest) {
                    return;
                }

                $realPath = $req->getPathInfo(true);

                $parts = array_values(array_filter(explode('/', trim($realPath, '/'))));
                $first = $parts[0] ?? null;
                if (null === $first) {
                    return;
                }

                $entries = Plugin::getInstance()->getLanguage()->getDestinationLanguages();
                $langs = Plugin::getInstance()->getLanguage()->codesFromDestinationEntries($entries, true);
                $langs = array_map(strtolower(...), $langs);
                if ([] === $langs || !\in_array($first, $langs, true)) {
                    return;
                }
                $internalPath = implode('/', \array_slice($parts, 1));

                try {
                    $settings = Plugin::getInstance()->getTypedSettings();
                    $apiKey = $settings->getResolvedApiKey();

                    $langExternal = strtolower($first);
                    if (!\in_array('', [$apiKey, $langExternal, $internalPath], true)) {
                        $rewritten = Plugin::getInstance()->getSlug()->getInternalPathIfTranslatedSlug(
                            $apiKey,
                            [$langExternal],
                            $langExternal,
                            $internalPath
                        );

                        if (null !== $rewritten && $rewritten !== $internalPath) {
                            $internalPath = $rewritten;
                        }
                    }
                } catch (\Throwable $e) {
                    \Craft::warning('VirtualRequest slug rewrite failed: '.$e->getMessage(), __METHOD__);
                }

                $this->weglotOriginalRequest = $req;
                $virtual = new WeglotVirtualRequest($internalPath, $req);
                $app->set('request', $virtual);

                // Reverse translate des paramètres GET (sans toucher aux templates)
                $this->injectReverseTranslatedQueryParams($virtual, [
                    'query' => 'query',
                ]);
            }
        );

        Event::on(
            View::class,
            View::EVENT_AFTER_RENDER_PAGE_TEMPLATE,
            function (TemplateEvent $event) {
                if ($this->weglotOriginalRequest instanceof Request) {
                    \Craft::$app->set('request', $this->weglotOriginalRequest);
                    $this->weglotOriginalRequest = null;
                }
            }
        );

        if ($request->getIsSiteRequest()) {
            Event::on(
                UrlManager::class,
                UrlManager::EVENT_REGISTER_SITE_URL_RULES,
                static function (RegisterUrlRulesEvent $e) {
                    $entries = Plugin::getInstance()->getLanguage()->getDestinationLanguages();
                    $langs = Plugin::getInstance()->getLanguage()->codesFromDestinationEntries($entries, true);

                    if ([] === $langs) {
                        return;
                    }
                    $group = strtolower(implode('|', array_map(
                        static fn (string $l): string => preg_quote($l, '#'),
                        $langs
                    )));
                    $e->rules["<lang:($group)>/actions/<action:.+>"] = 'actions/<action>';
                    $e->rules["<lang:($group)>/index.php/actions/<action:.+>"] = 'actions/<action>';

                    $e->rules["<lang:($group)>"] = 'weglot/router/forward';
                    $e->rules["<lang:($group)>/<rest:.+>"] = 'weglot/router/forward';
                }
            );
        }

        if (\Craft::$app->getRequest()->getIsCpRequest() || \Craft::$app->getRequest()->getIsConsoleRequest()) {
            return;
        }

        Event::on(
            View::class,
            View::EVENT_BEGIN_PAGE, // ou View::EVENT_HEAD si nécessaire
            function () {
                Plugin::getInstance()->getHrefLangService()->injectHrefLangTags();
                // After hreflang, which reads every language's slugs.
                Plugin::getInstance()->getSlugV2()->pushPendingRefresh();
                Plugin::getInstance()->getOption()->generateWeglotData();
                Plugin::getInstance()->getDynamics()->addDynamics();
                $this->getFrontEndScripts()->injectSwitcherAssets();
                $this->getFrontEndScripts()->injectAlgoliaScript();
                $this->getPageViews()->injectPageViewsScript();
            }
        );

        Event::on(
            View::class,
            View::EVENT_AFTER_RENDER_PAGE_TEMPLATE,
            $this->weglotInit(...)
        );

        // Prepended so a full-page cache listening on the same event stores the rewritten sitemap.
        Event::on(
            Response::class,
            Response::EVENT_AFTER_PREPARE,
            function (Event $event): void {
                if ($event->sender instanceof Response) {
                    $this->getReplaceUrlService()->rewriteSitemapResponse($event->sender);
                }
                if ($event->sender instanceof \craft\web\Response) {
                    $this->getRequestUrlService()->preventCachingPrivatePreview($event->sender);
                }
            },
            null,
            false
        );
    }

    /**
     * Initializes Weglot functionality during a template event.
     *
     * @param TemplateEvent $event the event object containing the output to be processed
     */
    public function weglotInit(TemplateEvent $event): void
    {
        $languageFrom = $this->getOption()->getOption('language_from');
        if (!\is_string($languageFrom) || '' === $languageFrom || !isset($event->output)) {
            return;
        }

        $originalLanguage = self::getInstance()->getLanguage()->getOriginalLanguage();
        $currentLanguage = self::getInstance()->getRequestUrlService()->getCurrentLanguage();

        if (null === $originalLanguage || null === $currentLanguage) {
            return;
        }

        $this->getRequestUrlService()->rememberPrivatePreview();
        $this->checkRedirect();
        $event->output = $this->getTranslateService()->processResponse($event->output);
    }

    private function checkRedirect(): void
    {
        try {
            $request = \Craft::$app->getRequest();
            if (!$request->getIsSiteRequest() || $request->getIsAjax()) {
                return;
            }

            $originalLanguage = self::getInstance()->getLanguage()->getOriginalLanguage();
            $currentLanguage = self::getInstance()->getRequestUrlService()->getCurrentLanguage();
            if (null === $originalLanguage || null === $currentLanguage) {
                return;
            }

            $this->getRedirectService()->verifyNoRedirect();

            $autoRedirect = (bool) ($this->getOption()->getOption('auto_redirect') ?? $this->getOption()->getOption('auto_switch') ?? false);
            if (!$autoRedirect) {
                return;
            }

            $this->getRedirectService()->autoRedirect();
        } catch (\Throwable $e) {
            \Craft::error('checkRedirect error: '.$e->getMessage(), __METHOD__);
        }
    }

    protected function createSettingsModel(): ?Model
    {
        return \Craft::createObject(Settings::class);
    }

    /**
     * The first destination language's home, so the admin lands on a translated page. Uses the codes
     * the `<lang>` URL rule is built from, so the link always matches it.
     *
     * @param list<string> $destinationCodes
     */
    public static function buildFrontPageUrl(string $siteBaseUrl, array $destinationCodes): string
    {
        $code = $destinationCodes[0] ?? '';
        if ('' === $code) {
            return $siteBaseUrl;
        }

        // codesFromDestinationEntries() writes regional codes as pt-BR; the URL rule matches them lowercased.
        return rtrim($siteBaseUrl, '/').'/'.strtolower($code).'/';
    }

    protected function onboardingFrontPageUrl(string $siteBaseUrl, bool $optionsLoaded): string
    {
        // A failed options fetch is not memoised: reading the languages would wait for the API again.
        if (!$optionsLoaded || '' === $siteBaseUrl) {
            return $siteBaseUrl;
        }

        try {
            $language = $this->getLanguage();
            $codes = $language->codesFromDestinationEntries($language->getDestinationLanguages(true), true);
        } catch (\Throwable $e) {
            \Craft::warning('Weglot destination languages could not be read for the onboarding link: '.$e->getMessage(), __METHOD__);

            return $siteBaseUrl;
        }

        return self::buildFrontPageUrl($siteBaseUrl, array_values($codes));
    }

    /**
     * Renders the settings HTML for the plugin configuration page.
     */
    protected function settingsHtml(): ?string
    {
        $settings = $this->getTypedSettings();
        $apiKey = $settings->getResolvedApiKey();
        $apiSettings = null;
        $cdnSettings = null;

        if ('' !== $apiKey && '0' !== $apiKey) {
            $apiSettings = self::getInstance()->getOption()->getOptionsFromApiWithApiKey($apiKey);
            $cdnSettings = self::getInstance()->getOption()->getOptionsFromCdnWithApiKey($apiKey);
        }

        $session = \Craft::$app->getSession();
        $showFirstSettingsPopup = $session->get('weglot_show_first_settings_popup', false);

        $frontPageUrl = '';
        if ($showFirstSettingsPopup) {
            $session->remove('weglot_show_first_settings_popup');
            $frontPageUrl = $this->onboardingFrontPageUrl(
                \Craft::$app->getSites()->getPrimarySite()->getBaseUrl() ?? '',
                true === ($apiSettings['success'] ?? false)
            );
        }

        return \Craft::$app->getView()->renderTemplate(
            'weglot/_settings',
            [
                'settings' => $settings,
                'apiSettings' => $apiSettings,
                'cdnSettings' => $cdnSettings,
                'showFirstSettingsPopup' => $showFirstSettingsPopup,
                'frontPageUrl' => $frontPageUrl,
                'showV1Fields' => '' !== $apiKey && str_starts_with($apiKey, 'wg_'),
            ]
        );
    }

    /**
     * @return Settings the typed settings instance
     */
    public function getTypedSettings(): Settings
    {
        $settings = $this->getSettings();
        \assert($settings instanceof Settings);

        return $settings;
    }

    /**
     * Applies the exclusion behaviour of the current page in a destination language, judged on its
     * source path: a page reached through its translated slugs is excluded like its source page.
     *
     * @param LanguageEntry $currentLanguage the language entry representing the current language being processed
     *
     * @return string|null the source-language URL to redirect to (REDIRECT behaviour), or null
     *
     * @throws NotFoundHttpException if the exclusion behavior is set to 'NOT_FOUND'
     */
    public function handleExcludedUrlRedirects(LanguageEntry $currentLanguage): ?string
    {
        $originalLanguage = self::getInstance()->getLanguage()->getOriginalLanguage();

        if (null === $originalLanguage || $originalLanguage->getInternalCode() === $currentLanguage->getInternalCode()) {
            return null;
        }

        $requestUrlService = self::getInstance()->getRequestUrlService();
        $behaviour = $requestUrlService->getSourceWeglotUrl()->getExcludeOption($currentLanguage, 'exclusion_behavior');

        if ('NOT_FOUND' === $behaviour) {
            throw new NotFoundHttpException();
        }

        // The scoped Url answers true for REDIRECT, false for NOT_TRANSLATED, and only for a
        // language an exclusion rule matched.
        if (true !== $behaviour) {
            return null;
        }

        // Encoded and with its query string, unlike the Url object's decoded path.
        return $requestUrlService->getSourceUrl();
    }

    /**
     * @param array<string,string> $map sourceParam => targetParam
     */
    private function injectReverseTranslatedQueryParams(Request $request, array $map): void
    {
        $originalLanguage = self::getInstance()->getLanguage()->getOriginalLanguage();
        $currentLanguage = self::getInstance()->getRequestUrlService()->getCurrentLanguage();

        if (
            null === $originalLanguage
            || null === $currentLanguage
            || $originalLanguage->getInternalCode() === $currentLanguage->getInternalCode()
        ) {
            return;
        }

        $queryParams = $request->getQueryParams();

        $hasChanged = false;

        foreach ($map as $sourceParam => $targetParam) {
            if (!isset($queryParams[$sourceParam])) {
                continue;
            }

            $raw = trim((string) $queryParams[$sourceParam]);
            if ('' === $raw) {
                continue;
            }

            $userKey = $sourceParam.'_user';

            if ($sourceParam === $targetParam && isset($queryParams[$userKey]) && '' !== trim((string) $queryParams[$userKey])) {
                continue;
            }

            $translated = self::getInstance()->getTranslateService()->reverseTranslateSearchQuery(
                $raw,
                $currentLanguage,
                $originalLanguage
            );

            if ($sourceParam === $targetParam) {
                $queryParams[$userKey] = $raw;
                $queryParams[$targetParam] = $translated;
                $hasChanged = true;
                continue;
            }

            if (isset($queryParams[$targetParam]) && '' !== trim((string) $queryParams[$targetParam])) {
                continue;
            }

            $queryParams[$targetParam] = $translated;
            $hasChanged = true;
        }

        if ($hasChanged) {
            $request->setQueryParams($queryParams);
        }
    }

    public function getLanguage(): LanguageService
    {
        return $this->get('language');
    }

    public function getRequestUrlService(): RequestUrlService
    {
        return $this->get('requestUrlService');
    }

    public function getTranslateService(): TranslateService
    {
        return $this->get('translateService');
    }

    public function getOption(): OptionService
    {
        return $this->get('option');
    }

    public function getSlug(): SlugService
    {
        return $this->get('slug');
    }

    public function getSlugV2(): SlugV2Service
    {
        return $this->get('slugV2');
    }

    public function getReplaceUrlService(): ReplaceUrlService
    {
        return $this->get('replaceUrlService');
    }

    public function getReplaceLinkService(): ReplaceLinkService
    {
        return $this->get('replaceLinkService');
    }

    public function getParserService(): ParserService
    {
        return $this->get('parserService');
    }

    public function getDomCheckersService(): DomCheckersService
    {
        return $this->get('domCheckersService');
    }

    public function getRegexCheckersService(): RegexCheckersService
    {
        return $this->get('regexCheckersService');
    }

    public function getFrontEndScripts(): FrontEndScriptsService
    {
        return $this->get('frontEndScripts');
    }

    public function getUserApi(): UserApiService
    {
        return $this->get('userApi');
    }

    public function getHrefLangService(): HrefLangService
    {
        return $this->get('hrefLangService');
    }

    public function getPageViews(): PageViewsService
    {
        return $this->get('pageViews');
    }

    public function getRedirectService(): RedirectService
    {
        return $this->get('redirectService');
    }

    public function getDynamics(): DynamicsService
    {
        return $this->get('dynamics');
    }
}
