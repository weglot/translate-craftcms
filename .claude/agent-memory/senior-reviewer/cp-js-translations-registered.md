---
name: cp-js-translations-registered
description: Craft.t('weglot', …) in CP JavaScript stays English unless AdminAsset registers the key with View::registerTranslations() — a complete fr/weglot.php is not enough.
type: feedback
---

Craft only sends the browser the translations a view registers with `View::registerTranslations()`; `Craft.t()` falls back to the source string for anything else. Until `fix/translate-missing-ui-strings` nothing registered the `weglot` category, so every `Craft.t('weglot', …)` in `admin.js` stayed English in a French CP, whatever `fr/weglot.php` held.

The registration lives in `AdminAsset::registerAssetFiles()` (`JS_TRANSLATIONS`), on the `CpAsset` pattern: `@param \yii\web\View` + `typeCoverage.paramTypeCoverage` ignore + `instanceof \craft\web\View`, because Yii's parameter is untyped and `registerTranslations()` exists only on Craft's `View`. `TranslationCoverageTest` checks the list against source and compiled `admin.js`.

**How to apply:** a diff adding or renaming a `Craft.t('weglot', …)` key must update `AdminAsset::JS_TRANSLATIONS` and `fr/weglot.php`; the coverage test fails otherwise, so a red test there is this, not flakiness. Missing → 🟠 (string silently untranslated).
