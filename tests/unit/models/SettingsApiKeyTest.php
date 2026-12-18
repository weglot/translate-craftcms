<?php

declare(strict_types=1);

namespace weglot\craftweglot\tests\unit\models;

use PHPUnit\Framework\TestCase;
use weglot\craftweglot\models\Settings;
use weglot\craftweglot\Plugin;
use yii\log\Logger;

final class SettingsApiKeyTest extends TestCase
{
    /** @var list<string> */
    private array $variables = [];

    private ?object $originalUserApi = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalUserApi = Plugin::getInstance()->get('userApi');
    }

    protected function tearDown(): void
    {
        foreach ($this->variables as $name) {
            putenv($name);
            unset($_SERVER[$name], $_ENV[$name]);
        }
        if (null !== $this->originalUserApi) {
            Plugin::getInstance()->set('userApi', $this->originalUserApi);
        }
        parent::tearDown();
    }

    public function testPlainKeyIsReturnedUnchanged(): void
    {
        self::assertSame('wg_0123456789abcdef', $this->settingsWithKey('wg_0123456789abcdef')->getResolvedApiKey());
    }

    public function testPlainKeyIsTrimmed(): void
    {
        self::assertSame('wg_abc', $this->settingsWithKey("  wg_abc \n")->getResolvedApiKey());
    }

    public function testEmptyKeyResolvesToEmptyString(): void
    {
        self::assertSame('', $this->settingsWithKey('')->getResolvedApiKey());
    }

    public function testVariableReferenceResolvesToItsValue(): void
    {
        $name = $this->defineVariable(' wg_from_env ');

        $settings = $this->settingsWithKey('$'.$name);

        self::assertSame('wg_from_env', $settings->getResolvedApiKey());
        self::assertSame('$'.$name, $settings->apiKey, 'the stored setting keeps the reference');
    }

    public function testUnsetVariableResolvesToEmptyString(): void
    {
        self::assertSame('', $this->settingsWithKey('$'.$this->unsetVariable())->getResolvedApiKey());
    }

    public function testBooleanVariableResolvesToEmptyString(): void
    {
        self::assertSame('', Settings::resolveApiKey('$'.$this->defineVariable('true')));
    }

    public function testNumericVariableResolvesToItsDigits(): void
    {
        self::assertSame('123', Settings::resolveApiKey('$'.$this->defineVariable('123')));
    }

    public function testNonStringInputResolvesToEmptyString(): void
    {
        self::assertSame('', Settings::resolveApiKey(null));
        self::assertSame('', Settings::resolveApiKey(['wg_abc']));
    }

    public function testReferencedVariableIsOnlyDetectedForAWholeReference(): void
    {
        self::assertSame('WEGLOT_API_KEY', Settings::referencedVariable(' $WEGLOT_API_KEY '));
        self::assertNull(Settings::referencedVariable('wg_abc'));
        self::assertNull(Settings::referencedVariable('prefix$WEGLOT_API_KEY'));
        self::assertNull(Settings::referencedVariable(null));
    }

    public function testUnsetVariableIsLoggedOnce(): void
    {
        // Yii empties its message buffer every 1000 messages; start from an empty one so the
        // warning cannot be flushed away depending on test order.
        \Craft::getLogger()->flush();
        $name = $this->unsetVariable();
        $settings = $this->settingsWithKey('$'.$name);

        $settings->getResolvedApiKey();
        $settings->getResolvedApiKey();

        $warnings = array_values(array_filter(
            \Craft::getLogger()->messages,
            static fn (array $message): bool => Logger::LEVEL_WARNING === $message[1]
                && \is_string($message[0]) && str_contains($message[0], $name)
        ));
        self::assertCount(1, $warnings);
    }

    public function testValidationReportsAnUnsetVariableWithoutCallingTheApi(): void
    {
        $userApi = new RecordingUserApi();
        Plugin::getInstance()->set('userApi', $userApi);
        $name = $this->unsetVariable();
        $settings = $this->settingsWithKey('$'.$name);

        $settings->validateApiKey('apiKey');

        self::assertSame([\Craft::t('weglot', 'The environment variable {name} does not hold an API key.', ['name' => $name])], $settings->getErrors('apiKey'));
        self::assertSame([], $userApi->calls);
    }

    public function testValidationReportsABooleanVariable(): void
    {
        $name = $this->defineVariable('true');
        $settings = $this->settingsWithKey('$'.$name);

        $settings->validateApiKey('apiKey');

        self::assertSame([\Craft::t('weglot', 'The environment variable {name} does not hold an API key.', ['name' => $name])], $settings->getErrors('apiKey'));
    }

    public function testValidationReportsABracedReferenceThatResolvesToNothing(): void
    {
        $userApi = new RecordingUserApi();
        Plugin::getInstance()->set('userApi', $userApi);
        $settings = $this->settingsWithKey('${'.$this->unsetVariable().'}');

        $settings->validateApiKey('apiKey');

        self::assertSame([\Craft::t('weglot', 'The API key reference does not resolve to a value.')], $settings->getErrors('apiKey'));
        self::assertSame([], $userApi->calls);
    }

    public function testUnresolvedApiKeyErrorIsNullForAPlainOrBlankKey(): void
    {
        self::assertNull(Settings::unresolvedApiKeyError('wg_abc'));
        self::assertNull(Settings::unresolvedApiKeyError('  '));
        self::assertNull(Settings::unresolvedApiKeyError(null));
    }

    public function testValidationSendsTheResolvedKeyToTheApi(): void
    {
        $userApi = new RecordingUserApi();
        Plugin::getInstance()->set('userApi', $userApi);
        $settings = $this->settingsWithKey('$'.$this->defineVariable('wg_from_env'));

        $settings->validateApiKey('apiKey');

        self::assertFalse($settings->hasErrors('apiKey'));
        self::assertSame(['wg_from_env'], $userApi->calls);
    }

    public function testValidationAcceptsACustomKeyTheApiAccepts(): void
    {
        $userApi = new RecordingUserApi();
        Plugin::getInstance()->set('userApi', $userApi);
        $customKey = str_repeat('0123456789abcdef', 2);
        $settings = $this->settingsWithKey($customKey."\n");

        $settings->validateApiKey('apiKey');

        self::assertFalse($settings->hasErrors('apiKey'));
        self::assertSame([$customKey], $userApi->calls);
    }

    public function testValidationRejectsACustomKeyTheApiRefuses(): void
    {
        $userApi = new RecordingUserApi(['succeeded' => 0, 'message' => 'Invalid API key']);
        Plugin::getInstance()->set('userApi', $userApi);
        // A Weglot 1 key pasted without its wg_ prefix has the custom key's shape.
        $customKey = str_repeat('0123456789abcdef', 2);
        $settings = $this->settingsWithKey($customKey);

        $settings->validateApiKey('apiKey');

        self::assertSame(['Invalid API key'], $settings->getErrors('apiKey'));
        self::assertSame([$customKey], $userApi->calls);
    }

    private function settingsWithKey(string $apiKey): Settings
    {
        $settings = new Settings();
        $settings->apiKey = $apiKey;

        return $settings;
    }

    private function defineVariable(string $value): string
    {
        $name = $this->unsetVariable();
        putenv("$name=$value");

        return $name;
    }

    /**
     * A name unique to the test: Settings reports each unset variable once per process.
     */
    private function unsetVariable(): string
    {
        $name = 'WEGLOT_TEST_KEY_'.strtoupper(bin2hex(random_bytes(6)));
        $this->variables[] = $name;

        return $name;
    }
}
