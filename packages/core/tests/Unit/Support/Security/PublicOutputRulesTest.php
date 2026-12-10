<?php

declare(strict_types=1);

use Capell\Core\Support\Security\PublicOutputRules;
use Illuminate\Support\Facades\File;

function publicOutputRulesPackage(array $views): string
{
    $root = sys_get_temp_dir() . '/capell-public-output-rules-' . bin2hex(random_bytes(6));

    foreach ($views as $path => $contents) {
        File::ensureDirectoryExists(dirname($root . '/resources/views/' . $path));
        File::put($root . '/resources/views/' . $path, $contents);
    }

    return $root;
}

/** @return array<string, list<string>> */
function publicOutputRuleViolations(string $root): array
{
    $byRule = [];

    foreach (new PublicOutputRules()->check($root) as $rule) {
        $byRule[$rule['id']] = $rule['violations'];
    }

    File::deleteDirectory($root);

    return $byRule;
}

it('reports each rule against the public view that breaks it', function (): void {
    $violations = publicOutputRuleViolations(publicOutputRulesPackage([
        'controls.blade.php' => '<h1 data-capell-editable="title">{{ $title }}</h1>',
        'ids.blade.php' => '<article data-id="{{ $page->getKey() }}"></article>',
        'queries.blade.php' => '@foreach (App\Models\Post::query()->get() as $post) @endforeach',
        'debug.blade.php' => '<pre>{{ var_export($page, true) }}</pre>',
    ]));

    expect($violations['editing-controls'])->toBe(['resources/views/controls.blade.php contains data-capell-editable'])
        ->and($violations['record-details'])->toBe(['resources/views/ids.blade.php prints a record key: {{ $page->getKey() }}'])
        ->and($violations['queries'])->toBe(['resources/views/queries.blade.php contains ::query('])
        ->and($violations['diagnostics'])->toBe(['resources/views/debug.blade.php calls var_export']);
});

it('passes public render data, Blade comments, admin views and look-alike names', function (): void {
    $violations = publicOutputRuleViolations(publicOutputRulesPackage([
        'page.blade.php' => "{{-- {{ \$page->id }} is not printed --}}\n<h1>{{ \$title }}</h1>\n{{ \$items->add(\$item)->count() }}\n<a id=\"{{ \$anchorId }}\">x</a>",
        'filament/form.blade.php' => '<div wire:model="data.id">{{ $record->id }}</div>',
    ]));

    expect(array_merge(...array_values($violations)))->toBe([]);
});

it('passes the Livewire, helper and publishable-key patterns first-party themes use', function (): void {
    // Copies of what Foundation and Switchboard ship: Livewire navigation and islands, public form
    // components, collection helpers, a publishable maps key and the word cache in prose.
    $violations = publicOutputRuleViolations(publicOutputRulesPackage([
        'components/dropdown/index.blade.php' => '<a href="{{ $url }}" wire:navigate>{{ $label }}</a>',
        'components/widget/asset/carousel.blade.php' => '<div wire:ignore x-data="carousel">{{ $slot }}</div>',
        'components/layout/widget.blade.php' => '@livewire($component, $parameters, key($key))',
        'forms/embed.blade.php' => "@livewire('public-form', ['form' => \$formKey])",
        'components/contact-path.blade.php' => '<livewire:public-form :form="$formKey" />',
        'components/list.blade.php' => '@foreach (Arr::where($items, fn ($item) => $item->visible) as $item) {{ $item->title }} @endforeach',
        'components/map.blade.php' => '<div data-key="{{ $maps_api_key }}"></div>',
        'components/note.blade.php' => '<p>Cache (and the page cache) are cleared on publish.</p>',
    ]));

    expect(array_merge(...array_values($violations)))->toBe([]);
});

it('still reports a model query, the cache helper and a secret name', function (): void {
    $violations = publicOutputRuleViolations(publicOutputRulesPackage([
        'posts.blade.php' => '@foreach (\\App\\Models\\Post::where(\'published\', true)->get() as $post) @endforeach',
        'cached.blade.php' => "{{ cache('menu') }}",
        'secret.blade.php' => '<meta name="key" content="{{ $settings->api_key }}">',
    ]));

    expect($violations['queries'])->toBe([
        'resources/views/cached.blade.php contains cache()',
        'resources/views/posts.blade.php contains ::where(',
    ])->and($violations['record-details'])->toBe(['resources/views/secret.blade.php contains api_key']);
});
