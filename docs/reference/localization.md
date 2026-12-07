# Localization

<!-- Twig below: GitHub Pages must not run it as Liquid. {% raw %} -->

LPHP reads translations from the database by default. Run the migration and
seed the shipped English and Bengali messages before serving translated pages.

```sh
php laika migrate
php laika localization:import
```

When upgrading an application with translation files, use
`php laika localization:import --legacy` after migrating and while the old
`lang/` directories are still available. It imports application and installed
module messages, including scopes and plurals. Existing customized database
messages take precedence. Move a custom country map to `localization.countries`
in `config/localization.php`, verify translated pages, then remove the old
translation files. `LOCALIZATION_STORE=files` still selects the file backend
for deployments preparing the cutover.

The migration and importer use the default database connection. For a named
connection, set `LOCALIZATION_CONNECTION` and pass the same name to
`php laika migrate --connection=<name>`.

## Translate in a template

```twig
{{ 'updated'|local }}
{{ 'user_update_success'|local({user: user.name}) }}
{{ 'Billing.invoice_created'|local }}
```

With the shipped English messages, the second line prints
`Some User updated successfully`.

The result is text, and Twig escapes it like every other value: a parameter
holding `<script>` prints as `&lt;script&gt;`, and so does HTML written into
the translation itself. There is no way to mark a translation as trusted HTML.

In a PHP template, `$view->local()` does the same and you escape it yourself:

```php
<?= $view->escaper()->html($view->local('user_update_success', ['user' => $name])) ?>
```

## Translate in PHP

Inject `Localization`:

```php
use App\Engine\Localization\Localization;

final class InvoiceMailer
{
    public function __construct(private readonly Localization $localization) {}

    public function subject(string $user): string
    {
        return $this->localization->get('Billing.invoice_for', ['user' => $user]);
    }
}
```

| Method | Does |
|---|---|
| `get($key, $parameters = [])` | the translation, or `$key` itself when there is none |
| `has($key)` | whether a translation exists (in the active locale or a fallback) |
| `locale()` | the active locale, decided on first use |
| `setLocale('bn')` | use `bn` from now on |
| `setLocale('admin/bn')` | use `bn`, checking the `admin` scope before unscoped messages |
| `directory()` | the scope chosen that way (`admin`), or `null` |
| `available()` | enabled locales |

`setLocale()` is for a command, job, email, or test. It throws
`LocalizationException` for an unavailable locale or scope. Only code can
select a scope, and `locale()` still returns the locale alone.

## Database tables

`locales` defines the languages offered by the application. Store canonical
codes such as `en`, `bn`, or `pt-BR` in `code`, the display label in
`name`, and the availability flag in `is_enabled`.

`translations` holds one message per locale, namespace, scope, group, and
message key. Those five columns form the primary key and index for loading a
group. Use an empty namespace for application translations and an empty scope
for general messages.

| PHP or Twig key | `namespace` | `group_name` | `message_key` |
|---|---|---|---|
| `updated` | `''` | `shared` | `updated` |
| `Billing.invoice_created` | `Billing` | `shared` | `invoice_created` |
| `Billing.invoices.created` | `Billing` | `invoices` | `invoices.created` |

Store `message` as JSON text. Encode a plain message as a JSON string or
store an object of plural forms. Set `is_customized` to true and supply a UTC
`updated_at` when changing a message through your application so future
imports preserve that edit.

LPHP reads only the group in use, then checks the next locale in the fallback
chain when a key is missing. It caches up to 16 groups in memory and clears
them between requests and jobs. Changes appear on the next request or job.

## Plurals

A message that depends on a number gives one form per plural category, and the
`count` parameter picks one by the rules of the language:

Store the following JSON object in the English `cart` message:

```json
{
    "=0": "Your cart is empty",
    "one": ":count item in your cart",
    "other": ":count items in your cart"
}
```

```twig
{{ 'cart'|local({count: cart.size}) }}
```

```php
$localization->get('cart', ['count' => 3]);   // "3 items in your cart"
```

- **Categories** are CLDR's: `zero`, `one`, `two`, `few`, `many`, `other`. Each
  language uses some of them — English `one` and `other`, Russian adds `few` and
  `many`, Arabic uses all six — and the rules are ICU's, through `intl`.
  Bengali counts 0 as `one`, for example; you never write that rule yourself.
- **`=0`, `=1`…** match one exact count, and are tried first.
- **`other` is required**, and is used when the count's category is missing or
  there is no `count` at all.
- A message found in the fallback language is pluralised by **that** language's
  rules, so an English fallback reads as correct English.

## Module translations

Use the module ID as its translation namespace, the same name you use for
its templates. For example, prefix a billing key with `Billing.` and a shared
module key with `Shared.`. Removing or disabling a module stops its
translations from resolving while preserving its data.

## Which language is used

The first of these that names an available language wins:

1. **The `language` cookie.** The visitor chose.
2. **The visitor's country**, through the configured country map.
3. **The browser's `Accept-Language`**, in its order of preference.
4. **`en`**, or the first enabled locale when English is unavailable.

Each tag is tried from most to least specific. A cookie of `bn-BD` can be
satisfied by `bn`. A command or job begins with the default locale and can
choose a different one with `setLocale()`.

## Missing translations

A key is looked up in the active language, then each less specific form of it
(`bn-BD`, then `bn`), then `en`. If all of them miss, the key itself is shown,
so a missing translation is visible on the page rather than blank. Modules
follow the same rule.

A placeholder with no parameter stays as it is: `:user updated successfully`.

With `APP_DEBUG=true`, each missing key is logged once per request at `debug`
level, with the key and the locale.

## Letting a visitor choose

Set the `language` cookie from your own route. Check the value first:

```php
use App\Engine\Http\Cookie;
use App\Engine\Http\RedirectResponse;
use App\Engine\Http\Request;
use App\Engine\Localization\Localization;

$routes->post('/language', static function (Request $request, Localization $localization): RedirectResponse {
    $locale = (string) $request->input('locale');

    if (!\in_array($locale, $localization->available(), true)) {
        $locale = $localization->locale();
    }

    return (new RedirectResponse('/'))->withCookie(new Cookie(
        'language',
        $locale,
        expires: \time() + 31_536_000,
        secure: $request->isSecure(),
    ));
})->name('language.switch');
```

The cookie is `HttpOnly` and `SameSite=Lax` by default. The framework does not
render a language picker; that is your template's job.

## Country detection

Off by default. Behind a CDN or proxy that sends the visitor's country, name the
header and list the proxy as trusted:

```php
// config/localization.php
return ['country_header' => 'CF-IPCountry'];

// config/http.php
return ['trusted_proxies' => ['173.245.48.0/20']];   // an address or a CIDR block
```

or `LOCALIZATION_COUNTRY_HEADER=CF-IPCountry` in the environment.

**The header is read only when the request came from a trusted proxy** — the
same `http.trusted_proxies` list that decides whether `X-Forwarded-For` is
believed. From anyone else it is ignored, so a client cannot pick its own
country. `XX` and anything that is not a two-letter code count as unknown.

Set the country policy in `config/localization.php`:

```php
return [
    'countries' => [
        'BD' => 'bn',
        'US' => 'en',
        'DE' => 'de',
    ],
];
```

A locale named here must be enabled before it can be selected.

### A local MaxMind database

Without a CDN, the country can come from a MaxMind database on the server:
GeoLite2 (free, needs a MaxMind account to download) or GeoIP2, **Country or
City** — both have the country, and City is simply larger. The reader,
`maxmind-db/reader`, is installed with the framework; only the database file is
yours to download.

```php
// config/localization.php
return ['maxmind_database' => 'system/GeoIP/GeoLite2-Country.mmdb'];
```

or `LOCALIZATION_MAXMIND_DATABASE=...`. A relative path is from the project
root. Keep the file outside `public/`, and refresh it with MaxMind's
`geoipupdate` — addresses move between countries.

- The lookup is local: a few microseconds, no network, and the file is opened
  only when a request actually needs a country.
- The address is `Request::ip()`, which believes `X-Forwarded-For` only from
  `http.trusted_proxies`. Behind an unlisted proxy every visitor looks like the
  proxy.
- The record's `country` is used, and `registered_country` only when there is
  none. An address MaxMind does not know (a private network, localhost) is no
  country, and resolution moves on to the browser.
- A missing file, a file that is not a MaxMind database, or one with no
  countries (ASN, ISP) stops the request with a `LocalizationException` that
  says which.

**MaxMind tells you where an address is, not what its user reads.** The
language comes from `localization.countries`. A record's `names` field holds
the *country's name* in a few languages; it is not the visitor's language and
is not used.

With both `country_header` and `maxmind_database` set, the trusted header is
asked first and the database answers when it has nothing.

### Your own country source

To use something else, bind `CountryResolver` in a module:

```php
use App\Engine\Container\ServiceRegistrar;
use App\Engine\Http\Request;
use App\Engine\Localization\CountryResolver;

$module->services(static function (ServiceRegistrar $services): void {
    $services->singleton(CountryResolver::class, MyCountryResolver::class);
});

final class MyCountryResolver implements CountryResolver
{
    public function country(Request $request): ?string
    {
        // A two-letter code, or null when unknown.
    }
}
```

Keep it local: it runs for any request that translates something and has no
language cookie.

## Caches in front of the application

A response that translated something using the request's language carries:

```
Vary: Cookie, Accept-Language
```

plus the country header when one is configured, so a CDN or page cache keeps
one copy per language instead of serving the first visitor's to everyone. A
response that translated nothing, or used `setLocale()`, is not marked.

A country found in a MaxMind database comes from the visitor's address, which
no `Vary` header can name. Do not put a shared page cache in front of pages
localized that way; use the CDN's country header instead, or mark those
responses `Cache-Control: private`.

## If it doesn't work

| Symptom | Cause | Fix |
|---|---|---|
| The key is printed instead of the text | No translation in the fallback chain has the key, or the prefix is wrong | Check the message in `translations`. A module key starts with its module ID, such as `Billing.` |
| `Unknown "local" filter` | A Twig engine built outside `Bootstrap` | Render through the application's `TemplateManager` |
| The cookie is ignored | The locale is unavailable, or the value is invalid | Check the canonical code and availability in `locales` |
| The country is ignored | The request did not come from `http.trusted_proxies`, or no `country_header` | Configure both |
| `the MaxMind reader is not installed` | The package was removed from `vendor/` (it is a regular dependency) | `composer install` |
| Every visitor gets the same country from MaxMind | The app sees the proxy's address | Add the proxy to `http.trusted_proxies` |
| `pt_BR.php` is not a language | File names are canonical tags | Rename it `pt-BR.php` |

<!-- {% endraw %} -->
