<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;

function recordingFragmentCache(): object
{
    $cache = new class
    {
        /** @var list<array{string, int, list<string>}> */
        public array $calls = [];

        /** @param list<string> $surrogateKeys */
        public function remember(string $key, callable $callback, int $ttl, array $surrogateKeys): string
        {
            $this->calls[] = [$key, $ttl, $surrogateKeys];

            return (string) $callback();
        }
    };
    app()->instance('capell-frontend.fragment-cache', $cache);

    return $cache;
}

it('uses defaults and keeps nested fragments apart', function (): void {
    $cache = recordingFragmentCache();

    $html = Blade::render(
        <<<'BLADE'
        @cache('outer', 60, ['page-1'])
            <section>Outer @cache('inner')<b>Inner</b>@endcache</section>
        @endcache
        BLADE,
    );

    expect(trim($html))->toBe('<section>Outer <b>Inner</b></section>')
        ->and($cache->calls)->toEqualCanonicalizing([
            ['outer', 60, ['page-1']],
            ['inner', 3600, []],
        ]);
});

it('renders array arguments and preserves variables from the Blade scope', function (): void {
    $cache = recordingFragmentCache();

    $html = Blade::render(
        <<<'BLADE'
        @cache('article-card', 120, ['page-123', 'site-456'])
            <article>{{ $title }}</article>
        @endcache
        BLADE,
        ['title' => 'Preserved title'],
    );

    expect($html)->toContain('<article>Preserved title</article>')
        ->and($cache->calls)->toBe([
            ['article-card', 120, ['page-123', 'site-456']],
        ]);
});
