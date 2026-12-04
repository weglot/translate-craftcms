<?php

declare(strict_types=1);

namespace weglot\craftweglot\tests\unit\services;

use craft\base\Component;
use craft\elements\User as UserElement;
use craft\web\Request;
use craft\web\Response;
use craft\web\User;
use PHPUnit\Framework\TestCase;
use weglot\craftweglot\Plugin;
use weglot\craftweglot\services\LanguageService;
use weglot\craftweglot\services\RequestUrlService;
use Weglot\Vendor\Weglot\Client\Api\LanguageEntry;

final class RequestUrlServiceAllowedPrivateTest extends TestCase
{
    private ?object $originalRequest = null;

    private ?object $originalUser = null;

    private ?object $originalResponse = null;

    private ?Component $originalLanguage = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalRequest = \Craft::$app->get('request');
        $this->originalUser = \Craft::$app->get('user');
        $this->originalResponse = \Craft::$app->get('response');
        $language = Plugin::getInstance()->get('language');
        $this->originalLanguage = $language instanceof Component ? $language : null;
    }

    protected function tearDown(): void
    {
        // Guarded: setUp() may have thrown before both components were captured.
        if (null !== $this->originalRequest) {
            \Craft::$app->set('request', $this->originalRequest);
        }
        if (null !== $this->originalUser) {
            \Craft::$app->set('user', $this->originalUser);
        }
        if (null !== $this->originalResponse) {
            \Craft::$app->set('response', $this->originalResponse);
        }
        if ($this->originalLanguage instanceof Component) {
            Plugin::getInstance()->set('language', $this->originalLanguage);
        }
        unset($_COOKIE[RequestUrlService::PRIVATE_COOKIE_NAME]);
        parent::tearDown();
    }

    public function testAnonymousVisitorIsNotAllowed(): void
    {
        $this->injectRequest();
        $this->injectUser(isAdmin: false, canAccessCp: false);

        self::assertFalse((new RequestUrlService())->isAllowedPrivate());
    }

    public function testQueryParameterAllowsPrivate(): void
    {
        $this->injectRequest(query: ['weglot-private' => '1']);
        $this->injectUser(isAdmin: false, canAccessCp: false);

        self::assertTrue((new RequestUrlService())->isAllowedPrivate());
    }

    public function testQueryParameterWithAnotherValueDoesNotAllowPrivate(): void
    {
        $this->injectRequest(query: ['weglot-private' => '0']);
        $this->injectUser(isAdmin: false, canAccessCp: false);

        self::assertFalse((new RequestUrlService())->isAllowedPrivate());
    }

    public function testHeaderAllowsPrivate(): void
    {
        $this->injectRequest(header: '1');
        $this->injectUser(isAdmin: false, canAccessCp: false);

        self::assertTrue((new RequestUrlService())->isAllowedPrivate());
    }

    public function testHeaderWithAnotherValueDoesNotAllowPrivate(): void
    {
        $this->injectRequest(header: '0');
        $this->injectUser(isAdmin: false, canAccessCp: false);

        self::assertFalse((new RequestUrlService())->isAllowedPrivate());
    }

    public function testControlPanelRequestIsNeverAllowed(): void
    {
        $this->injectRequest(query: ['weglot-private' => '1'], isCpRequest: true);
        $this->injectUser(isAdmin: true, canAccessCp: true);

        self::assertFalse((new RequestUrlService())->isAllowedPrivate());
    }

    public function testUnsignedCookieAllowsPrivate(): void
    {
        $_COOKIE[RequestUrlService::PRIVATE_COOKIE_NAME] = 'true';
        $this->injectRequest();
        $this->injectUser(isAdmin: false, canAccessCp: false);

        self::assertTrue((new RequestUrlService())->isAllowedPrivate());
    }

    public function testAdminAllowsPrivate(): void
    {
        $this->injectRequest();
        $this->injectUser(isAdmin: true, canAccessCp: false);

        self::assertTrue((new RequestUrlService())->isAllowedPrivate());
    }

    public function testControlPanelUserAllowsPrivate(): void
    {
        $this->injectRequest();
        $this->injectUser(isAdmin: false, canAccessCp: true);

        self::assertTrue((new RequestUrlService())->isAllowedPrivate());
    }

    public function testAnswerIsMemoisedForTheRequest(): void
    {
        $this->injectRequest(query: ['weglot-private' => '1']);
        $this->injectUser(isAdmin: false, canAccessCp: false);
        $service = new RequestUrlService();
        self::assertTrue($service->isAllowedPrivate());

        $this->injectRequest();

        self::assertTrue($service->isAllowedPrivate());
    }

    // -------------------------------------------------------------------------
    // Responses built for a previewing visitor
    // -------------------------------------------------------------------------

    public function testPreviewResponseIsNotCacheableWhenThereArePrivateLanguages(): void
    {
        $this->injectDestinationLanguages(public: ['fr'], all: ['fr', 'it']);
        $response = new Response();

        $this->serviceAllowingPrivate(true)->preventCachingPrivatePreview($response);

        self::assertStringContainsString('no-store', (string) $response->getHeaders()->get('Cache-Control'));
    }

    public function testPreviewResponseStaysCacheableWithoutPrivateLanguages(): void
    {
        $this->injectDestinationLanguages(public: ['fr', 'it'], all: ['fr', 'it']);
        $response = new Response();

        $this->serviceAllowingPrivate(true)->preventCachingPrivatePreview($response);

        self::assertNull($response->getHeaders()->get('Cache-Control'));
    }

    public function testVisitorResponseStaysCacheable(): void
    {
        $this->injectDestinationLanguages(public: ['fr'], all: ['fr', 'it']);
        $response = new Response();

        $this->serviceAllowingPrivate(false)->preventCachingPrivatePreview($response);

        self::assertNull($response->getHeaders()->get('Cache-Control'));
    }

    public function testPreviewCookieIsSetRawAndReadableByScripts(): void
    {
        $this->injectRequest();
        $response = new Response();
        \Craft::$app->set('response', $response);

        $this->serviceAllowingPrivate(true)->rememberPrivatePreview();

        $cookie = $response->getRawCookies()->get(RequestUrlService::PRIVATE_COOKIE_NAME);
        self::assertNotNull($cookie);
        self::assertSame('true', $cookie->value);
        self::assertFalse($cookie->httpOnly);
        self::assertGreaterThan(time() + RequestUrlService::PRIVATE_COOKIE_LIFETIME - 60, $cookie->expire);
    }

    public function testPreviewCookieIsNotSetAgainWhenPresent(): void
    {
        $_COOKIE[RequestUrlService::PRIVATE_COOKIE_NAME] = 'true';
        $this->injectRequest();
        $response = new Response();
        \Craft::$app->set('response', $response);

        $this->serviceAllowingPrivate(true)->rememberPrivatePreview();

        self::assertNull($response->getRawCookies()->get(RequestUrlService::PRIVATE_COOKIE_NAME));
    }

    public function testPreviewCookieIsNotSetForVisitors(): void
    {
        $this->injectRequest();
        $response = new Response();
        \Craft::$app->set('response', $response);

        $this->serviceAllowingPrivate(false)->rememberPrivatePreview();

        self::assertNull($response->getRawCookies()->get(RequestUrlService::PRIVATE_COOKIE_NAME));
    }

    // -------------------------------------------------------------------------
    // Fixtures
    // -------------------------------------------------------------------------

    /**
     * @param array<string, string> $query
     */
    private function injectRequest(array $query = [], ?string $header = null, bool $isCpRequest = false): void
    {
        $request = new Request();
        $request->setQueryParams($query);
        $request->setIsCpRequest($isCpRequest);
        if (null !== $header) {
            $request->getHeaders()->set('Weglot-Private', $header);
        }
        \Craft::$app->set('request', $request);
    }

    private function serviceAllowingPrivate(bool $allowed): RequestUrlService
    {
        return new class($allowed) extends RequestUrlService {
            public function __construct(private readonly bool $allowed)
            {
                parent::__construct();
            }

            public function isAllowedPrivate(): bool
            {
                return $this->allowed;
            }
        };
    }

    /**
     * @param list<string> $public
     * @param list<string> $all
     */
    private function injectDestinationLanguages(array $public, array $all): void
    {
        Plugin::getInstance()->set('language', new class($public, $all) extends LanguageService {
            /**
             * @param list<string> $public
             * @param list<string> $all
             */
            public function __construct(private readonly array $public, private readonly array $all)
            {
                parent::__construct();
            }

            /** @return list<LanguageEntry> */
            public function getDestinationLanguages(?bool $allowPrivate = null): array
            {
                return array_map(
                    static fn (string $code): LanguageEntry => new LanguageEntry($code, $code, $code, $code, false),
                    true === $allowPrivate ? $this->all : $this->public
                );
            }
        });
    }

    private function injectUser(bool $isAdmin, bool $canAccessCp): void
    {
        \Craft::$app->set('user', new class($isAdmin, $canAccessCp) extends User {
            public function __construct(private readonly bool $isAdmin, private readonly bool $canAccessCp)
            {
                parent::__construct(['identityClass' => UserElement::class, 'enableSession' => false]);
            }

            public function getIsAdmin(): bool
            {
                return $this->isAdmin;
            }

            public function checkPermission(string $permissionName): bool
            {
                return 'accessCp' === $permissionName && $this->canAccessCp;
            }
        });
    }
}
