---
name: test-cache-seed-uses-production-key
description: A test that seeds the Craft cache must use the production class's own key accessor, not a copy of the key — a renamed key makes the seed miss and the code under test reach the network.
type: feedback
---

`FrontEndScriptsServiceTest` first rebuilt `HelperSwitcher`'s switcher-versions key from a copy of its private prefix plus `md5(url)`. A rename of either would have made the seed miss, so the "on" test would call the CDN with a 5 s timeout before failing — and `writing-tests.md` forbids network in tests. Fixed by a public `HelperSwitcher::versionsCacheKey()`, used by both `getTemplateHash()` and the test — the `UserApiService::workspaceCacheKey()` pattern.

**Why:** a duplicated key fails late and slowly, and whether it fails at all depends on what the assertion checks.
**How to apply:** when a diff seeds the Craft cache in a test, ask for a public static key accessor on the production class instead of a duplicated string → 🔵.
