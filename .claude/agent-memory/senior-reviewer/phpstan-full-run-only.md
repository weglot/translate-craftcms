---
name: phpstan-full-run-only
description: PHPStan run on file paths reports "Result is incomplete because of severe errors" falsely — only the full config run is gate evidence.
type: feedback
---

`vendor/bin/phpstan analyse <files>` prints "Result is incomplete because of severe errors" with no detail, while `vendor/bin/phpstan analyse` (paths from `phpstan.dist.neon`) returns `[OK]` on the same tree (seen on `fix/translate-missing-ui-strings`, 2026-12-07). Passing paths drops the bootstrap and scan paths the config sets up.

**How to apply:** never quote a path-scoped PHPStan run as gate evidence, and never report it as a failure. Run the full analysis (`composer run phpstan` or `/deploy-check`).
