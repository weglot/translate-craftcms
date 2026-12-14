<?php

declare(strict_types=1);

namespace weglot\craftweglot\services;

use craft\base\Component;
use weglot\craftweglot\checkers\dom\ImageSourceSet;
use weglot\craftweglot\helpers\HelperApi;
use weglot\craftweglot\Plugin;
use Weglot\Vendor\Weglot\Client\Client;
use Weglot\Vendor\Weglot\Parser\Check\Dom\ExternalLinkHref;
use Weglot\Vendor\Weglot\Parser\Check\Dom\ImageDataSource;
use Weglot\Vendor\Weglot\Parser\Check\Dom\ImageSource;
use Weglot\Vendor\Weglot\Parser\ConfigProvider\ServerConfigProvider;
use Weglot\Vendor\Weglot\Parser\TranslatingParser;

class ParserService extends Component
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly OptionService $optionService,
        private readonly DomCheckersService $domCheckersService,
        private readonly RegexCheckersService $regexCheckersService,
        array $config = [],
    ) {
        parent::__construct($config);
    }

    /**
     * @throws \Exception
     */
    public function getClient(): Client
    {
        $settings = Plugin::getInstance()->getTypedSettings();

        $version = Plugin::getInstance()->getOption()->getVersion();
        $translationEngine = Plugin::getInstance()->getOption()->getTranslationEngine();
        $apiKey = $settings->getResolvedApiKey();

        if (HelperApi::isV2ApiKey($apiKey)) {
            $apiBaseUrl = $this->optionService->getOption('api_base_url');
            $host = \is_string($apiBaseUrl) && '' !== $apiBaseUrl ? $apiBaseUrl : HelperApi::getApiUrlV2();

            $client = new Client(
                $apiKey,
                $translationEngine,
                $version,
                [
                    'host' => $host,
                    'live' => 1,
                ]
            );
            $client->getHttpClient()->addHeader('Authorization: Key '.$apiKey);

            return $client;
        }

        return new Client(
            $apiKey,
            $translationEngine,
            $version,
            [
                'host' => HelperApi::getApiUrl(),
            ]
        );
    }

    /**
     * @throws \Exception
     */
    public function getParser(): TranslatingParser
    {
        $excludeBlocks = Plugin::getInstance()->getOption()->getExcludeBlocks();
        $customSwitchers = Plugin::getInstance()->getOption()->getOption('switchers');

        $config = new ServerConfigProvider();
        try {
            $config->loadFromServer(
                Plugin::getInstance()->getRequestUrlService()->getTranslationRequestUrl(
                    \Craft::$app->getResponse()->getStatusCode()
                )
            );
        } catch (\Throwable $e) {
            // The translated URL is sent instead, and Weglot records it as a new source page.
            \Craft::warning('Source URL for the translation request could not be resolved: '.$e::class, __METHOD__);
            $config->loadFromServer();
        }

        $client = $this->getClient();
        $editorSession = \Craft::$app->getRequest()->getHeaders()->get('wg-editor-session');
        if (\is_string($editorSession) && '' !== $editorSession) {
            $editorSession = preg_replace('/[^\w\-.]/', '', $editorSession);
            if (null !== $editorSession && '' !== $editorSession) {
                $client->getHttpClient()->addHeader('editor-session: '.$editorSession);
            }
        }
        $client->getHttpClient()->addHeader('weglot-integration: Craft CMS Plugin');

        $safeCustomSwitchers = \is_array($customSwitchers) ? $customSwitchers : [];

        $parser = new TranslatingParser($client, $config, $excludeBlocks, $safeCustomSwitchers, [], []);

        $parser->getDomCheckerProvider()->addCheckers($this->domCheckersService->getDomCheckers());
        $parser->getRegexCheckerProvider()->addCheckers($this->regexCheckersService->getRegexCheckers());

        // TODO: Replace with a Craft event to allow modification of ignored nodes
        $ignoredNodes = $parser->getIgnoredNodesFormatter()->getIgnoredNodes();
        $parser->getIgnoredNodesFormatter()->setIgnoredNodes($ignoredNodes);

        $mediaEnabled = $this->optionService->getOption('media_enabled');
        $externalEnabled = $this->optionService->getOption('external_enabled');

        // Checkers are registered with a leading backslash: DomCheckerProvider builds default
        // checker names from DEFAULT_CHECKERS_NAMESPACE ('\Weglot\Vendor\...\') and
        // DomCheckersService prefixes plugin checkers the same way. ::class has no leading
        // backslash, so removeCheckers()'s array_diff would never match and the removal would be a
        // silent no-op. Prefix '\' so the media/external toggles actually take effect.
        $removeChecker = [];
        if (!(bool) $externalEnabled) {
            $removeChecker[] = '\\'.ExternalLinkHref::class;
        }

        if (!(bool) $mediaEnabled) {
            $removeChecker[] = '\\'.ImageDataSource::class;
            $removeChecker[] = '\\'.ImageSource::class;
            $removeChecker[] = '\\'.ImageSourceSet::class;
        }

        if ([] !== $removeChecker) {
            $parser->getDomCheckerProvider()->removeCheckers($removeChecker);
        }

        return $parser;
    }
}
