---
name: plugin-forces-default-js-switcher
description: The plugin always loads Weglot's default JS switcher and the CDN switcher script ignores hide_switcher — only enableWeglotSwitcher turns it off; any doc or feature claiming the JS switcher can be hidden must be checked against this.
type: architecture
---

`Plugin.php` `EVENT_BEGIN_PAGE` calls `FrontEndScriptsService::injectSwitcherAssets()`, whose `$forceDefault = true` makes `HelperSwitcher::buildSwitcherAssets()` always add the `default` template script (plus `weglot.min.css`) alongside any switcher templates from `custom_settings.switchers`; `OptionService::generateWeglotData()` also writes `switchers: [{name: 'default'}]` when the project has none. The CDN script (`cdn.weglot.com/switchers/default.*.min.js`) reads `#weglot-data` and never reads `hide_switcher` (only `hide_switcher_watermark`) — verified by reading the downloaded bundle, 2026-12-10. `hide_switcher` is a `Weglot.initialize()` option of `weglot.min.js`, which `injectWeglotScripts()` (dynamics) already sets to `'true'`. No dashboard setting was found that hides it. The opt-out is `Settings::$enableWeglotSwitcher` (default `true`), added with `craft.weglot.languages`.

**Why:** a README told users to hide the switcher in the dashboard before anyone checked the plugin forced it back.
**How to apply:** any doc, setting or feature that claims the JS switcher can be hidden, replaced or moved must name `enableWeglotSwitcher` or show the code path that skips `injectSwitcherAssets()`. Turning it off also drops `weglot.min.css` and every dashboard-configured switcher template.
