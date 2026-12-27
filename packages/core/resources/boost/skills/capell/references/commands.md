# Capell Artisan Commands Reference

## Contents

- [Core Commands (`capell:*`)](#core-commands-capell)
- [Admin Commands (`capell:admin-*`)](#admin-commands-capelladmin-)
- [Frontend Commands (`capell:frontend-*`)](#frontend-commands-capellfrontend-)
- [Add-on Package Commands](#add-on-package-commands)
- [Common Development Workflows](#common-development-workflows)
- [Standard Laravel Commands (frequently used with Capell)](#standard-laravel-commands-frequently-used-with-capell)

## Core Commands (`capell:*`)

| Command                         | Description                                                      |
| ------------------------------- | ---------------------------------------------------------------- |
| `capell:install`                | Full Capell installation wizard                                  |
| `capell:upgrade`                | Upgrade Capell to latest version                                 |
| `capell:static-site`            | Pre-generate static HTML cache for pages (capell-app/html-cache) |
| `capell:doctor`                 | Check install health                                             |
| `capell:site-spec-import`       | Build a site from a deterministic SiteSpec JSON file             |
| `capell:site-spec-export`       | Write a site out as a SiteSpec JSON file that diffs cleanly      |
| `capell:cache-components`       | Cache component definitions                                      |
| `capell:clear-components-cache` | Clear cached component definitions                               |
| `capell:publish-components`     | Publish Blade components to app                                  |
| `capell:publish-migrations`     | Publish migration files to app                                   |

## Admin Commands (`capell:admin-*`)

| Command                                  | Description                                                                        |
| ---------------------------------------- | ---------------------------------------------------------------------------------- |
| `capell:admin-install`                   | Install admin panel (runs migrations, publishes assets)                            |
| `capell:admin-setup`                     | Interactive setup wizard for admin                                                 |
| `capell:admin-clear-cache`               | Flush Capell core, view-finder, local theme definition and registered admin caches |
| `capell:admin-cache-configurators`       | Cache all registered admin configurators                                           |
| `capell:admin-clear-configurators-cache` | Clear cached admin configurators                                                   |
| `capell:admin-cache-widgets`             | Cache all discoverable Filament widgets                                            |
| `capell:admin-clear-widgets-cache`       | Clear the cached Filament widgets                                                  |
| `capell:admin-publish-resources`         | Publish Filament resources to app                                                  |

Scaffold a schema class with the core command `capell:make:schema {name}`; it writes to `App\Schemas`.

## Frontend Commands (`capell:frontend-*`)

| Command                           | Description                                  |
| --------------------------------- | -------------------------------------------- |
| `capell:frontend-install`         | Install frontend package                     |
| `capell:frontend-after-install`   | Post-install hook (called by install)        |
| `capell:frontend-tailwind-assets` | Regenerate aggregated TailwindCSS asset file |
| `capell:frontend-upgrade`         | Upgrade frontend package                     |

## Add-on Package Commands

### Starter Sites Package

| Command             | Description                                     |
| ------------------- | ----------------------------------------------- |
| `capell:demo`       | Seed example site content, media, and languages |
| `capell:admin-demo` | Seed admin-facing example site data             |

### Address Package

| Command                  | Description                                 |
| ------------------------ | ------------------------------------------- |
| `capell:address-install` | Install address package (migrations, seeds) |
| `capell:address-demo`    | Seed address example data                   |

### SEO Suite Package

| Command                         | Description                 |
| ------------------------------- | --------------------------- |
| `capell:seo-suite-install`      | Install SEO Suite package   |
| `capell:seo-suite-setup`        | Generate sitemap setup data |
| `capell:admin-test-openai`      | Test OpenAI connectivity    |
| `capell:admin-monitor-ai-usage` | Display AI usage statistics |
| `capell:admin-clear-ai-cache`   | Clear AI response cache     |

### Blog Package

| Command                    | Description                                  |
| -------------------------- | -------------------------------------------- |
| `capell:blog-install`      | Install blog package                         |
| `capell:blog-setup`        | Configure blog (create blueprints, settings) |
| `capell:blog-create-pages` | Create default Blog and Archive pages        |
| `capell:blog-demo`         | Seed demo blog articles                      |
| `capell:hero-demo`         | Seed demo hero content on blog sites         |

### Layout Builder Package

| Command             | Description                                |
| ------------------- | ------------------------------------------ |
| `capell:hero-setup` | Add the Hero widget and home page defaults |

## Common Development Workflows

### Import a SiteSpec JSON file:

```bash
php artisan capell:site-spec-import storage/app/site-spec.json --overwrite-shared
```

The import validates the complete contract before writing. Requested extensions
must already be installed, navigation requires a tagged package applier, and
remote media is restricted to the declared public HTTPS origin. Re-importing the
same canonical spec returns the existing site.

### After changing schema/type files:

```bash
php artisan capell:admin-clear-cache
```

### After modifying content that affects frontend cache:

```bash
php artisan capell:admin-clear-cache
```

### After modifying CSS/Tailwind sources:

```bash
php artisan capell:frontend-tailwind-assets
npm run build  # or dev
```

### Full fresh install:

```bash
php artisan migrate:fresh --seed
php artisan capell:install
php artisan capell:admin-install
php artisan capell:frontend-install
php artisan capell:install --demo  # optional
```

### Fresh demo install verification:

Use the single installer entry point for a full fresh demo setup:

```bash
php artisan capell:install --force --demo
```

`--force` deletes all tables and data, then installs, without asking. It is refused
when `APP_ENV` is `production`. Without it, an interactive run on an installed site
asks before deleting anything, and an unattended run stops without changing anything.

For prompt-free setup, pass the options that answer required prompts:

```bash
php artisan capell:install --force --demo \
  --url=http://127.0.0.1:8000 \
  --packages=all \
  --theme=default \
  --admin-email=admin@example.com
php artisan capell:user admin@example.com
```

`capell:install` takes nine options: `--site-type`, `--packages`, `--theme`, `--site-name`,
`--url`, `--admin-email`, `--demo`, `--force` and `--plan`.

| Prompt / decision          | Option to supply                                                                  |
| -------------------------- | --------------------------------------------------------------------------------- |
| Delete an existing install | `--force`                                                                         |
| Install demo data?         | `--demo` adds sample content: one site in the application language                |
| Site URL                   | `--url=<url>`; `APP_URL` is updated when it differs                               |
| Package selection          | `--packages=all` or `--packages=vendor/package,...`                               |
| Theme selection            | `--theme=<theme-key>`; use `default` for the built-in starter theme               |
| First admin user           | `--admin-email=<email>`: new accounts get a generated password and a sign-in link |

`capell:install` always seeds core setup data, including the default site,
languages, types, theme, and pages. It clears caches, removes Laravel's welcome
route when a frontend is installed, and generates sitemaps when the sitemap package
is installed. `--demo` preselects available packages whose `capell.json` declares
`"demo": true` and runs selected package demo commands after setup data has been
seeded.

Follow-up commands for what used to be install options:

- Application seeders: `php artisan db:seed --force` after the install.
- Site spec: `php artisan capell:site-spec-import <path> --overwrite-shared` after the install.
- Developer tooling: `composer require --dev laravel/boost capell-app/agent-bridge`, then `php artisan boost:install`.

### Pre-generate all pages for production:

```bash
php artisan capell:static-site
php artisan capell:xml-sitemap
```

## Standard Laravel Commands (frequently used with Capell)

```bash
# Migrations
php artisan migrate
php artisan migrate:fresh --seed
php artisan make:migration create_my_table

# Caching (Laravel)
php artisan cache:clear
php artisan config:clear
php artisan route:clear
php artisan view:clear
php artisan optimize:clear  # clears all

# Queue (for async cache generation)
php -d memory_limit=640M artisan queue:work --memory=512
php artisan queue:restart

# Tinker (inspect models)
php artisan tinker
```
