---
name: cache-exists-ignores-dependencies
description: yii Cache::exists() ignores the entry's dependency — a TagDependency-invalidated entry still "exists".
type: feedback
---

`yii\caching\Cache::exists()` (and `FileCache` / `DbCache`) only checks that a raw value is stored; it never unserializes the entry to run `Dependency::isChanged()`. After `TagDependency::invalidate()`, `exists()` still answers true until the entry is overwritten or expires. `ArrayCache` overrides `exists()` with its private storage, so a test stub extending it must override `exists()` too. Found on BUL-562 (`SlugV2Service::hasProgress()`, used only as a hint).

**How to apply:** `exists()` is fine for a hint whose wrong answer is harmless; any validity decision reads with `get()`. 🔵 when only a hint, 🟡 when it decides what is served.
