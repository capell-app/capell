<?php

declare(strict_types=1);

use Capell\Core\Support\Content\PageHeading;

/** @param array<string, mixed> $meta */
function headingWords(string $title, array $meta = []): object
{
    return (object) ['title' => $title, 'meta' => $meta];
}

function shownHeading(PageHeading $heading, ?string $words = null, array $variables = []): string
{
    return e(PageHeading::show($heading, $words ?? $heading->words, $variables));
}

it('keeps the formatting a heading may have', function (string $html): void {
    expect(PageHeading::clean($html))->toBe($html);
})->with([
    'emphasis' => 'A <em>quiet</em> <strong>loud</strong> <b>bold</b> <i>slanted</i> day',
    'line break' => 'First line<br>second line',
    'small marks' => 'H<sub>2</sub>O and x<sup>2</sup>, <small>small</small>, <mark>marked</mark>',
    'the two classes' => 'One <span class="accent">word</span> and <span class="muted">another</span>',
    'nested' => '<strong>Bold and <em>slanted <span class="accent">word</span></em></strong>',
    'umlauts and signs' => 'Größe &amp; Maß &lt;50%',
]);

it('lets nothing through that could run, load, link or restyle', function (string $html, string ...$words): void {
    $clean = (string) PageHeading::clean($html);

    // Every tag that is left is one of the allowed ones, bare, or a span with one of the two classes.
    $rest = preg_replace('#</?(?:em|strong|b|i|br|sub|sup|small|mark|span)>|<span class="(?:accent|muted)">#', '', $clean);

    expect($rest)->not->toContain('<')
        ->and($rest)->not->toContain('>')
        ->and(html_entity_decode(strip_tags($clean)))->toBeIn($words)
        ->and(PageHeading::clean($clean) ?? '')->toBe($clean);
})->with([
    'script' => ['Hi<script>alert(1)</script>', 'Hi'],
    'script in capitals, unclosed' => ['Hi<ScRiPt src=//evil.example>', 'Hi'],
    'script split by a tag' => ['Hi <scr<script></script>ipt>alert(1)</script>', 'Hi ipt>alert(1)'],
    'event attribute' => ['<em onclick="alert(1)" onmouseover=alert(1)>Hi</em>', 'Hi'],
    'event attribute after a slash' => ['<b/onpointerenter=alert(1)>Hi</b>', 'Hi'],
    'event attribute on br' => ['Hi<br onload="alert(1)">there', 'Hithere'],
    'style attribute' => ['<span class="accent" style="position:fixed;inset:0">Hi</span>', 'Hi'],
    'style element' => ['<style>body{display:none}</style>Hi', 'Hi'],
    'other classes' => ['<span class="fixed inset-0 accentx">Hi</span>', 'Hi'],
    'a class on another tag' => ['<em class="accent">Hi</em>', 'Hi'],
    'quote in a class' => ['<span class=\'accent" onclick="alert(1)\'>Hi</span>', 'Hi'],
    'id, name, data and framework attributes' => ['<span id="x" name="y" data-a="b" x-data="{}" x-init="alert(1)" wire:click="go" @click="go">Hi</span>', 'Hi'],
    'link' => ['<a href="javascript:alert(1)">Hi</a>', 'Hi'],
    'safe link' => ['<a href="https://example.org">Hi</a>', 'Hi'],
    'image' => ['Hi<img src=x onerror=alert(1)>', 'Hi'],
    'svg' => ['Hi<svg onload=alert(1)><script>alert(1)</script></svg>', 'Hi'],
    'math' => ['Hi<math><mtext><img src=x onerror=alert(1)></mtext></math>', 'Hi'],
    'iframe, object and form' => ['Hi<iframe srcdoc="<script>1</script>"></iframe><object data=x></object><form action=/x><input></form>', 'Hi'],
    'heading closed early' => ['Hi</h1><h1 onclick=alert(1)>there', 'Hithere'],
    // PHP's HTML parser reads these two differently from version to version; what is left are words either way.
    'comment' => ['Hi<!--><img src=x onerror=alert(1)>-->', 'Hi', 'Hi-->'],
    'an open tag at the end' => ['Hi <em', 'Hi', 'Hi '],
    'processing instruction' => ['Hi<?php echo 1; ?>there', 'Hithere'],
    'unclosed and wrongly nested tags' => ['<em><strong>Hi</em> there', 'Hi there'],
    'escaped markup stays words' => ['&lt;script&gt;alert(1)&lt;/script&gt;', '<script>alert(1)</script>'],
    'noscript' => ['Hi<noscript><p title="</noscript><img src=x onerror=alert(1)>">', 'Hi'],
    'custom element' => ['<x-foo onclick=alert(1)>Hi</x-foo>', 'Hi'],
]);

it('has no formatted heading where no words are left', function (mixed $html): void {
    expect(PageHeading::clean($html))->toBeNull();
})->with(['nothing' => null, 'blank' => '  ', 'only tags' => '<em></em><br>', 'only a script' => '<script>alert(1)</script>', 'a list' => [['<em>Hi</em>']], 'a space that cannot be seen' => '&nbsp;']);

it('shows the title, with its formatting where it has some', function (): void {
    expect(shownHeading(PageHeading::of(headingWords('Fish & <b>Chips</b>'))))->toBe('Fish &amp; &lt;b&gt;Chips&lt;/b&gt;')
        ->and(shownHeading(PageHeading::of(headingWords('Fish and Chips', ['title_html' => 'Fish <em>and</em> Chips']))))->toBe('Fish <em>and</em> Chips')
        ->and(shownHeading(PageHeading::of(headingWords('Fish', ['title_html' => ['no' => 'text']]))))->toBe('Fish');
});

it('lets a hero heading of its own win over the title and its formatting', function (): void {
    $meta = ['title_html' => 'The <em>title</em>', 'hero_title' => 'The <hero>'];

    expect(shownHeading(PageHeading::of(headingWords('The title', $meta))))->toBe('The &lt;hero&gt;')
        ->and(shownHeading(PageHeading::of(headingWords('The title', [...$meta, 'hero_title_html' => 'The <em>hero</em>']))))->toBe('The <em>hero</em>')
        ->and(shownHeading(PageHeading::of(headingWords('The title', ['hero_title' => '', 'hero_title_html' => 'Left <em>over</em>', 'title_html' => 'The <em>title</em>']))))->toBe('The <em>title</em>')
        ->and(shownHeading(PageHeading::ofTitle(headingWords('The title', $meta))))->toBe('The <em>title</em>');
});

it('cleans what is stored each time it is shown', function (): void {
    $stored = headingWords('Hi', ['title_html' => '<em onclick="alert(1)">Hi</em><script>alert(1)</script>']);

    expect(shownHeading(PageHeading::of($stored)))->toBe('<em>Hi</em>');
});

it('fills in the names of the page and the site as words, never as markup', function (): void {
    $heading = PageHeading::of(headingWords('Welcome to :site', ['title_html' => 'Welcome to <em>:site</em>, :SITE']));

    expect(shownHeading($heading, null, ['site' => 'Acme & <img src=x onerror=alert(1)>', 'page' => ['title' => 'x']]))
        ->toBe('Welcome to <em>Acme &amp; &lt;img src=x onerror=alert(1)&gt;</em>, ACME &amp; &lt;IMG SRC=X ONERROR=ALERT(1)&gt;');
});

it('says when the words of the two differ, and only then', function (string $html, string $words, bool $differs): void {
    expect(PageHeading::differs($html, $words))->toBe($differs);
})->with([
    'same words' => ['Fish <em>&amp;</em> Chips', 'Fish & Chips', false],
    'a line break is a space' => ['Fish<br>and Chips', 'Fish and Chips', false],
    'other words' => ['Fish and <em>Chips</em>', 'Fish and Peas', true],
    'no formatted heading' => ['', 'Fish', false],
]);
