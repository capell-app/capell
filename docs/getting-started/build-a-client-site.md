# Build a client site

This guide takes a new Laravel project to a branded Capell site with a custom page type, ready to deploy.

## Before you start

You need PHP 8.4+, Composer, Node 20+ and SQLite. [Install Capell](install.md#requirements) lists the full requirements.

## 1. Create the project

```bash
composer create-project laravel/laravel my-studio
cd my-studio
```

Set `APP_URL=http://localhost:8000`, `DB_CONNECTION=sqlite` and `QUEUE_CONNECTION=sync` in `.env`, then install Capell:

```bash
composer require capell-app/capell
php artisan capell:install --preset=agency
php artisan serve
```

`--preset=agency` picks the Agency, multi-site type: Admin, Frontend, the default theme, sample content, and its free recommended extensions, which include Layout Builder and Form Builder. The install asks for the site name and your email, creates your account and builds the frontend. It ends with the site link and a one-time sign-in link for Admin at `http://localhost:8000/admin`. Keep port 8000 free, because the site is bound to `APP_URL`. To sign in again later, print a new link with `php artisan capell:admin-login-link you@example.com`.

After you change theme templates, run `npm run build` to rebuild the stylesheet. `composer run dev` starts the server and the Vite watcher together.

## 2. Set the name and colours

In Admin, open **Sites** and change the site name.

Colours belong to the theme. Create an application theme, as [Your theme](your-theme.md#write-your-own-theme) shows:

```bash
php artisan capell:make:theme studio --local
```

The command creates the package in `packages/studio-theme`, installs it, makes it the live theme for the default site and builds its assets. Change the colours in `packages/studio-theme/resources/css/theme.css`, then run `php artisan capell:frontend-after-install --apply` to build the stylesheet again.

## 3. Add a page type

Follow [Build your first page type](build-your-first-page-type.md). It adds a **Service** page type with a **Price** field and creates a **Brand Sprint** page that uses it, then links to the complete custom-field workflow.

## 4. Edit and check the public page

1. In Admin, open **Pages**, edit **Brand Sprint** and save it. Leave the read-only sample pages alone.
2. Open its address in a private browser window, or request it with no session:

```bash
curl -s http://localhost:8000/brand-sprint
```

The anonymous response is the proof. Admin showing the change only proves the save.

## 5. Accept enquiries

The default mail driver is `log`, so messages appear in `storage/logs/laravel.log`. Configure a real mail transport before launch. For an enquiry form with spam filtering and a submissions inbox, use Form Builder. The `agency` site type adds it with its other recommended extensions. If `composer show capell-app/form-builder` finds nothing, install it:

```bash
composer require capell-app/form-builder
php artisan capell:extension-install capell-app/form-builder
```

## 6. Deploy

Follow [Go live](go-live.md), then [Deploy recipes](../operations/deploy-recipes.md) for the routine order on your host.

## Related guides

- [Build your first page type](build-your-first-page-type.md)
- [Going live](../operations/going-live.md)
- [Coming from another CMS](coming-from-another-cms.md)
