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
     * Off when the site renders its own switcher from `craft.weglot.languages`.
     */
    public bool $enableWeglotSwitcher = true;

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
     * References already reported as empty, so a process logs each one once, not once per read.
     *
     * @var array<string, true>
     */
    private static array $reportedEmptyReferences = [];

    /**
     * The API key to send to Weglot: `$apiKey` may hold an environment variable reference such as
     * `$WEGLOT_API_KEY`, which keeps the key out of project config.
     */
    public function getResolvedApiKey(): string
    {
        $resolved = self::resolveApiKey($this->apiKey);
        if ('' === $resolved && '' !== trim($this->apiKey)) {
            $this->reportEmptyReference(trim($this->apiKey));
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
     * The validation message for a non-blank value that resolves to no key (unset or boolean
     * variable, `${VARIABLE}`, alias), or null when there is nothing to report.
     */
    public static function unresolvedApiKeyError(mixed $raw): ?string
    {
        if (!\is_string($raw) || '' === trim($raw) || '' !== self::resolveApiKey($raw)) {
            return null;
        }

        $variable = self::referencedVariable($raw);

        return null !== $variable
            ? \Craft::t('weglot', 'The environment variable {name} does not hold an API key.', ['name' => $variable])
            : \Craft::t('weglot', 'The API key reference does not resolve to a value.');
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

    /**
     * @param string $reference a value that resolved to nothing, so a reference and never a key
     */
    private function reportEmptyReference(string $reference): void
    {
        if (isset(self::$reportedEmptyReferences[$reference])) {
            return;
        }
        self::$reportedEmptyReferences[$reference] = true;

        // Without a key every read site treats the plugin as unconfigured and serves pages
        // untranslated, so a variable missing on one server would otherwise leave no trace.
        \Craft::warning(\sprintf('The Weglot API key setting %s resolves to no value.', $reference), __METHOD__);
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
            ['enableWeglotSwitcher', 'boolean'],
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
        $unresolved = self::unresolvedApiKeyError($this->apiKey);
        if (null !== $unresolved) {
            $this->addError($attribute, $unresolved);

            return;
        }

        $apiKey = self::resolveApiKey($this->apiKey);
        if ('' === $apiKey) {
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
