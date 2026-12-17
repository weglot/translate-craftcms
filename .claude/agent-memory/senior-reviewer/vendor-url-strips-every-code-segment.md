---
name: vendor-url-strips-every-code-segment
description: The scoped weglot-php Url str_replaces every /{code}/ over the whole URL (inner path segments, query, fragment); a known library bug reported to Weglot, only the bare /{code} case is worked around in createUrlObject().
type: project
---

`src/vendor/weglot/build/vendor-src/weglot-php/src/Util/Url.php:304` (weglot-php 1.9.9) strips the language with `str_replace('/'.$code.'/', '/', …)` over the whole URL. Inner path segments equal to the code (`/es/blog/es/post` → `/blog/post`; on a source page `/docs/en/guide` → `/docs/guide`) and `/{code}/` inside the query or fragment are removed too. Routing is not affected (it uses the raw request path); every URL built from a Url object is. Reported to Weglot as weglot/translate-craftcms#98. Only the bare `/{code}` case (no trailing slash, nothing stripped) is worked around: `RequestUrlService::withSlashAfterBareLanguagePath()`, called from `createUrlObject()` (`fix/bare-language-path`).

**Why:** the fix belongs in the private weglot-php; a plugin-side workaround for the inner segments would depend on the vendor class's internals.
**How to apply:** don't re-raise the inner-segment, query or fragment stripping on unrelated diffs; point to #98. On `/vendor-update`, re-check whether the strip changed and whether the bare-path workaround is still needed.
