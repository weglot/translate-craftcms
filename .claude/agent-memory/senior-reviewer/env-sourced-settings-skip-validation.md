---
name: env-sourced-settings-skip-validation
description: Once a setting accepts a `$VAR` reference, each environment's value never went through Settings::rules() — audit what its consumers cache or fall back to when the value is wrong.
type: feedback
---

BUL-640 let `Settings::$apiKey` hold `$WEGLOT_API_KEY`, resolved by `getResolvedApiKey()`. Validation (`validateApiKey()`) only runs on a CP save, on the machine that saves; `project-config/apply` elsewhere never validates, and a value changed in `.env` never runs `afterSaveSettings()` / `resetOptions()`. That made reachable a cache that had assumed "this key was validated at save": `weglot_cache_cdn` was one unscoped entry and cached a CDN 403 as `NO_OPTIONS` with no expiry, so a wrong production key left the site untranslated even after the variable was fixed (fixed in `3f86beb`: `OptionService::cdnCacheKey()`, 300 s TTL).

**How to apply:** when a diff makes a setting env-resolvable (`App::parseEnv()`), or touches a cache fed by such a setting, check every consumer: cache keys scoped to the resolved value, failure results with a finite TTL, and a log line when the value resolves to nothing (an empty key turns translation off silently). Unscoped or permanent → 🟡 at least.
