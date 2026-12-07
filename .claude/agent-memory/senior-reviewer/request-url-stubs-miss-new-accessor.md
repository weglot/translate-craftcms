---
name: request-url-stubs-miss-new-accessor
description: A decision routed through a new RequestUrlService method makes test stubs that override only getWeglotUrl() run real code against the shared plugin.
type: feedback
---

When `getSourceWeglotUrl()` was added (exclusion fix, 2026-12-07), `TranslateServiceTest`'s stub overrode only `getWeglotUrl()`. The new path fell through to the real `createUrlObject()`, whose language list does not hold the test's `LanguageEntry` instances (the scoped `Url` compares languages with `===`), so `isCurrentPageExcluded()` answered true and 8 tests failed — while the author reported the suite green without having re-run it.

**How to apply:** when a diff routes a decision through a new or different `RequestUrlService` method, `grep -rn "extends RequestUrlService" tests` and check each stub overrides the new entry point; ask for the touched test classes run alone, and for the full `composer run test` output. 🟠 when unit tests fail (CI red).
