---
name: component-state-in-queue-workers
description: Plugin services are singletons in a queue worker process — per-request state on a component survives from one job to the next.
type: feedback
---

Under `craft queue/listen` (a daemon running for days) and across the jobs of one `queue/run`, the same `Plugin::getInstance()` components serve every job. On BUL-562 an `$apiUnreachable` flag set by one `RefreshWeglotSlugsJob` made every later job of the process postpone its languages without a request, so slugs stayed stale until the worker restarted (probe test: two `refreshInQueue()` calls on one instance, the second sent nothing). Fixed by resetting the flag, the request deadline and the memo at the job entry point.

**How to apply:** any job entry point into a service that keeps flags, deadlines or memos → it resets them, and a test runs two jobs on one instance. 🟠 when the leaked state stops work silently.
