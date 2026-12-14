<?php

declare(strict_types=1);

namespace weglot\craftweglot\services;

use craft\base\Component;
use craft\helpers\Json;
use craft\web\View;
use weglot\craftweglot\Plugin;
use Weglot\Vendor\Weglot\Client\Api\LanguageCollection;
use Weglot\Vendor\Weglot\Client\Api\LanguageEntry;
use Weglot\Vendor\Weglot\Client\Endpoint\LanguagesList;

class LanguageService extends Component
{
    private ?LanguageCollection $allLanguages = null;

    /**
     * @param array{english: string, ...} $a
     * @param array{english: string, ...} $b
     */
    private function compareLanguage(array $a, array $b): int
    {
        return strcmp($a['english'], $b['english']);
    }

    /**
     * @throws \Exception
     */
    protected function fetchLanguagesFromApi(): LanguageCollection
    {
        $client = Plugin::getInstance()->getParserService()->getClient();
        $languagesApi = new LanguagesList($client);
        $languagesResult = $languagesApi->handle();

        $languagesArray = $languagesResult->jsonSerialize();
        usort($languagesArray, $this->compareLanguage(...));

        $languageCollection = new LanguageCollection();
        foreach ($languagesArray as $language) {
            $entry = new LanguageEntry(
                $language['internal_code'],
                $language['external_code'],
                $language['english'],
                $language['local'],
                $language['rtl']
            );
            $languageCollection->addOne($entry);
        }

        return $languageCollection;
    }

    /**
     * @throws \Exception
     */
    public function getAllLanguages(): LanguageCollection
    {
        if ($this->allLanguages instanceof LanguageCollection) {
            return $this->allLanguages;
        }

        $this->allLanguages = $this->fetchLanguagesFromApi();

        $originalLanguageCode = Plugin::getInstance()->getOption()->getOption('language_from');
        $originalLanguageNameCustom = $this->getOriginalLanguageNameCustom();
        $originalLanguage = \is_string($originalLanguageCode) ? $this->allLanguages->getCode($originalLanguageCode) : null;

        if (null !== $originalLanguage && (null !== $originalLanguageNameCustom && '' !== $originalLanguageNameCustom && '0' !== $originalLanguageNameCustom)) {
            $this->allLanguages->addOne(new LanguageEntry(
                $originalLanguage->getInternalCode(),
                $originalLanguage->getExternalCode(),
                $originalLanguageNameCustom,
                $originalLanguageNameCustom,
                $originalLanguage->isRtl()
            ));
        }

        // `custom_code` is deliberately not applied: the external code drives the URL prefix,
        // hreflang and the V1 slug request, so changing it would break the installed sites' URLs.
        foreach ($this->destinationLanguageConfigs() as $d) {
            $code = $d['language_to'] ?? null;
            if (!\is_string($code) || '' === $code) {
                continue;
            }
            $languageData = $this->allLanguages->getCode($code);
            $customName = $this->customValue($d, 'custom_name');
            $englishName = $customName ?? (null !== $languageData ? $languageData->getEnglishName() : $code);
            $localName = $this->customValue($d, 'custom_local_name') ?? $customName ?? (null !== $languageData ? $languageData->getLocalName() : $code);

            $this->allLanguages->addOne(new LanguageEntry(
                $code,
                null !== $languageData ? $languageData->getExternalCode() : $code,
                $englishName,
                $localName,
                (null !== $languageData) && $languageData->isRtl()
            ));
        }

        return $this->allLanguages;
    }

    /**
     * The project settings of both key versions list destination languages under `languages`;
     * `destination_language` is the WordPress plugin's name for the same list.
     *
     * @return list<array<mixed>>
     */
    private function destinationLanguageConfigs(): array
    {
        $optionService = Plugin::getInstance()->getOption();
        $configs = $optionService->getOption('destination_language');
        if (!\is_array($configs) || [] === $configs) {
            $configs = $optionService->getOption('languages');
        }

        return \is_array($configs) ? array_values(array_filter($configs, \is_array(...))) : [];
    }

    /**
     * @param array<mixed> $config
     */
    private function customValue(array $config, string $key): ?string
    {
        $value = $config[$key] ?? null;

        return \is_string($value) && '' !== trim($value) ? $value : null;
    }

    /**
     * @throws \Exception
     */
    public function getLanguageFromInternal(string $internalCode): ?LanguageEntry
    {
        return $this->getAllLanguages()->getCode($internalCode);
    }

    /**
     * @throws \Exception
     */
    public function getLanguageFromExternal(string $externalCode): ?LanguageEntry
    {
        foreach ($this->getAllLanguages() as $language) {
            if ($language->getExternalCode() === $externalCode) {
                return $language;
            }
        }

        return null;
    }

    /**
     * @throws \Exception
     */
    public function getOriginalLanguage(): ?LanguageEntry
    {
        $originalLanguageCode = Plugin::getInstance()->getOption()->getOption('language_from') ?? 'en';

        return \is_string($originalLanguageCode) ? $this->getLanguageFromInternal($originalLanguageCode) : null;
    }

    public function getOriginalLanguageNameCustom(): ?string
    {
        $name = Plugin::getInstance()->getOption()->getOption('language_from_custom_name');

        return \is_string($name) ? $name : null;
    }

    /**
     * Destination languages visible to the current viewer: private languages are left out
     * unless `$allowPrivate` is true, or, when it is null, the request may preview them.
     *
     * @return LanguageEntry[]
     *
     * @throws \Exception
     */
    public function getDestinationLanguages(?bool $allowPrivate = null): array
    {
        $allowPrivate ??= Plugin::getInstance()->getRequestUrlService()->isAllowedPrivate();
        $destinationLanguages = [];
        $optionService = Plugin::getInstance()->getOption();

        $destOption = $optionService->getOption('destination_language') ?? null;
        if (\is_array($destOption) && [] !== $destOption) {
            foreach ($destOption as $langConfig) {
                $code = (string) ($langConfig['language_to'] ?? '');
                if ('' === $code || (!$allowPrivate && !$this->isPublicLanguageConfig($langConfig))) {
                    continue;
                }
                $entry = $this->getLanguageFromInternal($code);
                if ($entry instanceof LanguageEntry) {
                    $destinationLanguages[] = $entry;
                }
            }

            return $destinationLanguages;
        }

        $legacy = $optionService->getOption('languages') ?? [];
        $codes = [];

        if (\is_string($legacy)) {
            $parts = preg_split('/[|,\s]+/', $legacy, -1, \PREG_SPLIT_NO_EMPTY);
            $codes = \is_array($parts) ? $parts : [];
        } elseif (\is_array($legacy)) {
            foreach ($legacy as $item) {
                if (\is_string($item)) {
                    $parts = preg_split('/[|,\s]+/', $item, -1, \PREG_SPLIT_NO_EMPTY);
                    if (\is_array($parts)) {
                        $codes = array_merge($codes, $parts);
                    }
                } elseif (\is_array($item)) {
                    if (!$allowPrivate && !$this->isPublicLanguageConfig($item)) {
                        continue;
                    }
                    $code = (string) ($item['language_to'] ?? $item['code'] ?? '');
                    if ('' !== $code) {
                        $codes[] = $code;
                    }
                }
            }
        }

        $codes = array_values(array_unique(array_map(
            static fn (string $c) => strtolower(str_replace('_', '-', $c)),
            $codes
        )));

        foreach ($codes as $code) {
            $entry = $this->getLanguageFromInternal($code) ?? $this->getLanguageFromExternal($code);
            if ($entry instanceof LanguageEntry) {
                $destinationLanguages[] = $entry;
            }
        }

        return $destinationLanguages;
    }

    /**
     * `enabled` wins over `public`, as in the WordPress plugin. Only an explicit false value
     * makes a language private: a payload without either flag must not hide every language.
     *
     * @param array<mixed> $languageConfig
     */
    private function isPublicLanguageConfig(array $languageConfig): bool
    {
        $flag = \array_key_exists('enabled', $languageConfig)
            ? $languageConfig['enabled']
            : ($languageConfig['public'] ?? null);

        return !\in_array($flag, [false, 0, '0'], true);
    }

    /**
     * @param LanguageEntry[] $entries
     *
     * @return string[]
     */
    public function codesFromDestinationEntries(array $entries, bool $excludeSource = true): array
    {
        $codes = [];

        foreach ($entries as $entry) {
            $code = $entry->getExternalCode();
            if ('' === $code) {
                $code = $entry->getInternalCode();
            }

            if ('' === $code) {
                continue;
            }

            $code = str_replace('_', '-', $code);
            if (preg_match('/^[a-z]{2}-[a-zA-Z]{2}$/', $code)) {
                [$a, $b] = explode('-', $code, 2);
                $code = strtolower($a).'-'.strtoupper($b);
            } else {
                $code = strtolower($code);
            }

            $codes[] = $code;
        }

        if ($excludeSource) {
            $source = Plugin::getInstance()->getOption()->getOption('language_from');
            if (\is_string($source) && '' !== $source) {
                $source = str_replace('_', '-', strtolower($source));
                $codes = array_filter($codes, static fn (string $l): bool => strtolower($l) !== $source);
            }
        }

        return array_values(array_unique($codes));
    }

    public function injectLanguagesJsonScript(): void
    {
        $list = [];
        try {
            foreach ($this->getAllLanguages() as $entry) {
                $list[] = [
                    'internal_code' => $entry->getInternalCode(),
                    'external_code' => $entry->getExternalCode(),
                    'english' => $entry->getEnglishName(),
                    'local' => $entry->getLocalName(),
                    'rtl' => $entry->isRtl(),
                ];
            }
        } catch (\Throwable) {
            $list = [];
        }

        $limit = 0;
        try {
            $val = Plugin::getInstance()->getOption()->getLanguagesLimit();
            if (\is_int($val) && $val > 0) {
                $limit = $val;
            }
        } catch (\Throwable) {
        }

        $payload = [
            'languages' => $list,
            'limit' => $limit,
        ];

        $json = Json::htmlEncode($payload);
        $html = '<script type="application/json" id="weglot-list-languages">'.$json.'</script>';
        \Craft::$app->getView()->registerHtml($html, View::POS_HEAD);
    }
}
