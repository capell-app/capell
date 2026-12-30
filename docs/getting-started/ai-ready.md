# AI tooling (optional)

Nothing on this page is needed to install, build or run a Capell site.

The free Capell CMS packages give optional AI packages structured CMS context, permission checks and a public-rendering boundary before you add a provider.

AI features work best when they have trustworthy context: page records, URLs, language state, media metadata, package boundaries, workflow state, permissions, queues, cache dependencies, and a clear public output contract. Capell gives Laravel teams that foundation before an AI provider is added.

## Skills for your coding assistant

Capell ships agent skills with its packages, so an AI coding assistant working in your application knows how Capell is put together. Each skill loads when your task matches its description.

### Install the skills

They install through [Laravel Boost](https://laravel.com/docs/boost). Add Boost and Capell Agent Bridge as development dependencies, then run Boost:

```bash
composer require --dev laravel/boost capell-app/agent-bridge
php artisan boost:install
```

Boost lists the installed Capell packages in `boost.json` and copies each package's skills into your application's agent directory. Run `php artisan boost:update` after a package upgrade to refresh them.

### Choose a skill

| I need to...                                                                  | Skill                                     |
| ----------------------------------------------------------------------------- | ----------------------------------------- |
| Understand Capell's models, rendering and extension points                    | `capell`                                  |
| Import a SiteSpec, install a demo or manage Marketplace extensions            | `capell`                                  |
| Convert a Laravel or Blade site into CMS content, or debug seeded content     | `capell-cms-development`                  |
| Build a Capell package or extension, its manifest and its Marketplace listing | `capell-extension-development`            |
| Build a theme, its presets and assets, and prove it on real public routes     | `capell-theme-development`                |
| Test admin page previews, Peek snapshots and signed preview safety            | `capell-admin-preview-qa`                 |
| Work with a specific package, such as Layout Builder, Blog or SEO Suite       | The skill that installs with that package |

Package skills are named after their package, for example `layout-builder` or `capell-seo-suite-development`. They are installed only when the package is.

## What Core Provides

Core does not need to become an AI package to be useful for AI. It gives AI-capable packages the stable CMS context they need:

- structured sites, pages, URLs, translations, layouts, settings, and media relationships;
- multi-site and multi-language primitives;
- queue-ready publishing and cache invalidation;
- package discovery, manifests, install state, and extension contribution types;
- Filament admin surfaces, permissions, and settings boundaries;
- public frontend safety rules that keep admin and authoring state out of anonymous HTML.

That means an AI feature can ask better questions. It can understand which page is being edited, which language is active, which packages are installed, which public URLs may be affected, and where an editor review should happen.

## Deterministic SiteSpec Handoffs

Core provides one canonical SiteSpec contract for local imports and hosted provisioning. A spec declares the site, theme, language, pages, navigation references, remote media, required extensions, and initial visibility. It does not ask core to infer missing content or call an AI provider.

Import a generated contract locally with:

```bash
php artisan capell:site-spec-import storage/app/site-spec.json --overwrite-shared
```

The importer validates the complete contract before writing, sanitises section HTML, requires requested extensions to be installed, and treats the normalised spec as idempotent. Remote media is accepted only from the declared public HTTPS origin, with redirect, size, aggregate-budget, and image-type controls.

A page may also set typed property values with `properties`, keyed by the property key (or `set.key`). A value is a scalar, or `{"value": ..., "currency": ..., "unit": ...}` for money and measured values:

```json
{
    "name": "Gift card",
    "slug": "gift-card",
    "title": "Gift card",
    "pageType": "product",
    "properties": {
        "sku": "GFT-0001",
        "price": { "value": 25, "currency": "GBP" }
    }
}
```

Each value goes through the same property validator as the admin editor and the agent API, so a value that breaks a property rule (for example a format or a range) fails the import with an error naming the page and property, and no site is created. That includes a page field promoted to a property, such as a name with a length rule. A text value can be at most 5,000 characters. A spec carries one language, so a property that varies by language is stored for that language.

Optional packages own their records. For example, a navigation package registers a typed SiteSpec applier and receives the persisted site plus a page map inside the import transaction. Core therefore exposes a stable seam without importing package-specific models. AI generators remain commercial; deterministic import stays free.

## Signed Project Build Manifests

Project Build Manifest v1 wraps exact SiteSpec bytes with package versions, release identities, install order, target compatibility, routes, artifact digests, and an Ed25519 signature. Core verifies the signature and every artifact before checking the target Capell, PHP, and platform constraints.

Existing-site consumers bind `ProjectBuildPackageInstaller` to their authorised Composer transport. `InstallProjectBuildManifestAction` then skips exact installed releases, delegates missing or mismatched packages in manifest order, verifies the returned release evidence, and applies only the SiteSpec bytes that passed bundle validation. Account authority, entitlements, credentials, and provider-specific delivery remain outside Core.

## What AIOrchestrator Adds

`capell-app/ai-orchestrator` is the free, optional AI layer. It owns the AI dependencies and workflows, so other packages need no provider client of their own.

AIOrchestrator is the right home for:

- provider connectors;
- prompt templates and run orchestration;
- approval-aware execution;
- AI run history and review state;
- optional integrations with packages such as Layout Builder, SEO Suite, media, search, campaigns, and translation workflows.

Core stays lean. Packages opt into AI where the feature needs it.

## AI-Ready Feature Areas

Capell is shaped for practical AI assistance across the CMS:

| Area                  | How Capell helps                                                                     |
| --------------------- | ------------------------------------------------------------------------------------ |
| Content planning      | Page trees and package state give prompts real context.                              |
| Draft page generation | Draft structures and section suggestions, still subject to review.                   |
| SEO and discovery     | Structured page records give SEO and discovery packages permissioned source content. |
| Translation           | Language and translation state anchor locale-specific drafts.                        |
| Editorial review      | Workflow packages turn AI checks into review notes before publish.                   |
| Campaigns             | Generate or review campaign pages, CTAs, UTM context, and goals.                     |
| Diagnostics           | Summarise site health, broken links, package impact, and cache state.                |

## Safety And Governance

AI assistance belongs inside admin and package workflows. Public visitors should not be able to tell that an editor, authoring package, AI run, signed admin URL, model identifier, field path, permission name, or package selector exists.

Keep these rules:

- AI-generated changes should become drafts, suggestions, review notes, or explicitly approved writes.
- Public Blade views should receive hydrated render data and must not query for AI context.
- Cached HTML must stay safe for anonymous users, signed-in non-admin users, admins, crawlers, and static exports.
- Packages should expose AI-capable Actions or extension points without forcing AI dependencies into unrelated packages.
- Provider configuration and prompt execution should be centralised in AIOrchestrator or a purpose-built integration package.

## Developer Path

Start with the CMS foundation:

1. Read [How Capell works](how-capell-works.md) for the page, URL, translation, and layout model.
2. Read [Blueprints](types.md) for how page, widget, layout, and package behaviour is shaped.
3. Read [Package product groups](../packages/product-groups.md) to see where AIOrchestrator fits.
4. Read [Extension point API reference](../packages/extension-point-api-reference.md) before exposing package capabilities.
5. Install the [Capell skills](#skills-for-your-coding-assistant) and use the core Boost skill's SiteSpec reference when generating or applying deterministic site contracts.
6. Keep the [public HTML safety contract](../frontend/public-html-safety.md) close when touching public rendering, cache, themes, authoring, or AI-assisted output.

The practical rule is simple: let Capell core describe the site, let AIOrchestrator coordinate AI work, and keep public output boring.

## Related guides

- [How Capell works](how-capell-works.md) for the model an agent describes.
- [Extension point API reference](../packages/extension-point-api-reference.md) before exposing package capabilities.
