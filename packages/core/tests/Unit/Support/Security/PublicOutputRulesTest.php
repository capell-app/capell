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
        'controls.blade.php' => '<button wire:click="save">Save</button>',
        'ids.blade.php' => '<article data-id="{{ $page->getKey() }}"></article>',
        'queries.blade.php' => '@foreach (App\Models\Post::query()->get() as $post) @endforeach',
        'debug.blade.php' => '<pre>{{ var_export($page, true) }}</pre>',
    ]));

    expect($violations['editing-controls'])->toBe(['resources/views/controls.blade.php contains wire:'])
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
