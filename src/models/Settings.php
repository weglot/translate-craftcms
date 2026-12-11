<?php

declare(strict_types=1);

namespace weglot\craftweglot\models;

use craft\base\Model;
use craft\helpers\App;
use weglot\craftweglot\Plugin;
use yii\validators\Validator;

class Settings extends Model
{
    public string $apiKey = '';
    public string $languageFrom = 'en';
    public bool $hasFirstSettings = false;
    public bool $showBoxFirstSettings = true;
    public bool $enableDynamics = false;
    public bool $enableAlgolia = false;

    /**
     * Not shown in the control panel: the opt-out from translated slugs is set per environment in
     * config/weglot.php.
     */
    public bool $enableTranslatedSlugs = true;

    public string $dynamicsWhitelistSelectors = '';

    public string $dynamicsAllowedUrls = '';
    /**
     * @var string[]
     */
    public array $languages = [];

    /**
     * Variables already reported as unset, so a process logs each one once, not once per read.
     *
     * @var array<string, true>
     */
    private static array $reportedUnsetVariables = [];

    /**
     * The API key to send to Weglot: `$apiKey` may hold an environment variable reference such as
     * `$WEGLOT_API_KEY`, which keeps the key out of project config.
     */
    public function getResolvedApiKey(): string
    {
        $resolved = self::resolveApiKey($this->apiKey);
        $variable = self::referencedVariable($this->apiKey);
        if ('' === $resolved && null !== $variable) {
            $this->reportUnsetVariable($variable);
        }

        return $resolved;
    }

    /**
     * Resolves an API key or environment variable reference; anything that does not resolve to a
     * non-empty string (unset variable, boolean value) gives ''.
     */
    public static function resolveApiKey(mixed $raw): string
    {
        if (!\is_string($raw)) {
            return '';
        }

        $resolved = App::parseEnv(trim($raw));

        return \is_string($resolved) ? trim($resolved) : '';
    }

    /**
     * The environment variable name when the raw value is a `$VARIABLE` reference.
     */
    public static function referencedVariable(mixed $raw): ?string
    {
        if (!\is_string($raw) || 1 !== preg_match('/^\$(\w+)$/', trim($raw), $matches)) {
            return null;
        }

        return $matches[1];
    }

    private function reportUnsetVariable(string $name): void
    {
        if (isset(self::$reportedUnsetVariables[$name])) {
            return;
        }
        self::$reportedUnsetVariables[$name] = true;

        // Without a key every read site treats the plugin as unconfigured and serves pages
        // untranslated, so a variable missing on one server would otherwise leave no trace.
        \Craft::warning(\sprintf('The Weglot API key refers to the environment variable %s, which is not set.', $name), __METHOD__);
    }

    /**
     * Defines validation rules for the properties of the model.
     *
     * @return array<int, array<mixed>|Validator> list of validation rules for model attributes
     */
    public function rules(): array
    {
        return [
            ['apiKey', 'required'],
            ['apiKey', 'validateApiKey'],
            ['languageFrom', 'string'],
            ['languages', 'each', 'rule' => ['string']],
            ['enableDynamics', 'boolean'],
            ['enableAlgolia', 'boolean'],
            ['enableTranslatedSlugs', 'boolean'],
            ['dynamicsWhitelistSelectors', 'string'],
            ['dynamicsAllowedUrls', 'string'],
        ];
    }

    /**
     * @param string     $attribute the attribute name associated with the API key
     * @param mixed|null $params    additional parameters passed for validation (optional)
     */
    public function validateApiKey(string $attribute, mixed $params = null): void
    {
        $variable = self::referencedVariable($this->apiKey);
        $apiKey = self::resolveApiKey($this->apiKey);
        if ('' === $apiKey) {
            if (null !== $variable) {
                $this->addError($attribute, \Craft::t('weglot', 'The environment variable {name} is not set.', ['name' => $variable]));
            }

            return;
        }

        try {
            $response = Plugin::getInstance()->getUserApi()->getUserInfo($apiKey);
            $hasError = isset($response['error'])
                        || (isset($response['succeeded']) && 1 !== (int) $response['succeeded']);

            if ($hasError) {
                $message = $response['message'] ?? $response['error'] ?? \Craft::t('weglot', 'Invalid API Key.');
                $this->addError($attribute, (string) $message);
            }
        } catch (\Throwable $e) {
            \Craft::error('Weglot API key validation error: '.$e->getMessage(), __METHOD__);
            $this->addError($attribute, \Craft::t('weglot', 'Could not validate the API key at this time.'));
        }
    }
}
