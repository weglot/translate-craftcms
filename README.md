![Banner](./src/resources/banner.png)

# Weglot

Translate your Craft website in 110+ languages within minutes with Weglot Translate, without any coding.

## Requirements

This plugin requires Craft CMS 5.8.0 or later, and PHP 8.2 or later.

## Installation

You can install this plugin from the Plugin Store or with Composer.

#### From the Plugin Store

Go to the Plugin Store in your project’s Control Panel and search for “Weglot”. Then press “Install”.

#### With Composer

Open your terminal and run the following commands:

```bash
# go to the project directory
cd /path/to/my-project.test

# tell Composer to load the plugin
composer require weglot/craft-weglot

# tell Craft to install the plugin
./craft plugin/install weglot
```

#### With DDEV

If you are managing your project with DDEV, you can use its built-in commands to achieve the same result. Run these commands from the root of your project on your local machine:

```bash
# tell Composer to load the plugin via DDEV
ddev composer require weglot/craft-weglot

# tell Craft to install the plugin via DDEV
ddev craft plugin/install weglot
```

## Native language switcher

`craft.weglot.languages` lists the languages of the current page, so you can render your own language switcher in Twig instead of Weglot's JavaScript one.

So visitors don't see both, turn off **Show Weglot's language switcher** in the plugin settings, or set it per environment in `config/weglot.php`:

```php
return [
    'enableWeglotSwitcher' => false,
];
```

This stops the plugin from loading Weglot's JavaScript language switcher, and any other switchers set up in your Weglot dashboard. On a site behind a full-page cache, the switcher disappears once the cache is cleared.

```twig
{% set languages = craft.weglot.languages %}
{% if languages|length > 1 %}
  <ul>
    {% for language in languages %}
      <li><a {{ attr(language.attributes) }}>{{ language.name }}</a></li>
    {% endfor %}
  </ul>
{% endif %}
```

The original language comes first, followed by the languages visible to the current visitor. Languages the current page is excluded from in your Weglot settings are left out, as they are from the hreflang tags. Each language has:

| Key | Value |
|---|---|
| `code` | The Weglot language code, e.g. `fr` |
| `externalCode` | The code used in URLs, e.g. `fr` (custom language codes set in Weglot are not applied) |
| `name` | The display name |
| `englishName` | The English name, or the custom name set in Weglot |
| `url` | The current page in that language, with its translated slug |
| `current` | `true` for the language of the current page |
| `attributes` | `href`, `hreflang`, `lang`, `data-wg-notranslate`, `data-wg-excluded-link`, and `aria-current="page"` on the current language |

If you write the link markup yourself instead of using `attributes`, keep both `data-wg-*` attributes on the link:

- `data-wg-excluded-link` stops Weglot from rewriting the `href` to the language of the page being viewed.
- `data-wg-notranslate` stops Weglot from translating the language names.

The list is empty in the control panel, in console requests, and before an API key is set.

On a site installed in a subdirectory, or a path-based multisite (e.g. `https://example.com/uk/`), the language code is placed before the site's base path (`/fr/uk/page` instead of `/uk/fr/page`). Weglot's JavaScript switcher has the same limitation.
