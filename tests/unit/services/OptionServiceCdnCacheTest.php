<?php

declare(strict_types=1);

namespace weglot\craftweglot\tests\unit\services;

use PHPUnit\Framework\TestCase;
use weglot\craftweglot\Plugin;
use weglot\craftweglot\services\OptionService;

final class OptionServiceCdnCacheTest extends TestCase
{
    private string $savedApiKey = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedApiKey = Plugin::getInstance()->getTypedSettings()->apiKey;
        \Craft::$app->getCache()->flush();
    }

    protected function tearDown(): void
    {
        Plugin::getInstance()->getTypedSettings()->apiKey = $this->savedApiKey;
        \Craft::$app->getCache()->flush();
        parent::tearDown();
    }

    public function testCacheKeyDependsOnTheApiKey(): void
    {
        self::assertNotSame(OptionService::cdnCacheKey('wg_aaa'), OptionService::cdnCacheKey('wg_bbb'));
        self::assertStringStartsWith('weglot_cache_cdn_', OptionService::cdnCacheKey('wg_aaa'));
        self::assertStringNotContainsString('wg_aaa', OptionService::cdnCacheKey('wg_aaa'));
    }

    public function testOptionsCachedForOneKeyAreNotServedForAnother(): void
    {
        \Craft::$app->getCache()->set(OptionService::cdnCacheKey('wg_old'), ['language_from' => 'en'], 300);
        // The other key gets a cached "not found" so the lookup ends without a network call.
        \Craft::$app->getCache()->set(OptionService::cdnCacheKey('wg_new'), OptionService::NO_OPTIONS, 300);

        self::assertSame(
            ['success' => true, 'result' => ['language_from' => 'en']],
            (new OptionService())->getOptionsFromCdnWithApiKey('wg_old')
        );
        self::assertSame(['success' => false], (new OptionService())->getOptionsFromCdnWithApiKey('wg_new'));
    }

    public function testResetClearsTheEntryOfTheResolvedKeyOnly(): void
    {
        $name = 'WEGLOT_TEST_KEY_'.strtoupper(bin2hex(random_bytes(6)));
        putenv("$name=wg_from_env");
        try {
            Plugin::getInstance()->getTypedSettings()->apiKey = '$'.$name;
            \Craft::$app->getCache()->set(OptionService::cdnCacheKey('wg_from_env'), ['a' => 1], 300);
            \Craft::$app->getCache()->set(OptionService::cdnCacheKey('wg_other'), ['b' => 2], 300);

            (new OptionService())->resetOptions();

            self::assertFalse(\Craft::$app->getCache()->get(OptionService::cdnCacheKey('wg_from_env')));
            self::assertSame(['b' => 2], \Craft::$app->getCache()->get(OptionService::cdnCacheKey('wg_other')));
        } finally {
            putenv($name);
        }
    }
}
