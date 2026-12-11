<?php

declare(strict_types=1);

namespace weglot\craftweglot\tests\unit\translations;

use PHPUnit\Framework\TestCase;
use weglot\craftweglot\resources\AdminAsset;

final class TranslationCoverageTest extends TestCase
{
    private const SRC = __DIR__.'/../../../src';
    private const FRENCH = self::SRC.'/translations/fr/weglot.php';

    public function testEveryKeyUsedInTheCodeIsTranslated(): void
    {
        $translations = $this->loadTranslations(self::FRENCH);

        $missing = array_values(array_diff(
            array_merge($this->twigKeys(), $this->phpKeys(), $this->jsKeys(self::SRC.'/resources-src/js/admin.js'), $this->jsKeys(self::SRC.'/resources/js/admin.js')),
            array_keys($translations)
        ));

        self::assertSame([], array_values(array_unique($missing)));
    }

    public function testEveryPlaceholderIsKeptInItsTranslation(): void
    {
        $broken = [];
        foreach ($this->loadTranslations(self::FRENCH) as $key => $translation) {
            preg_match_all('/\{\w+\}/', $key, $keyTokens);
            preg_match_all('/\{\w+\}/', $translation, $translationTokens);
            sort($keyTokens[0]);
            sort($translationTokens[0]);
            if ($keyTokens[0] !== $translationTokens[0]) {
                $broken[] = $key;
            }
        }

        self::assertSame([], $broken);
    }

    public function testAdminJsKeysAreRegisteredByTheAssetBundle(): void
    {
        $registered = (new \ReflectionClassConstant(AdminAsset::class, 'JS_TRANSLATIONS'))->getValue();
        self::assertIsArray($registered);

        $source = $this->jsKeys(self::SRC.'/resources-src/js/admin.js');
        $compiled = $this->jsKeys(self::SRC.'/resources/js/admin.js');
        sort($registered);

        self::assertSame($registered, $source);
        self::assertSame($registered, $compiled);
    }

    public function testSettingsTemplateHasNoUntranslatedElementText(): void
    {
        $template = (string) file_get_contents(self::SRC.'/templates/_settings.twig');
        $markup = (string) preg_replace('/\{#.*?#\}|\{%.*?%\}|\{\{.*?\}\}/s', '', $template);

        preg_match_all('/>\s*([A-Za-z][^<]*?)\s*</', $markup, $matches);

        self::assertSame([], $matches[1]);
    }

    /**
     * @return array<string, string>
     */
    private function loadTranslations(string $file): array
    {
        $translations = require $file;
        self::assertIsArray($translations);

        /* @var array<string, string> $translations */
        return $translations;
    }

    /**
     * @return list<string>
     */
    private function twigKeys(): array
    {
        $template = (string) file_get_contents(self::SRC.'/templates/_settings.twig');
        preg_match_all('/(["\'])((?:(?!\1).)+)\1\|t\(\s*(["\'])weglot\3/', $template, $matches);

        return $this->unique($matches[2]);
    }

    /**
     * @return list<string>
     */
    private function phpKeys(): array
    {
        $keys = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::SRC, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = $file instanceof \SplFileInfo ? $file->getPathname() : '';
            if (!str_ends_with($path, '.php') || str_contains($path, '/src/vendor/') || str_contains($path, '/src/translations/')) {
                continue;
            }
            preg_match_all("/Craft::t\\(\\s*(['\"])weglot\\1\\s*,\\s*(['\"])((?:(?!\\2)[^\\\\]|\\\\.)+)\\2/", (string) file_get_contents($path), $matches);
            foreach ($matches[3] as $key) {
                $keys[] = stripslashes($key);
            }
        }

        return $this->unique($keys);
    }

    /**
     * Matches both the source ('weglot', '…') and the minified build ("weglot","…").
     *
     * @return list<string>
     */
    private function jsKeys(string $file): array
    {
        preg_match_all('/Craft\.t\(\s*([\'"])weglot\1\s*,\s*([\'"])((?:(?!\2).)+)\2/', (string) file_get_contents($file), $matches);

        return $this->unique($matches[3]);
    }

    /**
     * @param array<string> $keys
     *
     * @return list<string>
     */
    private function unique(array $keys): array
    {
        $keys = array_values(array_unique($keys));
        sort($keys);

        return $keys;
    }
}
