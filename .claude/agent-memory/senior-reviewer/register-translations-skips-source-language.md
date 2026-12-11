---
name: register-translations-skips-source-language
description: Craft's View::registerTranslations() emits nothing when the translation equals the key, so a test in the source language (en-US) cannot prove JS translations are registered.
type: feedback
---

`craft\web\View::registerTranslations()` only writes `Craft.translations[…]` lines for messages whose `Craft::t()` result differs from the key. In the test app's default `en-US`, every `weglot` message equals its key, so nothing is emitted: an assertion that a translation was registered fails, and an "absent" assertion passes for the wrong reason.

**How to apply:** a test of CP JS translation registration sets `\Craft::$app->language` to a translated language (`fr`), restores it in `tearDown()` (random order), and pairs with an `en-US` "nothing registered" test — `tests/unit/resources/AdminAssetTest.php` is the reference. Related: [[cp-js-translations-registered]].
