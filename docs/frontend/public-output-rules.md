# Public output rules

Public pages are cached and served unchanged to every visitor, so a theme or widget view must print only what any visitor may see. Four rules keep editing controls and private data out of that HTML. `capell:theme:doctor` checks all four, and a theme made with `capell:make:theme` checks them in its own `ThemeContractTest` through `ExtensionTestHarness::assertPublicOutputRules()`.

The checks read the Blade source of every view under `resources/views`, except views in admin directories (`filament`, `admin`, `editor`, `frontend-authoring`, `screenshots`, `mail`). Blade comments are ignored.

## 1. No editing controls in public views

Editing controls reach the page after it loads, from the signed-in admin's own request. If a cached page carries them, every visitor gets the editor markup.

```blade
{{-- Wrong --}}
<h1 data-capell-editable="title">{{ $title }}</h1>

{{-- Right --}}
<h1>{{ $title }}</h1>
```

The check fails on the frontend authoring markers (`data-capell-authoring`, `data-capell-editable`, `data-capell-editor`, `data-field-path`, `data-model-id`, `data-permission` and the authoring components) and on Filament components. Livewire is allowed: `wire:navigate`, `wire:ignore` and a public component such as a contact form are ordinary public output.

## 2. No record IDs, permissions, secrets or signed admin URLs

Record keys, permission checks and signed URLs tell a visitor how the admin is built, and a cached page shares one visitor's answer with the next.

```blade
{{-- Wrong --}}
<article data-page="{{ $page->id }}">

{{-- Right --}}
<article class="page page--{{ $pageType }}">
```

The check fails on an echoed `->id`, `->uuid` or `->getKey()`, on `@can` and `->can(`, on signed routes and Filament routes, and on secret names such as `api_key` (a longer name such as `maps_api_key` is allowed).

## 3. No database queries, lazy loads or cache calls

Views receive the data they print. A query in a view runs on every render, hides an N+1 and can read records the visitor should not see.

```blade
{{-- Wrong --}}
@foreach (App\Models\Post::query()->latest()->take(3)->get() as $post)

{{-- Right: the widget or view component passes $posts in --}}
@foreach ($posts as $post)
```

The check fails on a static `query`, `where`, `find` or `all` call on a model class, `DB::`, `->load(`, `loadMissing(`, `Cache::` and the `cache()` helper. Helper classes such as `Arr` and `Collection` are allowed.

## 4. No diagnostics or debug output

Debug output in a cached page stays there for every visitor until the cache clears.

```blade
{{-- Wrong --}}
<pre>{{ var_export($page->toArray(), true) }}</pre>

{{-- Right: use Debugbar or a test --}}
```

The check fails on the `@dump` and `@dd` directives and on calls to `dump`, `dd`, `var_dump`, `print_r`, `var_export`, `debug_backtrace` and `phpinfo`.

## Run the checks

```bash
php artisan capell:theme:doctor <theme> --path=packages/<theme>
vendor/bin/pest
```

The doctor lists each rule with pass or fail and exits non-zero on a failure. For a widget package, call `ExtensionTestHarness::forPath(dirname(__DIR__, 2))->assertPublicOutputRules()` in a test under `tests/Feature`.

The full policy, including render hooks and the admin beacon, is in [Public HTML safety](public-html-safety.md).
