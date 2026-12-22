<?php

declare(strict_types=1);

namespace weglot\craftweglot\services;

use craft\base\Component;
use craft\web\Request;
use craft\web\Response;
use weglot\craftweglot\Plugin;
use Weglot\Vendor\Weglot\Client\Api\LanguageEntry;
use Weglot\Vendor\Weglot\Util\Url;
use yii\web\Cookie;

class RequestUrlService extends Component
{
    public const PRIVATE_COOKIE_NAME = 'weglot_allow_private';

    public const PRIVATE_COOKIE_LIFETIME = 86400 * 2;

    private const PRIVATE_QUERY_PARAM = 'weglot-private';

    private const PRIVATE_HEADER = 'Weglot-Private';

    private ?Url $weglotUrl = null;

    private ?bool $allowedPrivate = null;

    private ?string $sourcePath = null;

    private ?Url $sourceWeglotUrl = null;

    public function getFullUrl(bool $useForwardedHost = false): string
    {
        return \Craft::$app->getRequest()->getAbsoluteUrl();
    }

    /**
     * @throws \Exception
     */
    public function getWeglotUrl(): Url
    {
        if (!$this->weglotUrl instanceof Url) {
            $this->weglotUrl = $this->createUrlObject($this->getFullUrl());
        }

        return $this->weglotUrl;
    }

    public function createUrlObject(string $url): Url
    {
        $originalLanguage = Plugin::getInstance()->getLanguage()->getOriginalLanguage();
        $destinationLanguages = Plugin::getInstance()->getLanguage()->getDestinationLanguages();
        $excludeUrls = Plugin::getInstance()->getOption()->getExcludeUrls();
        $customUrls = Plugin::getInstance()->getOption()->getOption('custom_urls') ?? [];

        return new Url(
            $this->withSlashAfterBareLanguagePath($url, $destinationLanguages),
            $originalLanguage,
            $destinationLanguages,
            '',
            $excludeUrls,
            $customUrls
        );
    }

    /**
     * The Url object detects the language from the first path segment but only strips
     * `/{code}/`, so on `/es` its path stays `/es` and every URL built from it gains a second
     * `/es`. Assumes the empty path prefix passed above.
     *
     * @param LanguageEntry[] $destinationLanguages the list the Url object detects languages from
     */
    private function withSlashAfterBareLanguagePath(string $url, array $destinationLanguages): string
    {
        $beforeQuery = substr($url, 0, strcspn($url, '?#'));
        $path = parse_url($beforeQuery, \PHP_URL_PATH);
        if (!\is_string($path)) {
            return $url;
        }

        foreach ($destinationLanguages as $language) {
            if ('/'.$language->getExternalCode() === $path) {
                return $beforeQuery.'/'.substr($url, \strlen($beforeQuery));
            }
        }

        return $url;
    }

    public function getCurrentLanguage(): ?LanguageEntry
    {
        return $this->getWeglotUrl()->getCurrentLanguage();
    }

    public function handlePathDetectionAndRewrite(string $path): string
    {
        $weglotUrl = $this->getWeglotUrl();
        $currentLanguage = $weglotUrl->getCurrentLanguage();
        $originalLanguage = $weglotUrl->getDefault();

        if ($currentLanguage->getInternalCode() !== $originalLanguage->getInternalCode()) {
            if (trim($path, '/') === $currentLanguage->getExternalCode()) {
                return '/';
            }

            return $weglotUrl->getPath();
        }

        return $path;
    }

    /**
     * Whether the current visitor may see private languages. This is a preview convenience,
     * not access control: anyone can add the query parameter, as in the WordPress plugin.
     */
    public function isAllowedPrivate(): bool
    {
        return $this->allowedPrivate ??= $this->resolveAllowedPrivate();
    }

    /**
     * Keeps the preview open for two days once a visitor was allowed in. Raw and readable by
     * scripts, as the WordPress plugin's setcookie() leaves it.
     */
    public function rememberPrivatePreview(): void
    {
        $request = \Craft::$app->getRequest();
        $response = \Craft::$app->getResponse();
        if (!$this->isAllowedPrivate()
            || !$request instanceof Request
            || !$response instanceof Response
            || $request->getRawCookies()->has(self::PRIVATE_COOKIE_NAME)
        ) {
            return;
        }

        $response->getRawCookies()->add(new Cookie([
            'name' => self::PRIVATE_COOKIE_NAME,
            'value' => 'true',
            'expire' => time() + self::PRIVATE_COOKIE_LIFETIME,
            'path' => '/',
            'httpOnly' => false,
        ]));
    }

    /**
     * A full-page cache (Blitz, CDN) would otherwise serve a response built for a previewing
     * visitor, private languages, slug redirects and sitemaps included, to everyone.
     */
    public function preventCachingPrivatePreview(Response $response): void
    {
        if (!$this->isAllowedPrivate()) {
            return;
        }

        $language = Plugin::getInstance()->getLanguage();
        if (\count($language->getDestinationLanguages(true)) > \count($language->getDestinationLanguages(false))) {
            $response->setNoCacheHeaders();
        }
    }

    private function resolveAllowedPrivate(): bool
    {
        $request = \Craft::$app->getRequest();
        if (!$request instanceof Request || !$request->getIsSiteRequest()) {
            return false;
        }

        if ('1' === $request->getQueryParam(self::PRIVATE_QUERY_PARAM)
            || '1' === $request->getHeaders()->get(self::PRIVATE_HEADER)
            // Read raw: the cookie may be set by Weglot tooling without Craft's signature.
            || $request->getRawCookies()->has(self::PRIVATE_COOKIE_NAME)
        ) {
            return true;
        }

        $user = \Craft::$app->getUser();

        return $user->getIsAdmin() || $user->checkPermission('accessCp');
    }

    /**
     * @return array<int, LanguageEntry>
     */
    public function isEligibleUrl(string $url): array
    {
        return $this->createUrlObject($url)->availableInLanguages(false);
    }

    /**
     * Resolve the canonical source-language path for the current request.
     *
     * The Weglot Url object only strips the language prefix, so on a translated
     * page its path is the translated slug. When the current language is not the
     * source one, the slug is reverse-mapped back to its source form.
     */
    public function getSourcePath(): string
    {
        if (null !== $this->sourcePath) {
            return $this->sourcePath;
        }

        $currentPath = $this->getWeglotUrl()->getPath();
        if (!\is_string($currentPath) || '' === $currentPath) {
            $currentPath = '/';
        }

        $original = Plugin::getInstance()->getLanguage()->getOriginalLanguage();
        $currentLanguage = $this->getCurrentLanguage();
        $apiKey = Plugin::getInstance()->getTypedSettings()->getResolvedApiKey();

        if (
            '' === $apiKey
            || !$original instanceof LanguageEntry
            || !$currentLanguage instanceof LanguageEntry
            || $currentLanguage->getInternalCode() === $original->getInternalCode()
        ) {
            return $this->sourcePath = $currentPath;
        }

        $fromExternal = strtolower(trim($currentLanguage->getExternalCode()));
        $internalPath = ltrim($currentPath, '/');
        if ('' === $fromExternal || '' === $internalPath) {
            return $this->sourcePath = $currentPath;
        }

        $rewritten = Plugin::getInstance()->getSlug()->getInternalPathIfTranslatedSlug(
            $apiKey,
            [$fromExternal],
            $fromExternal,
            $internalPath
        );

        if (null === $rewritten || '' === $rewritten) {
            return $this->sourcePath = $currentPath;
        }

        return $this->sourcePath = '/'.ltrim($rewritten, '/');
    }

    /**
     * Forward-translate the segments of a source path into the given language.
     * Falls back to the untranslated source path when no slug mapping exists.
     */
    public function getPathForLanguage(string $sourcePath, LanguageEntry $language): string
    {
        $apiKey = Plugin::getInstance()->getTypedSettings()->getResolvedApiKey();
        $externalCode = strtolower(trim($language->getExternalCode()));
        if ('' === $apiKey || '' === $externalCode) {
            return $sourcePath;
        }

        $internalPath = ltrim($sourcePath, '/');
        if ('' === $internalPath) {
            return $sourcePath;
        }

        $translated = Plugin::getInstance()->getSlug()->getRedirectPathIfUntranslated(
            $apiKey,
            [$externalCode],
            $externalCode,
            $internalPath
        );

        if (null === $translated || '' === $translated) {
            return $sourcePath;
        }

        return '/'.ltrim($translated, '/');
    }

    /**
     * The current page's URL in the source language, as a source-language request would carry it.
     *
     * Built from the Url object rather than the request: while a translated page renders, the
     * request is a WeglotVirtualRequest. The Url object decodes its path, so each segment is
     * encoded again; a raw '+' in a source slug comes back as '%20'.
     */
    public function getSourceUrl(): string
    {
        $weglotUrl = $this->getWeglotUrl();
        if (!$this->isOnTranslatedPage()) {
            return $weglotUrl->getUrl();
        }

        $path = implode('/', array_map(rawurlencode(...), explode('/', $this->getSourcePath())));
        $url = $weglotUrl->getHost().$path;

        $query = $weglotUrl->getQuery();
        if (null !== $query && '' !== $query) {
            $url .= '?'.$query;
        }

        return $url;
    }

    /**
     * The request_url sent with the page to translate. Weglot records it as a source page, so a
     * translated page must send its source-language URL, and an error page the shared '/404' the
     * parser would send if Craft had already set the status code. '' keeps the parser's default.
     */
    public function getTranslationRequestUrl(int $statusCode): string
    {
        if (200 !== $statusCode) {
            return $this->getWeglotUrl()->getHost().'/404';
        }

        if (!$this->isOnTranslatedPage()) {
            return '';
        }

        return $this->getSourceUrl();
    }

    /**
     * The current page's Url object on its source-language path. Exclusion rules are written on
     * source paths, so a page reached through its translated slugs is checked through this one,
     * never through getWeglotUrl(), whose path is the translated one.
     */
    public function getSourceWeglotUrl(): Url
    {
        if (!$this->isOnTranslatedPage()) {
            return $this->getWeglotUrl();
        }

        return $this->sourceWeglotUrl ??= $this->createUrlObject($this->getSourceUrl());
    }

    public function isCurrentPageExcluded(LanguageEntry $language): bool
    {
        return !$this->getSourceWeglotUrl()->getForLanguage($language, false);
    }

    private function isOnTranslatedPage(): bool
    {
        $original = Plugin::getInstance()->getLanguage()->getOriginalLanguage();
        $currentLanguage = $this->getCurrentLanguage();

        return $original instanceof LanguageEntry
            && $currentLanguage instanceof LanguageEntry
            && $currentLanguage->getInternalCode() !== $original->getInternalCode();
    }
}
