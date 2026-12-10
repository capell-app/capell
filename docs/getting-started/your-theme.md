# Your theme

Change how the site looks. This is the third getting-started page: [install](install.md), [first page](create-your-first-page.md), **your theme**, [a widget](add-a-widget.md), [go live](go-live.md).

## On a starter-kit project

The public views are in `resources/views/capell/themes/capell-app/studio` and the colours are in `public/css/starter.css`. Edit them and reload; there is no build step. [Build a client site](build-a-client-site.md) walks through a re-brand.

## Switch theme

Preview and apply an installed theme in the [Theme Library](../admin/theme-library.md), or from the terminal:

```bash
php artisan capell:theme:activate default
```

With more than one site, add `--site=<id>` or `--all-sites`.

## Write your own theme

The scaffold builds on the package that provides the default theme, so keep that package installed.

```bash
php artisan capell:make:theme studio-north --local
```

This creates a package under `packages/studio-north-theme` with a page view, a hero section, a stylesheet and a contract test. Run the commands it prints, in order: they add the package with Composer, install the theme, generate its assets and check it. Then apply it:

```bash
php artisan capell:theme:activate studio-north
php artisan capell:frontend-after-install --apply
```

The second command installs the frontend dependencies and builds the assets. Edit the views and `resources/css/theme.css` in the package, then build again.

Public views render prepared data. Do not query models or lazy-load relationships in them; see the [public HTML safety contract](../frontend/public-html-safety.md).

## Next steps

- [A widget](add-a-widget.md) puts your own component on a page.

Dive deeper (optional): [Creating custom themes](../packages/creating-custom-themes.md), [Choose your frontend](../frontend/choose-your-frontend.md).
