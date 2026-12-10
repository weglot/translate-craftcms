---
name: public-extension-points-backward-compat
description: The plugin's public surface for third-party Craft code and installed sites — the two EVENT_REGISTER_* events and their payload, the Settings model properties, the weglot/* routes — never rename or re-type them; a behaviour change that could surprise an installed site ships opt-in.
type: feedback
---

What installed sites and third-party plugins depend on:

| Surface | Where | Contract |
|---|---|---|
| `Plugin::EVENT_REGISTER_WHITELIST_SELECTORS` = `'registerWhitelistSelectors'`, `Plugin::EVENT_REGISTER_DYNAMICS_SELECTORS` = `'registerDynamicsSelectors'` | `src/Plugin.php:57-58`, fired in `src/services/DynamicsService.php:48,52` | event class `RegisterSelectorsEvent`, public `array<int, array{value: string}> $selectors` (`src/events/RegisterSelectorsEvent.php`) |
| Settings properties (`apiKey`, `languageFrom`, `languages`, `enableDynamics`, `enableAlgolia`, `enableWeglotSwitcher`, `enableTranslatedSlugs` (no CP field, `config/weglot.php` only), `dynamicsWhitelistSelectors`, `dynamicsAllowedUrls`, `hasFirstSettings`, `showBoxFirstSettings`) | `src/models/Settings.php` | stored in the project config and overridable from `config/weglot.php`; renaming one silently resets it on every site |
| Twig variable `craft.weglot.languages` | `src/variables/WeglotVariable.php`, `OptionService::getSwitcherLanguages()`, registered on `CraftVariable::EVENT_INIT` in `src/Plugin.php` | site templates render switchers from it: never rename or re-type the entry keys `code`, `externalCode`, `name`, `englishName`, `url`, `current`, `attributes`, nor drop an attribute from `attributes` |
| Routes `weglot/router/forward`, `weglot/api/*` | `src/Plugin.php:268-289`, `src/controllers/` | URL rules and CP JS depend on the names |
| Plugin handle `weglot`, class `weglot\craftweglot\Plugin` | `composer.json` `extra` | changing either uninstalls the plugin from Craft's point of view |

Rules:

- **Never rename an event constant or its string value, never change the payload shape.** Add a new event and keep the old one firing.
- **Never rename or re-type a `Settings` property** without a migration of the stored value.
- **A behaviour change that could break an installed site ships opt-in** (a setting, default = old behaviour) — the Algolia integration shipped behind `enableAlgolia` (CHANGELOG 1.2.4). Product-approved exception: Weglot 2 translated slugs ship on by default (WP parity, BUL-341 / BUL-371, 2026-10-26), with the opt-out `enableTranslatedSlugs = false` in `config/weglot.php` — don't re-raise it. Dev-approved exception: `/sitemap.xml` is no longer a default exclusion and translated sitemaps are rewritten by default (BUL-448, 2026-11-13) — the exclusion was a mis-port of WP's `/sitemaps.xml`, WP translates sitemaps; `/sitemap.xsl` stays excluded. Dev-approved exception: languages set to private in the Weglot dashboard are hidden from visitors by default — 404, no hreflang, no switcher entry (BUL-564, 2026-12-03) — private mode had never been implemented, an opt-in would keep the bug; preview stays open to admins, users with `accessCp`, `?weglot-private=1`, the `weglot_allow_private` cookie and the `Weglot-Private: 1` header. Dev-approved exception: URL exclusions set to *Redirect* in the dashboard now 301 to the original-language page, capped at a day, on Weglot 1 and 2 (2026-12-07) — the branch had never run (the scoped `Url::getExcludeOption()` answers `true` for REDIRECT, the plugin tested for a string), so those pages were served untranslated; an opt-in would keep the bug.
- The scoped vendor classes are **not** public: third parties must not depend on `Weglot\Vendor\…`.

**Why:** the plugin is distributed on the Craft Plugin Store; a customer's module listening to `registerDynamicsSelectors` breaking on update is a support ticket, not a failing test.
**How to apply:** review any diff touching `Plugin::EVENT_*`, `RegisterSelectorsEvent`, `Settings` properties, URL rules or `composer.json` `extra`.
