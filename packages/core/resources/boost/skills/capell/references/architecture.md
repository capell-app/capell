# Capell Architecture Reference

## Contents

- [Core Database Schema](#core-database-schema)
- [Core Models](#core-models)
- [Service Providers](#service-providers)
- [Key Interfaces & Contracts](#key-interfaces--contracts)
- [Middleware Chain (Frontend Requests)](#middleware-chain-frontend-requests)
- [Event System](#event-system)
- [Filament Resources (Admin Panel)](#filament-resources-admin-panel)
- [Dependencies (Key Packages)](#dependencies-key-packages)

## Core Database Schema

An install can give Capell's tables a prefix or another name. Read a table's name from the model (`$page->getTable()`) or from `TableName::resolve('pages')` instead of writing it out in a query. `media`, `stored_events` and `activity_log` are made by other packages and keep the names those packages give them: read those from their models, never from `TableName::resolve()`.

### Primary Tables

| Table               | Purpose                                           | Key Columns                                                                                                          |
| ------------------- | ------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------- |
| `pages`             | Page tree (nested set)                            | `name`, `site_id`, `blueprint_id`, `layout_id`, `parent_id`, `_lft`, `_rgt`, `visible_from`, `visible_until`, `meta` |
| `sites`             | Sites                                             | `name`, `theme_id`, `language_id`, `blueprint_id`, `default`, `status`, `meta`                                       |
| `site_domains`      | Address of a site in each language                | `site_id`, `language_id`, `scheme`, `domain`, `port`, `path`, `default`                                              |
| `languages`         | Languages                                         | `name`, `code`, `locale`, `default`, `fallback_language_id`                                                          |
| `translations`      | Words of a page, site or other record by language | `translatable_type`, `translatable_id`, `language_id`, `title`, `content`, `meta`                                    |
| `page_urls`         | Address of a page in each language, and redirects | `pageable_type`, `pageable_id`, `site_id`, `language_id`, `url`, `type`, `target_url`, `status_code`                 |
| `blueprints`        | Types of pages, sites, themes and package records | `name`, `type`, `key`, `group`, `component`, `view_file`, `meta`, `admin`                                            |
| `layouts`           | Page layouts                                      | `name`, `key`, `theme_id`, `site_id`, `containers`                                                                   |
| `themes`            | Themes                                            | `name`, `key`, `active_key`, `custom_css`, `meta`                                                                    |
| `media`             | Spatie media library                              | `model_type`, `model_id`, `collection_name`, `file_name`, `disk`                                                     |
| `asset_attachments` | Records attached to another record, in order      | `related_type`, `related_id`, `asset_type`, `asset_id`, `order`                                                      |
| `capell_extensions` | Installed extensions                              | `composer_name`, `version`, `status`, `enabled_at`                                                                   |
| `page_revisions`    | Page History                                      | `page_uuid`, `version`, `actor_id`, `summary`, `is_rollback`                                                         |
| `stored_events`     | Saved versions behind Page History                | `aggregate_uuid`, `aggregate_version`, `event_class`, `event_properties`                                             |
| `activity_log`      | Spatie activity log                               | `subject_type`, `subject_id`, `event`, `causer_type`, `causer_id`                                                    |

`blueprints` is the registry table for reusable page, site, theme, section, widget, and content-block behaviour. Code and documentation use `Blueprint` records and `blueprint` relationships.

### Add-on Package Tables

| Package           | Tables                                                               |
| ----------------- | -------------------------------------------------------------------- |
| Blog              | `articles`                                                           |
| Events            | `events`, `event_occurrences`, `event_venues`, `event_registrations` |
| HTML Cache        | `cached_model_urls`, `stale_cached_urls`                             |
| Layout Builder    | `widgets`, `widget_widgets`, `widget_assets`, `sections`             |
| Navigation        | `navigations`                                                        |
| Publishing Studio | `workspaces`, `workspace_approvals`, `versions`, `preview_links`     |

## Core Models

### Page

- Uses `aimeos/laravel-nestedset` for the page tree
- Belongs to `Site`, `Layout` and `Blueprint`
- Keeps its words in `Translation` records, one for each language
- Keeps its addresses in `PageUrl` records, one for each language
- Is on the site between `visible_from` and `visible_until`

### Site

- Has a default `Language` and a `Theme`
- Has many `Pages`, `Layouts` and `SiteDomains`
- Has the languages it has translations for

### Blueprint (Content Behaviour Registry)

- `BlueprintSubjectEnum` names Core's types: page, site and theme. Packages register more, such as sections and widgets.
- `PageTypeEnum` names the special page types: home, error, maintenance and system.
- Each blueprint defines editor schema, rendering, cache, listing, sitemap, and permission behaviour

## Service Providers

- **`CapellServiceProvider`** (Core): models, migrations, morph map, settings, extension registries, scheduled work and Core commands
- **`AdminServiceProvider`** (Admin): Filament resources, pages and widgets, policies, admin events and settings screens
- **`FrontendServiceProvider`** (Frontend): public routes and middleware, rendering, render hooks, Tailwind assets and cache invalidation
- **`MarketplaceServiceProvider`** (Marketplace): extension browsing, installs, updates and licences

Register your own page types, hooks and settings from a service provider in your application or package. `extending.md` shows each extension point.

## Key Interfaces & Contracts

- `Capell\Admin\Filament\Contracts\HasSchema`: a settings schema implements `make(Schema $schema): array`
- `Capell\Core\Contracts\EventSubscriber`: `handle(string $event, object $context): void`, see [Event System](#event-system)
- `Capell\Core\Contracts\BladeComponentResolverInterface`: aliases and namespaces of Blade class components

## Middleware Chain (Frontend Requests)

`FrontendRouteMiddlewareRegistry` holds the chain. The parts that matter most, in order:

1. `frontend.language_detect`: sends a first-time visitor to the language of their browser, when that is turned on
2. `web`: session, cookies and CSRF
3. `frontend.maintenance`: serves the maintenance page
4. `workspace.context`: does nothing until Publishing Studio replaces it for previews
5. `frontend.resolve`: finds the site, language and page of the address
6. `frontend.anonymous_cacheable_render`: renders a page that may be cached as an anonymous visitor would see it

With HTML Cache installed, `frontend.cache` answers from a stored page right after `web`, and `frontend.model_events` runs last to record which records a page used.

Frontend authoring must not add markers to this rendered HTML. If `capell-app/frontend-authoring` is installed, the page loads normally first; then the beacon may decorate matching selectors for admins only.

## Event System

### AdminEventRegistry

Runs a handler when a Livewire event reaches an admin page or component. Packages register a handler class with `app(AdminEventRegistry::class)->register($className, $event, $handlerClass)`; the handler implements `AdminEventHandlerInterface`.

### EventSubscriber Interface

Packages implement this to hear that a page was published, scheduled, unpublished, archived or rolled back, or that a package was installed or uninstalled: `ListenerEnum` names these events. Subscribe with `CapellCore::subscriberManager()->subscribe(...)`. For records being created, updated or deleted, use an Eloquent observer.

## Filament Resources (Admin Panel)

Resources in `vendor/capell-app/admin/src/Filament/Resources/`:

- `PageResource`: pages, with fields from their blueprint
- `PageUrlResource` and `RedirectResource`: page addresses and redirects
- `SiteResource` and `LanguageResource`: sites and languages
- `BlueprintResource`: types of pages, sites and themes
- `LayoutResource` and `ThemeResource`: layouts and themes
- `BlockTemplateResource`: saved arrangements of content blocks
- `MediaResource`: media library
- `UserResource` and `RoleResource`: people and roles
- `ActivityResource` and `InboundWebhookEventResource`: activity log and received webhooks

Menus come with `capell-app/navigation`.

## Dependencies (Key Packages)

| Package                         | Use                 |
| ------------------------------- | ------------------- |
| `filament/filament`             | Admin UI framework  |
| `bezhansalleh/filament-shield`  | Admin permissions   |
| `livewire/livewire`             | Frontend components |
| `lorisleiva/laravel-actions`    | Action classes      |
| `aimeos/laravel-nestedset`      | Page tree           |
| `spatie/laravel-activitylog`    | Activity log        |
| `spatie/laravel-data`           | Data objects        |
| `spatie/laravel-event-sourcing` | Page History        |
| `spatie/laravel-medialibrary`   | Media               |
| `spatie/laravel-permission`     | Roles, by site      |
| `spatie/laravel-settings`       | Typed settings      |
