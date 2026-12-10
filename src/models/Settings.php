<?php

declare(strict_types=1);

namespace weglot\craftweglot\models;

use craft\base\Model;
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
        $apiKey = trim($this->apiKey);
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
