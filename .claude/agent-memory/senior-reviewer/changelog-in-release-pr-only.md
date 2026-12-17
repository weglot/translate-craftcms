---
name: changelog-in-release-pr-only
description: CHANGELOG entries are written in the release PR, never on a feature branch or in a plan; don't raise a missing entry, ask for a PR title or body that states the user-visible change.
type: feedback
---

`/weglot-craft-change-control` § Changelog: entries are written by `/release` (#57, #61, #65). A feature PR only needs a title that can become the `- Fix:` / `- Improvement:` line. The reviewer asked for a CHANGELOG line in both plan reviews of the bare `/{code}` fix and had to retract it in the diff review.

**Why:** a feature branch that edits `CHANGELOG.md` conflicts with the release PR and pre-empts its wording.
**How to apply:** never raise a missing CHANGELOG entry on a feature branch or a plan. Ask instead for a PR title or body that states the user-visible change, including any behaviour change (e.g. exclusion rules now matching more URLs).
