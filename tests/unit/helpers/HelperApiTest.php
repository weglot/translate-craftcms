<?php

declare(strict_types=1);

namespace weglot\craftweglot\tests\unit\helpers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use weglot\craftweglot\helpers\HelperApi;

final class HelperApiTest extends TestCase
{
    /** @var array<string,string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        // Snapshot and clear any staging env overrides so every test starts
        // from a clean production environment.
        foreach (['WEGLOT_ENV', 'WEGLOT_DEV', 'WEGLOT_API_URL_STAGING', 'WEGLOT_CDN_URL_STAGING'] as $key) {
            $this->savedEnv[$key] = getenv($key);
            putenv($key);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $key => $value) {
            if (false !== $value) {
                putenv("$key=$value");
            } else {
                putenv($key);
            }
        }
        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // getApiUrl
    // -------------------------------------------------------------------------

    public function testGetApiUrlReturnsProductionUrlByDefault(): void
    {
        self::assertSame('https://api.weglot.com', HelperApi::getApiUrl());
    }

    // -------------------------------------------------------------------------
    // getCdnUrl
    // -------------------------------------------------------------------------

    public function testGetCdnUrlReturnsProductionUrlByDefault(): void
    {
        self::assertSame('https://cdn.weglot.com/', HelperApi::getCdnUrl());
    }

    // -------------------------------------------------------------------------
    // getRootCdnBase
    // -------------------------------------------------------------------------

    public function testGetRootCdnBaseStripsTrailingSlash(): void
    {
        // getCdnUrl() ends with '/' — getRootCdnBase() must produce the same URL without it.
        self::assertSame(rtrim(HelperApi::getCdnUrl(), '/'), HelperApi::getRootCdnBase());
    }

    public function testGetProductionRootCdnBaseIgnoresStagingOverrides(): void
    {
        putenv('WEGLOT_ENV=staging');
        putenv('WEGLOT_CDN_URL_STAGING=https://cdn.weglot.dev/');

        self::assertSame('https://cdn.weglot.dev', HelperApi::getRootCdnBase());
        self::assertSame('https://cdn.weglot.com', HelperApi::getProductionRootCdnBase());
    }

    // -------------------------------------------------------------------------
    // getWeglotJsUrl
    // -------------------------------------------------------------------------

    public function testGetWeglotJsUrlEndsWithWeglotMinJs(): void
    {
        self::assertStringEndsWith('/weglot.min.js', HelperApi::getWeglotJsUrl());
    }

    // -------------------------------------------------------------------------
    // getTplSwitchersUrl
    // -------------------------------------------------------------------------

    public function testGetTplSwitchersUrlEndsWithSwitchersSlash(): void
    {
        self::assertStringEndsWith('switchers/', HelperApi::getTplSwitchersUrl());
    }

    // -------------------------------------------------------------------------
    // env_us
    // -------------------------------------------------------------------------

    public function testUsEnvironmentIsRecognised(): void
    {
        putenv('WEGLOT_ENV=env_us');

        self::assertSame('env_us', HelperApi::getEnvironment());
        self::assertSame('https://api.weglot.us', HelperApi::getApiUrl());
        self::assertSame('https://cdn.weglot.us/', HelperApi::getCdnUrl());
    }

    public function testUsEnvironmentUsesV2CdnForV2Key(): void
    {
        putenv('WEGLOT_ENV=env_us');

        self::assertSame('https://cdn-v2.weglot.us/', HelperApi::getCdnUrlForKey('some-v2-key'));
    }

    public function testUnknownEnvironmentFallsBackToProduction(): void
    {
        putenv('WEGLOT_ENV=whatever');

        self::assertSame('production', HelperApi::getEnvironment());
    }

    // -------------------------------------------------------------------------
    // isV2ApiKey
    // -------------------------------------------------------------------------

    /**
     * @return array<string, array{string, bool}>
     */
    public static function apiKeyVersions(): array
    {
        $hex = str_repeat('0123456789abcdef', 2);

        return [
            'empty key' => ['', false],
            'Weglot 1 key' => ['wg_'.$hex, false],
            'Weglot 2 sk_ key' => ['sk_'.$hex, true],
            'Weglot 2 custom 32-hex key' => [$hex, true],
            'any other key without wg_' => ['sk_live_ABC', true],
        ];
    }

    #[DataProvider('apiKeyVersions')]
    public function testIsV2ApiKeyDependsOnlyOnTheWgPrefix(string $apiKey, bool $expected): void
    {
        self::assertSame($expected, HelperApi::isV2ApiKey($apiKey));
    }

    public function testCustomKeyUsesTheV2Cdn(): void
    {
        self::assertSame('https://cdn-v2.weglot.com/', HelperApi::getCdnUrlForKey(str_repeat('0123456789abcdef', 2)));
    }

    // -------------------------------------------------------------------------
    // getDashboardUrl
    // -------------------------------------------------------------------------

    public function testGetDashboardUrlUsesAuthDomainForV2(): void
    {
        self::assertSame('https://dashboard.weglot.com', HelperApi::getDashboardUrl(HelperApi::VERSION_V1));
        self::assertSame('https://auth.weglot.com', HelperApi::getDashboardUrl(HelperApi::VERSION_V2));
    }

    public function testGetDashboardUrlUsesStagingHosts(): void
    {
        putenv('WEGLOT_ENV=staging');

        self::assertSame('https://dashboard.weglot.dev', HelperApi::getDashboardUrl(HelperApi::VERSION_V1));
        self::assertSame('https://auth.weglot.dev', HelperApi::getDashboardUrl(HelperApi::VERSION_V2));
    }

    public function testGetDashboardUrlFallsBackToProductionInUsEnvironment(): void
    {
        putenv('WEGLOT_ENV=env_us');

        self::assertSame('https://dashboard.weglot.com', HelperApi::getDashboardUrl(HelperApi::VERSION_V1));
        self::assertSame('https://auth.weglot.com', HelperApi::getDashboardUrl(HelperApi::VERSION_V2));
    }

    // -------------------------------------------------------------------------
    // getRegisterUrl
    // -------------------------------------------------------------------------

    public function testGetRegisterUrlV1HasNoSiteUrl(): void
    {
        self::assertSame(
            'https://dashboard.weglot.com/register-craft',
            HelperApi::getRegisterUrl(HelperApi::VERSION_V1, 'https://example.com/')
        );
    }

    public function testGetRegisterUrlV2CarriesEncodedSiteUrl(): void
    {
        self::assertSame(
            'https://auth.weglot.com/register/craft?url=https%3A%2F%2Fexample.com%2F',
            HelperApi::getRegisterUrl(HelperApi::VERSION_V2, 'https://example.com/')
        );
    }

    // -------------------------------------------------------------------------
    // redactApiKey
    // -------------------------------------------------------------------------

    /**
     * @return array<string, array{string, string}>
     */
    public static function redactedMessages(): array
    {
        return [
            'Guzzle HTTP error, key last' => [
                'Client error: `GET https://api.weglot.com/projects/settings?api_key=wg_secret123` resulted in a `401 Unauthorized` response',
                'Client error: `GET https://api.weglot.com/projects/settings?api_key=[redacted]` resulted in a `401 Unauthorized` response',
            ],
            'Guzzle cURL error, key followed by a parameter' => [
                'cURL error 28: Operation timed out after 3001 milliseconds (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://api.weglot.com/translations/slugs?api_key=wg_secret123&language_to=fr',
                'cURL error 28: Operation timed out after 3001 milliseconds (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://api.weglot.com/translations/slugs?api_key=[redacted]&language_to=fr',
            ],
            'weglot-php SSL error, two occurrences' => [
                "Could not verify Weglot's SSL certificate.  (Try going to https://api.weglot.com/translate?api_key=wg_secret123 in your browser.)  If this problem persists, let us know. (https://api.weglot.com/translate?v=1&api_key=wg_secret123).",
                "Could not verify Weglot's SSL certificate.  (Try going to https://api.weglot.com/translate?api_key=[redacted] in your browser.)  If this problem persists, let us know. (https://api.weglot.com/translate?v=1&api_key=[redacted]).",
            ],
            'key before a fragment' => [
                'GET https://api.weglot.com/x?api_key=wg_secret123#top failed',
                'GET https://api.weglot.com/x?api_key=[redacted]#top failed',
            ],
            'key quoted' => [
                "GET 'https://api.weglot.com/x?api_key=wg_secret123' and \"https://api.weglot.com/x?api_key=wg_secret123\" failed",
                "GET 'https://api.weglot.com/x?api_key=[redacted]' and \"https://api.weglot.com/x?api_key=[redacted]\" failed",
            ],
            'no key' => [
                'cURL error 6: Could not resolve host: api.weglot.com',
                'cURL error 6: Could not resolve host: api.weglot.com',
            ],
        ];
    }

    #[DataProvider('redactedMessages')]
    public function testRedactApiKeyRemovesTheQueryValue(string $message, string $expected): void
    {
        self::assertSame($expected, HelperApi::redactApiKey($message, ''));
    }

    public function testRedactApiKeyRemovesTheKeyOutsideTheQuery(): void
    {
        $redacted = HelperApi::redactApiKey('Bad key wg_secret123 sent (wg_secret123)', 'wg_secret123');

        self::assertSame('Bad key [redacted] sent ([redacted])', $redacted);
    }

    public function testRedactApiKeyRemovesTheUrlEncodedKey(): void
    {
        $redacted = HelperApi::redactApiKey('POST https://x.test/save?key=a%2Fb%20c failed', 'a/b c');

        self::assertSame('POST https://x.test/save?key=[redacted] failed', $redacted);
    }

    public function testRedactApiKeyRemovesAnHtmlEscapedQueryThroughTheKey(): void
    {
        $redacted = HelperApi::redactApiKey('GET /translate?v=1&amp;api_key=wg_secret123 failed', 'wg_secret123');

        self::assertSame('GET /translate?v=1&amp;api_key=[redacted] failed', $redacted);
    }
}
