---
name: language-lists-mirror-hreflang-exclusions
description: A list of per-language links shown to visitors must apply the exclusion filter hreflang applies — the language services don't filter exclusions, so a list built from getDestinationLanguages() alone links to pages that 404, 301 or stay untranslated.
type: feedback
---

Exclusion filtering lives in `HrefLangService` (skips `true === $url['excluded']`) and the router, not in `LanguageService`. A visitor-facing list built from `getOriginalLanguage()` + `getDestinationLanguages()` alone keeps a language the current page is excluded from, and its link then hits the dashboard rule's behaviour: NOT_FOUND (404), REDIRECT (301 back to the source page, so the click seems to do nothing) or NOT_TRANSLATED (untranslated page under a translated URL). Found reviewing `craft.weglot.languages`, which shipped filtering with `RequestUrlService::isCurrentPageExcluded()` and always keeping the original and the current language.

**Why:** the gap is invisible on pages without exclusion rules, and a public list fixed after release is a behaviour change for sites already using it.
**How to apply:** on any new list of per-language links shown to visitors, ask whether it goes through `isCurrentPageExcluded()` or `getAllUrls()['excluded']` → 🟡 if not. Its test stub must override `getSourceWeglotUrl()` too ([[request-url-stubs-miss-new-accessor]]), or the exclusion check runs the real `createUrlObject()`.
