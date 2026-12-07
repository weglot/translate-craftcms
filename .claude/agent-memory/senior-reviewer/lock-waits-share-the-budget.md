---
name: lock-waits-share-the-budget
description: A per-resource mutex wait inside a loop adds up — the waits must draw from the request's time budget, not each get their own timeout.
type: feedback
---

BUL-562's first cut waited `acquire($lock, 5)` per cold language: 3 languages locked elsewhere cost 15 s on one page view (probe test: acquire timeouts `[0,5,0,5,0,5]`), 50 s at 10 languages, and the request could still crawl after waiting because its deadline only started at the first crawl. Fixed by starting the deadline before the first wait and waiting `floor(deadline - now)`.

**How to apply:** any `acquire($name, N)` (or other blocking wait) inside a loop over resources on a visitor request → the deadline starts before the first wait, each wait gets what is left, no work starts after the budget is spent. Ask for a test with several locked resources asserting the total wait. Note `yii\mutex\Mutex::acquire()` returns false without calling `acquireLock()` when the same process holds the lock, so nested in-process tests cannot observe a wait.
