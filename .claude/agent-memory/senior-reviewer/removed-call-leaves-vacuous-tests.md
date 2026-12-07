---
name: removed-call-leaves-vacuous-tests
description: Removing a collaborator call leaves the tests and stub parameters built on it passing for an unrelated reason.
type: feedback
---

`HrefLangService` dropped its `isEligibleUrl()` pre-check (exclusion fix, 2026-12-07); the test helper's `eligible:` flag and `testGenerateReturnsNewlineOnlyWhenUrlIsNotEligible` kept passing only because `allUrls` defaulted to `[]`.

**How to apply:** when a diff removes a call, grep the tests for overrides of that method and for tests named after it; each must be deleted or rewritten to prove the new guard. 🟡.
