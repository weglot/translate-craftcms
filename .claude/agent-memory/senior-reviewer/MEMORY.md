# Senior-reviewer memory

Operational notes private to the `senior-reviewer` agent. General conventions live in `.claude/memory/` — do not duplicate them here. Seeded 2026-09-24 from the Cursor Bugbot and codenudge findings on PRs #37–#65 (68 inline comments over nine months) and what the merged code did with them.

## Context

Review on this repo is almost entirely automated: Cursor Bugbot and codenudge comment on every PR, human approvals rarely carry a comment, and the author seldom replies to a finding. **A finding merged without a fix or a reply is not an accepted verdict** — several are still bugs on `master`.

## Recurring findings (raise them)

- [Open bot findings still on master](open-bot-findings.md) — two findings merged unaddressed; raise at their severity when a diff touches the same code, don't re-raise on unrelated diffs.
- [Link-rewriting edge cases](link-rewriting-cluster.md) — #55, #60, #63 each fixed one URL shape the regexes missed; demand a test per shape.
- [V1 / V2 host and endpoint pairs](api-version-host-pairs.md) — #59 drew five wrong-pair findings and two cache follow-ups.
- [PRs land as merge commits, not squash](merge-commits-not-squash.md) — every branch commit reaches `master`.
- [`composer run rector` writes](composer-rector-writes.md) — not a check; only `rector process --dry-run` is.
- [Token in a clone URL](token-in-clone-url.md) — echoed by make and stored in `.git/config`; use a credential helper.
- [Full-page cache freezes request data](full-page-cache-freezes-request-data.md) — request-derived values in the HTML reach every visitor behind Blitz (BUL-359).
- [Regexes inherited from WordPress](wp-inherited-regex.md) — "same as WP" is not evidence; the #67 lookahead bug came from there.
- [Cache-hit masking in tests](cache-hit-masking-in-tests.md) — a second call to a caching service is served from cache; reset it or the test cannot fail (BUL-341).
- [Time-unit fixtures from a real payload](time-unit-fixture-from-real-payload.md) — fail-safe unit guards fail silently; test with a real value (BUL-341).
- [Decoded request paths](decoded-request-paths.md) — Craft routes on the decoded path; decode external data on ingest, encode once (BUL-341).
- [Gate off equals failure](gate-off-equals-failure.md) — a guard returning the failure value can't be tested by return value (BUL-341).
- [Guzzle `ConnectException` is no `RequestException`](guzzle-connect-exception.md) — a `catch (RequestException)` lets DNS / timeout / TLS failures through (`c810340`).
- [Redact V1 Guzzle messages](redact-v1-guzzle-messages.md) — the URI in the message carries `?api_key=`; never log or return it raw.
- [CP assets through their bundle](cp-assets-through-bundle.md) — Craft Cloud only pre-publishes bundle sourcePaths; a file published alone with `getPublishedUrl()` 404s there.
- [`replaceUrl()` forces a trailing slash](replace-url-trailing-slash.md) — WP-only habit; SEO-facing URLs 301 on slash-less Craft sites (BUL-448).
- [Decoded paths written unescaped](url-decode-not-reescaped.md) — the scoped `Url` urldecodes; escape/encode what `replaceUrl()` returns before emitting it (BUL-448).
- [Per-match document-wide `preg_replace` is O(n²)](per-match-preg-replace-quadratic.md) — 10.9 s at 20k URLs vs 3.6 ms with one callback (BUL-448).
- [Timing guards sized to fail](timing-guards-sized-to-fail.md) — the guarded regression must blow the budget ≥ 5×; 5k entries let a quadratic rewrite pass (BUL-448).
- [`createUrlObject()` per item](create-url-object-per-item.md) — rebuilds `getExcludeUrls()` each call, ~43 % of the per-URL sitemap cost (BUL-448).
- [A narrowed language list widens exclusions](narrowed-language-list-widens-exclusions.md) — an unmatched `excluded_languages` code leaves `null` = every language; project-level data reads the unfiltered list (BUL-564).
- [Component state in queue workers](component-state-in-queue-workers.md) — services are singletons under `queue/listen`; a job entry point resets per-request state (BUL-562).
- [Lock waits share the budget](lock-waits-share-the-budget.md) — per-resource `acquire($lock, N)` in a loop adds up; wait `deadline - now` (BUL-562).
- [A WAITING Craft job blocks the runner](waiting-craft-job-blocks-runner.md) — without a worker only the pushing HTML response starts one; re-push a job left waiting (BUL-562).
- [`Cache::exists()` ignores dependencies](cache-exists-ignores-dependencies.md) — a TagDependency-invalidated entry still exists; hints only (BUL-562).
- [RequestUrlService stubs miss a new accessor](request-url-stubs-miss-new-accessor.md) — `getWeglotUrl()`-only stubs run real code once a decision moves to a new method; run touched classes alone.
- [Removed call leaves vacuous tests](removed-call-leaves-vacuous-tests.md) — tests and stub flags built on a dropped call keep passing for the wrong reason.
- [CP JS translations must be registered](cp-js-translations-registered.md) — `Craft.t('weglot', …)` stays English unless `AdminAsset::JS_TRANSLATIONS` lists the key.
- [`registerTranslations()` skips the source language](register-translations-skips-source-language.md) — test JS translation registration in `fr`, never `en-US`.
- [Env-sourced settings skip validation](env-sourced-settings-skip-validation.md) — a `$VAR` setting is never validated where it runs; scope caches to the resolved value, give failures a TTL (BUL-640).
- [`savePluginSettings()` writes the whole node](save-plugin-settings-writes-whole-node.md) — a partial array erases the other settings; keep the raw `$VAR` in the model instead (BUL-640).
- [Autosuggest changes value without `input`](autosuggest-changes-value-without-input-event.md) — lazy lookup, verdict tied to the value, container-aware `focusout` (BUL-640).
- [Language lists mirror hreflang exclusions](language-lists-mirror-hreflang-exclusions.md) — a visitor-facing per-language list built from the language services alone links to excluded pages; filter with `isCurrentPageExcluded()`.
- [Url fixes are tested through the real `createUrlObject()`](url-fixes-test-real-create-url-object.md) — four harnesses build `new Url(...)` directly and pass regardless of the fix.
- [The vendor `Url` strips every `/{code}/`](vendor-url-strips-every-code-segment.md) — known weglot-php bug reported to Weglot; only the bare `/{code}` case is worked around.

## Reusable verdicts (don't re-raise at the same severity)

- [simple_html_dom `save()` lower-cases names](simple-html-dom-save-lowercases.md) — not a mutation when the parser's own flags are used.
- [Cost of a full-page parse](full-page-parse-cost.md) — +1.5 ms at 60 KB, +93 ms at 345 KB; the disclaimer's parse is accepted.
- [Git pathspec `*` crosses `/`](git-pathspec-star-crosses-slash.md) — "`'src/*.php'` misses nested files" is false (codenudge on #66, answered with a reproduction).

- [CHANGELOG lines belong to the release PR](changelog-in-release-pr-only.md) — never raise a missing entry on a feature branch or a plan.

Add a verdict here only when the dev states why a finding is rejected or accepted.

## Review routine

- [Check the Craft floor on a lock bump](craft-floor-check-on-lock-bump.md) — CI only tests the locked Craft; run 5.8.0 in a throwaway copy (#69 baseline).
- [Compare against `origin/master`](compare-against-origin-master.md) — local `master` is often stale and inflates the diff.
- [PHPStan: full run only](phpstan-full-run-only.md) — a path-scoped run reports false "severe errors"; only the config run is evidence.
