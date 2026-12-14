---
name: save-plugin-settings-writes-whole-node
description: Craft's savePluginSettings() writes toArray(array_keys($settings)) as the WHOLE plugins.<handle>.settings node — a partial array erases every other setting.
type: feedback
---

`vendor/craftcms/cms/src/services/Plugins.php:743-747`: after `setAttributes($settings, false)`, the project-config value is `getSettings()->toArray(array_keys($settings))`, set on `plugins.weglot.settings` in one go. The BUL-640 plan review suggested passing only the changed keys in `Plugin::afterSaveSettings()` to keep a config-file-overridden API key out of `project.yaml`; that would have wiped `apiKey` and every other setting. Caught while coding, step dropped.

**How to apply:** never suggest partial `savePluginSettings()` calls. To keep a secret out of project config, keep the raw reference (`$WEGLOT_API_KEY`) in the model and resolve it on read; document config-file overrides as the string `'$WEGLOT_API_KEY'`, never `App::env(...)` (the resolved value would be written back on the next save).
