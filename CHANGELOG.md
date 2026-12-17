# Release Notes for Weglot

## 1.5.0 - 2026-12-17

- Improvement: The API key setting accepts an environment variable reference such as `$WEGLOT_API_KEY`, so the key no longer has to be stored in `project.yaml`. Existing plain keys keep working. To switch, set `WEGLOT_API_KEY` in `.env`, enter `$WEGLOT_API_KEY` in the field, save, commit `project.yaml`, then rotate the key in Weglot, as the old one stays in your git history.
- Improvement: Adds `craft.weglot.languages`, a Twig variable that lists the languages of the current page with their URLs, so a site can render its own language switcher. Weglot's JavaScript switcher can be turned off with the new *Show Weglot's language switcher* setting (`enableWeglotSwitcher`). See the README.
- Fix: Language switcher links work for translated slugs that contain a space, `?`, `#` or a non-ASCII character.
- Fix: Custom language names set in the Weglot dashboard are shown in the language switcher and the settings screen, and saving the settings with a Weglot 1 key keeps each language's dashboard settings (custom names, custom code, private status) in what it sends to Weglot.
- Fix: The API key no longer appears in the `<!--Weglot error … -->` comment added to an untranslated page or in the Craft logs when a request to Weglot fails.
- Improvement: Updates locked dependencies to clear all reported security advisories — guzzlehttp/guzzle 7.19.1, guzzlehttp/psr7 2.13.8, symfony/serializer 7.4.27, symfony/mime 7.4.27, symfony/http-client 7.4.27, symfony/mailer 7.4.27 and symfony/dom-crawler 7.4.27. The plugin still supports Craft 5.8 and later.

## 1.4.0 - 2026-12-11

- Improvement: Weglot 2 translated slugs are fetched page by page and cached per language, so large projects no longer load every slug in one request. A language not cached yet is fetched over the first visits, and outdated slugs are refreshed in the background by a queue job. Requires the PHP `zlib` extension.
- Fix: URL exclusions now apply to pages reached through their translated slugs, and exclusions set to *Redirect* redirect to the original-language page (they were served untranslated).
- Fix: The settings screen is fully translated when the control panel is in French, including the messages shown by its scripts, and English control panels no longer show French messages after saving the settings.
- Improvement: Updates locked dependencies to clear all reported security advisories — craftcms/cms 5.12.6, guzzlehttp/guzzle 7.18.0, guzzlehttp/psr7 2.13.7, guzzlehttp/promises 2.6.2, web-auth/cose-lib 4.9.0, web-auth/webauthn-lib 5.3.18, spomky-labs/pki-framework 1.6.4 and spomky-labs/cbor-php 3.5.0. The plugin still supports Craft 5.8 and later.

## 1.3.1 - 2026-12-04

- Fix: Languages set to private in the Weglot dashboard are no longer reachable by visitors: their pages return 404 and they are left out of hreflang tags and the language switcher. They stay visible to users logged in to the control panel and when previewed with `?weglot-private=1`; pages served to such a preview are sent with no-cache headers so a full-page cache cannot serve them to everyone.
- Improvement: Updates locked dependencies to clear all reported security advisories — twig/twig 3.31.1, spomky-labs/pki-framework 1.6.3, web-auth/webauthn-lib 5.3.17, symfony/http-client 7.4.25, symfony/mailer 7.4.24 and symfony/serializer 7.4.25, which moves the locked Craft CMS to 5.12.5. The plugin still supports Craft 5.8 and later.

## 1.3.0 - 2026-11-16

- Improvement: Sitemaps served under a language prefix (e.g. `/fr/sitemap.xml`, SEOmatic and SEO by Ether sitemaps and sitemap indexes) now list the translated URLs of that language, with translated slugs and custom URLs applied; excluded URLs and URLs on another host are left out. `/sitemap.xml` is no longer excluded from translation by default.
- Fix: Translated pages send their source-language URL to Weglot, so translated slugs are no longer recorded as new source pages and translated again.
- Fix: Hreflang alternate links use each language's translated slug instead of the slug of the requested page, which pointed to 404 pages.
- Fix: The settings screen images no longer return 404 on Craft Cloud; they are now served through the control-panel asset bundle.
- Improvement: Updates locked dependencies to clear all reported security advisories — phpoffice/phpspreadsheet 5.10.0, symfony/mime 7.4.22, symfony/filesystem 7.4.23, symfony/http-client 7.4.23, symfony/serializer 7.4.23 and symfony/yaml 7.4.23 — all within Craft's version constraints.

## 1.2.9 - 2026-10-27

- Improvement: Adds Weglot 2 support: a Weglot 2 API key connects the site to the Weglot 2 API and CDN, the languages are pulled from the project when the settings are saved, and the control-panel links open the Weglot 2 dashboard. Weglot 1 (`wg_`) keys keep working as before.
- Fix: Slug redirects keep the subdirectory the site is installed in and percent-encode non-ASCII slugs.
- Fix: Tracking parameters (`utm_*`, `gclid`, `fbclid`, `msclkid`…) are no longer copied into the language switcher links and the canonical URL, where a full-page cache such as Blitz could serve them to every visitor.
- Fix: Elements marked `wg-excluded-link` are no longer rewritten when their URL is in a `data-link`, `data-url`, `data-cart-url` or `hx-*` attribute, or when an identical non-excluded link, form or meta tag on the page is rewritten.
- Fix: The AI disclaimer no longer truncates inline scripts on translated pages, and is now inserted for compound selectors and selectors containing quotes.
- Fix: Saving the settings with a Weglot 2 key no longer shows "Weglot sync failed (missing_private_key)", and the settings are synced to Weglot.
- Fix: The settings screen and the API-key check no longer error when the Weglot API is unreachable.
- Fix: The "Go on my front page" button of the onboarding popup now opens the site in its first translated language.
- Fix: Removes the extra spacing between elements in the control-panel modals.

## 1.2.8 - 2026-07-29

- Fix: Same-document links (fragment-only `#anchor` / `#/spa/route` and query-only `?foo=bar` hrefs) are no longer rewritten with a language prefix on translated pages; they now stay relative to the current page instead of being rebased onto the language root (e.g. `#/booking/step-1?` no longer becomes `/fr/#/booking/step-1?`), fixing in-page and SPA navigation.
- Fix: Restores translation of the `srcset` attribute on `<img>` in translated pages. The responsible checker was dropped in the library split, so a translated `src` could previously coexist with original-language `srcset` URLs.
- Fix: The `media_enabled` and `external_enabled` options now correctly disable translation of media attributes (`src`, `data-src`, `srcset`) and external links respectively; a class-name matching bug previously made both toggles silent no-ops.
- Improvement: Migrates the bundled Weglot PHP library to weglot-php 1.9.9, whose parsing layer is now extracted into a separate weglot-parser-php 0.1.1 dependency; the scoped vendor and the DOM/regex checker wiring were updated accordingly, with no change to translation output.
- Improvement: Updates locked dependencies to clear all reported security advisories — guzzlehttp/guzzle 7.15.2, guzzlehttp/psr7 2.13.0, and craftcms/cms 5.10.12 (pulling fixed phpoffice/phpspreadsheet and web-auth/webauthn-lib) — all within the existing version constraints.

## 1.2.7 - 2026-07-13

- Fix: URLs using non-navigational schemes (mailto:, tel:, sms:, javascript:, data:, ...) are no longer rewritten with a language prefix; only http/https links go through language rewriting and slug translation.

## 1.2.6 - 2026-06-23

- Improvement: Adds htmx attribute URL rewriting support, extending the existing URL replacement pipeline to translate URLs found in `hx-*` attributes.
- Improvement: Reverses the release order and adds dates to each entry to improve display in the Craft CMS Plugin Store.

## 1.2.5 - 2026-06-18

- Fix: Language switcher links and `original_path` in the `weglot-data` payload are now computed from the source-language slug instead of the current translated slug, so every switcher link resolves to the correct per-language URL when browsing a translated page.
- Fix: Slug translation now matches every path segment against the slug maps instead of only the first one, so nested URLs (e.g. blog articles under `blog/`) are correctly redirected to their translated slug and resolved back to the source entry — fixing missing redirects and 404s on translated article URLs.
- Fix: In-memory slug-map memoization is now keyed by the requested destination-language set, preventing languages from being dropped within a single request depending on call order.

## 1.2.4 - 2026-05-18

- Improvement: Adds an opt-in Algolia integration (enableAlgolia) that injects a new frontend script to intercept Algolia search requests via xhook, reverse-translate the query parameter through the Weglot API (with caching/debouncing), and route the request through the Weglot proxy.
- Improvement: Upgrades craftcms/cms from 5.9.5 to 5.9.15 and removes the thamtech/yii2-ratelimiter-advanced dependency from composer.lock.
- Improvement: Updates ParserService::getParser() to propagate a sanitized incoming wg-editor-session request header as an outbound editor-session header (when present) and to always include a weglot-integration: Craft CMS Plugin header on Weglot HTTP requests.
- Improvement: Introduces a large set of new unit tests covering helpers, settings validation, URL eligibility/path rewriting, link replacement, hreflang generation, redirect language selection, slug translation, option parsing/excludes, and translation rendering/error handling; older targeted tests are removed/reworked into broader suites.

## 1.2.3 - 2026-03-09

- Improvement: ReplaceLinkService::replaceUrl() now detects when an input URL points to a different host than the current request and returns it unchanged, preventing Weglot language rewriting/slug translation from affecting external links.

## 1.2.2 - 2026-03-02

- No public release notes.

## 1.2.1 - 2026-02-19

- Improvement: merge all dynamic selectors into the whitelist before injecting Weglot scripts in the DynamicsService.

## 1.2.0 - 2026-02-16

- Improvement: Use navigator.sendBeacon instead of fetch when supported by the browser for sending data in the background.
- Improvement: Add slug translation support for better handling of translated URLs.
- Improvement: Add a new “dynamics” option in the admin interface to give more control over dynamic content behavior.
- Improvement: Add reverse translation support for Craft’s search base to improve multilingual search handling.

## 1.0.0 - 2026-01-12

- Add auto-redirect feature
- Add Pageviews feature
- Remove credentials, keepalive and header content type from header

## 0.2.2-beta - 2025-11-27

- Update cookieValidationKey and csrfParam configuration directly on construct

## 0.2.1-beta - 2025-11-27

- Update cookieValidationKey and csrfParam configuration

## 0.2.0-beta - 2025-11-20

- Update admin-design

## 0.1.5-alpha - 2025-11-06

- Update CI add classmap directly on composer.json

## 0.1.4-alpha - 2025-11-03

- Update CI add classmap directly on composer.json

## 0.1.3-alpha - 2025-10-31

- Update CI add classmap directly on composer.json

## 0.1.2-alpha - 2025-10-31

- Add classmap for autoload

## 0.1.1-alpha - 2025-10-31

- Use intermediate build directory for php-scoper output

## 0.1.0-alpha - 2025-10-28

- Initial alpha release