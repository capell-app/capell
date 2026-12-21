<?php

declare(strict_types=1);

use Capell\Core\Support\Security\CspHashSource;
use Capell\Frontend\Support\Html\HtmlMinifier;

it('minifies html while preserving explicit attributes and tags', function (): void {
    $html = <<<'HTML'
        <section class="b a" data-value="keep me">
            <p title="Hello world"> Hello world </p>
        </section>
        HTML;

    $minified = (new HtmlMinifier)->minify($html);

    expect($minified)
        ->toContain('<section class="b a" data-value="keep me">')
        ->toContain('<p title="Hello world"> Hello world </p>')
        ->not->toContain("\n");
});

it('returns an empty string for empty html', function (): void {
    expect((new HtmlMinifier)->minify(''))->toBe('');
});

it('preserves absolute http and https urls', function (): void {
    $html = '<a href="http://customer-site.test/en">Home</a><script type="module">import("https://cdn.example.test/app.js")</script>';

    $minified = (new HtmlMinifier)->minify($html);

    expect($minified)
        ->toContain('href="http://customer-site.test/en"')
        ->toContain('import("https://cdn.example.test/app.js")');
});

it('preserves sibling code elements without detaching their parent', function (): void {
    $html = '<p><code>capell:install</code>, <code>capell:upgrade</code> and <code>capell:doctor</code></p>';

    $minified = (new HtmlMinifier)->minify($html);

    expect($minified)
        ->toContain('<code>capell:install</code>')
        ->toContain('<code>capell:upgrade</code>')
        ->toContain('<code>capell:doctor</code>');
});

it('restores alpine attributes whose value also occurs inside the attribute name', function (): void {
    $html = '<div x-data="x" @click="open" :class="class">Toggle</div>';

    $minified = (new HtmlMinifier)->minify($html);

    expect($minified)
        ->toContain('x-data="x"')
        ->toContain('@click="open"')
        ->toContain(':class="class"')
        ->not->toContain('CAPELL_HTML_MINIFIER_ATTRIBUTE_');
});

it('preserves alpine expression line breaks inside attributes', function (): void {
    $html = <<<'HTML'
        <section
            x-data="{
                matchesQuery(search) {
                    const term = this.query.trim().toLowerCase()

                    return term === '' || search.includes(term)
                },
            }"
            x-on:click="
                active = 'Package'
                scheduleSearchLog()
            "
        ></section>
        HTML;

    $minified = (new HtmlMinifier)->minify($html);

    expect($minified)
        ->toMatch("/const term = this\.query\.trim\(\)\.toLowerCase\(\)\\s*\\R\\s*return term === '' \|\| search\.includes\(term\)/")
        ->toMatch("/active = 'Package'\\s*\\R\\s*scheduleSearchLog\(\)/")
        ->not->toContain('const term = this.query.trim().toLowerCase() return')
        ->not->toContain("active = 'Package' scheduleSearchLog()");
});

it('keeps inline script and style bodies byte for byte, so their CSP hashes still match', function (): void {
    // The activity beacon source ends with a newline; trimming it broke its hash on capell.app.
    $script = "// counter\n(() => {\n    const endpoint = '/_capell/activity'\n})()\n";
    $module = '  import("/a.js")  ';
    $jsonLd = "\n  {\"@context\": \"https://schema.org\",  \"@type\": \"Organization\"}\n";
    $style = "\n  .hero { display: grid; }\n";
    $html = '<html><head><style data-critical-css>' . $style . '</style><script type="application/ld+json">' . $jsonLd . '</script></head>'
        . '<body><p> Hi </p><script>' . $script . '</script><script type="module">' . $module . '</script></body></html>';

    $minified = (new HtmlMinifier)->minify($html);

    preg_match_all('/<script\\b[^>]*>(.*?)<\/script>/s', $minified, $scripts);
    preg_match_all('/<style\\b[^>]*>(.*?)<\/style>/s', $minified, $styles);

    expect($scripts[1])->toBe([$jsonLd, $script, $module])
        ->and($styles[1])->toBe([$style])
        ->and(array_map(CspHashSource::forContent(...), $scripts[1]))->toBe(array_map(CspHashSource::forContent(...), [$jsonLd, $script, $module]))
        ->and(CspHashSource::forContent($styles[1][0]))->toBe(CspHashSource::forContent($style));
});

it('keeps preformatted text as written', function (): void {
    $html = "<main><pre>  line one\n    indented\n</pre></main>";

    expect((new HtmlMinifier)->minify($html))->toContain("<pre>  line one\n    indented\n</pre>");
});

it('serves the page unminified when a protecting regex fails, rather than blank', function (string $html): void {
    $limit = ini_get('pcre.backtrack_limit');
    ini_set('pcre.backtrack_limit', '1');

    try {
        $minified = (new HtmlMinifier)->minify($html);
    } finally {
        ini_set('pcre.backtrack_limit', (string) $limit);
    }

    expect($minified)->toBe($html);
})->with([
    'script body' => ['<div>  <script>  const a = 1  </script>  </div>'],
    'alpine attribute' => ['<div x-data="{ open: false }">  <p> Hi </p>  </div>'],
]);

it('keeps the closing body and html tags when their opening tags are written over several lines', function (string $html, string $body): void {
    expect((new HtmlMinifier)->minify($html))
        ->toContain($body)
        ->toEndWith('</body></html>');
})->with([
    'attributes on new lines' => ["<!DOCTYPE html>\n<html\n    lang=\"en\"\n>\n<head></head>\n<body\n    class=\"page\"\n>\n<p>Hi</p>\n</body>\n</html>\n", '<body class="page">'],
    'attributes after a tab' => ["<!DOCTYPE html>\n<html\tlang=\"en\">\n<head></head>\n<body\tclass=\"page\">\n<p>Hi</p>\n</body>\n</html>\n", '<body class="page">'],
]);
