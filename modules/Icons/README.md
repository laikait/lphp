# LPHP Icons module

<!-- Twig below: GitHub Pages must not run it as Liquid. {% raw %} -->

The Icons module renders SVG icons inline from Twig, PHP, or a module service. Icons use the surrounding text color by default, and flag artwork keeps its own colors.

## Install or disable the module

Copy this folder to `modules/Icons` in an LPHP project. LPHP discovers it through the default module path. The Tabler interface icons and country and territory flags work immediately after the framework’s normal Composer install. If the project uses a warmed module discovery cache, run `php laika cache:clear` after adding the folder.

To enable the full Simple Icons logo pack, enable PHP’s `dom` extension and run this from the LPHP project root.

```sh
composer --working-dir=modules/Icons install --no-dev
```

This installs the optional pack under `vendor/lphp-icons`. The Icons module also recognizes the pack if it is already installed as an application dependency. The `dom` extension is also used when registering custom SVGs.

Set `modules.disabled` to include `Icons` to turn the module off. Modules that use these helpers or the factory can declare `$module->requires('Icons', '^1.0')`.

## Browse the catalog

From the project directory in PowerShell, start the development server.

```powershell
php laika serve
```

Open [the icon catalog](http://127.0.0.1:8080/icons-demo). Search by name, title, or keyword, filter by pack and style, and open **Usage** to copy its Twig or PHP code. **Icon examples** shows aliases, badges, RTL mirroring, brand colors, and sprites. The route is public whenever the Icons module is enabled.

| Name | Pack | Variants |
|---|---|---|
| `search` or `ui:search` | Tabler interface icons | `outline` (default), `filled` where available |
| `brand:github` | Simple Icons logos | `logo` |
| `flag:bd` | Country and territory flags | `4x3` (default), `4x2` (wide), `1x1` |
| `billing:invoice-paid` | An icon registered by a module | `outline` (default), `filled` if registered |

The module includes the original licenses for [Tabler](catalog/TABLER-LICENSE.txt) and [Flag Icons](catalog/FLAGS-LICENSE.txt). The optional Simple Icons pack includes `LICENSE.md` and `DISCLAIMER.md`. Brand catalog entries display source, license and brand-guideline information when available.

## Render an icon

```twig
{{ icon('search', { size: 20 }) }}
{{ icon('search', { weight: 'thin' }) }}
{{ icon('search', { weight: 'bold' }) }}
{{ icon('heart', { variant: 'filled', label: 'Favorite' }) }}
{{ icon('brand:github') }}
{{ icon('flag:bd', { variant: '1x1', label: 'Bangladesh' }) }}
{{ icon('flag:bd', { variant: '4x2', size: 32, label: 'Bangladesh' }) }}
```

The `4x2` variant centers the rectangular flag artwork in a 2:1 SVG viewport. The extra space at the sides is transparent, preserving the flag’s proportions.

In a PHP template, use `<?= $view->call('icon', 'search', ['size' => 20]) ?>`. In a service, inject `App\Modules\Icons\IconFactory` and call `$icons->render('search', ['size' => 20])`. Use `$icons->has($name, $variant)` before rendering a name chosen from application data. `render()` throws `InvalidArgumentException` for an unknown name, unavailable variant, or invalid option. `catalog()` returns metadata grouped by pack, including module registrations.

| Option | Meaning |
|---|---|
| `variant` | One of the icon’s registered styles |
| `size` | Longest side in pixels, from 1 to 512. The other side follows the SVG proportions. Defaults to 24. |
| `class` | CSS classes to add to the SVG |
| `color` | A named or hexadecimal color for artwork that uses `currentColor`. Use `brand` for a logo’s catalog color. |
| `weight` | Outline preset: `thin` (1 SVG unit), `normal` (the artwork’s default), or `bold` (3 SVG units) |
| `stroke_width` | Exact outline stroke width from 0 to 8 SVG units. Takes precedence over `weight`. |
| `badge` | Corner marker from `check`, `warning`, `lock`, or `dot` |
| `badge_position` | `top-left`, `top-right`, `bottom-left`, or `bottom-right` (default) |
| `flip` | Set to `rtl` to mirror artwork inside an element with `dir="rtl"`. Include `icon_styles()` once. |
| `sprite` | Name of a same-page sprite declared with `icon_sprite()` |
| `label` | Accessible name for a standalone icon. Icons are hidden from assistive technology by default. |

When an icon appears inside a labeled button or next to visible text that already gives its meaning, leave `label` empty. Give icon-only buttons their own accessible name.

## Add a status or adapt to layout direction

Include `{{ icon_styles() }}` in the page head when using RTL mirroring. Mark directional artwork with `flip: 'rtl'` and set `dir` on the document or a containing element. A badge stays at its specified corner when the artwork mirrors. If the icon carries the only visible status, include that status in its accessible label.

```twig
{{ icon('user', { badge: 'check', label: 'Verified user' }) }}
{{ icon('arrow-right', { flip: 'rtl' }) }}
{{ icon('brand:firefox', { color: 'brand', label: 'Firefox' }) }}
```

Use the logo’s usage guidance displayed in the gallery when selecting brand colors.

## Add a module icon

Save the SVG under your module directory and register it during boot. Names are lowercase and namespaced, so different modules can define the same short name.

```php
$source = $module->path('icons/invoice-paid.svg');
$module->onBoot(static function (\App\Modules\Icons\IconFactory $icons) use ($source): void {
    $svg = file_get_contents($source);
    if ($svg === false) {
        throw new \RuntimeException('Could not read the invoice icon.');
    }
    $icons->register('billing:invoice-paid', $svg);
});
```

Registered SVGs need the SVG namespace, a positive `viewBox`, and static geometry. Local gradients, masks and clipping paths are supported. LPHP gives their IDs a unique prefix on each render. Scripts, event attributes, foreign content, arbitrary CSS, and external references are rejected.

Use `alias()` during module boot to share a semantic name across templates. Aliases can point to built-in icons, module icons, or other aliases. They resolve to the target’s styles and are listed in the catalog under their own namespace.

```php
$module->onBoot(static function (\App\Modules\Icons\IconFactory $icons): void {
    $icons->alias('action:save', 'device-floppy');
});
```

Call `{{ icon('action:save') }}` in Twig. An alias can be declared before its target is registered. Render it once the target is available.

## Reuse repeated artwork with a sprite

Define a named set once per page. List an icon name or a `{ name, variant }` entry for each style the page uses. Use the sprite name and matching variant on each icon instance. Sizes, outline weights, labels, badges, and colors are set per instance.

```twig
{{ icon_sprite('orders', ['search', { name: 'heart', variant: 'filled' }]) }}
{{ icon('search', { sprite: 'orders', size: 18 }) }}
{{ icon('heart', { sprite: 'orders', variant: 'filled', label: 'Favorite' }) }}
```

In PHP, call `$icons->sprite('orders', ['search'])` or `$view->call('icon_sprite', 'orders', ['search'])`. The sprite and its references use the same document.

Use `icon.options` for shared size, stroke, or CSS defaults. It receives the options and canonical icon name. Explicit caller options can take precedence by adding defaults only when a key is absent.

```php
$module->filter('icon.options', static function (array $options, string $name): array {
    return $name === 'search' ? $options + ['size' => 20] : $options;
});
```

## Refresh the bundled artwork

The [catalog version file](catalog/versions.json) records the pinned Tabler and Flag Icons versions. Extract the two official npm archives and run `php modules/Icons/tools/import-icon-catalog.php <tabler-package-directory> <flag-icons-package-directory>` from the LPHP project root. The importer validates all SVGs before writing the catalog. Review the regenerated licenses and run `composer check`. Change the version in the module’s [Composer manifest](composer.json) when updating the optional logos and their upstream metadata.

<!-- {% endraw %} -->
