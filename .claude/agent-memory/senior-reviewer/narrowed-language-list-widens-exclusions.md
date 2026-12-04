---
name: narrowed-language-list-widens-exclusions
description: Narrowing the destination-language list silently widens URL exclusion rules — an excluded_languages code that no longer matches leaves the rule at null, which the scoped Url reads as "every language".
type: feedback
---

`OptionService::getExcludeUrls()` resolves each rule's `excluded_languages` codes against a destination-language list. A code with no match leaves the rule's language list at `null`, and the scoped `Url::getAllUrls()` (`src/vendor/weglot/build/vendor-src/weglot-php/src/Util/Url.php:417`) reads `null` as **all languages**. On BUL-564 the first draft passed the viewer-filtered list (private languages left out for visitors): a dashboard rule "exclude `/shop` for Italian" with Italian private became "exclude `/shop` everywhere" — French included, for anonymous visitors only, so an admin checking the site never saw it. Fixed with `getDestinationLanguages(true)`; WP resolves these codes against all languages.

**Why:** the failure is invisible to whoever tests while logged in, and the `null` fallback is in the scoped vendor, far from the diff.
**How to apply:** when a diff narrows `getDestinationLanguages()` or any language list, check every caller that maps codes through it. Project-level data (exclusion rules, V2 slug maps, the onboarding link) reads the unfiltered list (`true`); only what the viewer sees (routing, hreflang, switcher, link rewriting, redirects) uses the filtered one → 🟠 otherwise.
