---
name: url-fixes-test-real-create-url-object
description: A change to how Url objects are built must be tested through the real RequestUrlService::createUrlObject(); several test harnesses build new Url(...) directly and pass whatever createUrlObject() does.
type: feedback
---

These harnesses construct `new Url(...)` themselves, so a fix inside `createUrlObject()` passes or fails there regardless:
- `OptionServiceSwitcherLanguagesTest::switcherLanguagesFor()`
- `HrefLangServiceTest` (`injectRealRequestUrl()` `$factory`)
- `ReplaceUrlServiceSitemapTest` (~`:378`)
- `ReplaceLinkServiceTest` (~`:255`)

Found reviewing the bare `/{code}` fix (`fix/bare-language-path`), where the first test plan would have added cases to them.

**Why:** a test that can't fail without the fix is no proof; the mutation that proves it must hit the new code, not the stubs.
**How to apply:** a diff changing how Urls are built needs at least one output test with a real `RequestUrlService` (only `getFullUrl()` / `isAllowedPrivate()` overridden), the `option` component registered and restored, and a fresh service per test ([[cache-hit-masking-in-tests]]). Ask for a mutation run of the new code → 🟠 if missing.
