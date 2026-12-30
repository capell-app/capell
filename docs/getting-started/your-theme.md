# Your theme

Change how the site looks. This is the third getting-started page: [install](install.md), [first page](create-your-first-page.md), **your theme**, [a widget](add-a-widget.md), [go live](go-live.md).

## Switch theme

Preview and apply an installed theme in the [Theme Library](../admin/theme-library.md), or from the terminal:

```bash
php artisan capell:theme:activate default
```

With more than one site, add `--site=<id>` or `--all-sites`.

## Your own colours and fonts

```bash
php artisan capell:make:theme studio-north
```

With only a name, the command writes one file, `resources/capell/presets/studio-north.json`. It adds no package and runs no Composer step. Edit the colours and fonts in the file, then choose it as a preset of the default theme.

## Write your own theme

Take this route when you want to change the templates too.

The scaffold builds on the package that provides the default theme, so keep that package installed.

```bash
php artisan capell:make:theme studio-north --local
```

This one command creates a package under `packages/studio-north-theme` with a footer view that replaces the default theme's footer, a stylesheet and a contract test, then sets it up: it adds the package with Composer, installs it, makes it the live theme for the default site (other sites keep theirs), builds its assets and checks it. Edit `resources/views/components/footer/index.blade.php` and `resources/css/theme.css` in the package, then run:

```bash
php artisan capell:frontend-after-install --apply
```

It builds the stylesheet and refreshes the pages Capell has already stored, so reload the site to see your changes. To change another part of the site, copy that view from the default theme's `resources/views` to the same path in your package.

If a step fails, the command stops, says which step and lists the commands still to run. Pass `--scaffold-only` to create the files and print the commands without running them.

Public views render prepared data. Do not query models or lazy-load relationships in them; see the [public HTML safety contract](../frontend/public-html-safety.md).

## Next steps

- [A widget](add-a-widget.md) puts your own component on a page.

Dive deeper (optional): [Creating custom themes](../packages/creating-custom-themes.md), [Choose your frontend](../frontend/choose-your-frontend.md).
