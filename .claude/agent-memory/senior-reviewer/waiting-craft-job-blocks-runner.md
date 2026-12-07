---
name: waiting-craft-job-blocks-runner
description: Deduplicating on a WAITING Craft queue job can stop the site-side queue runner from ever starting; replace a job left waiting too long.
type: feedback
---

With `runQueueAutomatically` and no worker, Craft starts a runner from the site only through the response of the request that pushed the job: `Queue::push()` → `handleResponse()` injects a `queue/run` XHR into a non-AJAX HTML response (`vendor/craftcms/cms/src/queue/Queue.php:281-287,609-649`). A job pushed for a bot, an AJAX render or a full-page-cached response may never run; a dedup that keeps renewing while `status()` answers `WAITING` then never pushes again, and nothing runs until someone opens the CP. BUL-562: a `RESERVED` job is left alone, a job still `WAITING` after an hour is released (`QueueInterface::release()`) and pushed again, with a warning.

**How to apply:** any "push unless already queued" logic → `WAITING` must expire into a re-push; only `RESERVED` blocks. 🟠 when the job carries a refresh visitors depend on.
