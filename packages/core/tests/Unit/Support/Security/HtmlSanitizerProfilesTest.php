<?php

declare(strict_types=1);

use Capell\Core\Contracts\Security\SanitizesPublicHtml;
use Capell\Core\Enums\HtmlSanitizerProfile;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Security\HtmlSanitizerProfileExtension;
use Capell\Core\Support\Security\HtmlSanitizerProfileRegistry;
use Capell\Core\Support\Security\PublicHtmlSanitizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

function profileSanitizer(?HtmlSanitizerProfileRegistry $registry = null): PublicHtmlSanitizer
{
    return new PublicHtmlSanitizer(profiles: $registry ?? new HtmlSanitizerProfileRegistry);
}

dataset('html profiles', [
    'strict' => [HtmlSanitizerProfile::Strict],
    'rich text' => [HtmlSanitizerProfile::RichText],
    'comment' => [HtmlSanitizerProfile::Comment],
    'embed' => [HtmlSanitizerProfile::Embed],
    'heading' => [HtmlSanitizerProfile::Heading],
]);

// A page heading has no links.
dataset('html profiles with links', [
    'strict' => [HtmlSanitizerProfile::Strict],
    'rich text' => [HtmlSanitizerProfile::RichText],
    'comment' => [HtmlSanitizerProfile::Comment],
    'embed' => [HtmlSanitizerProfile::Embed],
]);

it('never lets script, handlers, inline styles or script URLs through any profile', function (HtmlSanitizerProfile $profile): void {
    $payload = implode('', [
        '<p onclick="steal()" style="position:fixed;inset:0">Kept text</p>',
        '<script>alert(1)</script><style>body{display:none}</style>',
        '<a href="javascript:alert(1)" onmouseover="x()">Link</a>',
        '<a href=" JaVaScRiPt:alert(1)">Spaced</a>',
        '<a href="data:text/html;base64,PHNjcmlwdD4=">Data</a>',
        '<a href="vbscript:msgbox(1)">VB</a>',
        '<img src="javascript:alert(1)" onerror="x()">',
        '<img src="data:image/svg+xml,<svg onload=alert(1)>">',
        '<iframe srcdoc="<script>alert(1)</script>"></iframe>',
        '<iframe src="javascript:alert(1)"></iframe>',
        '<iframe src="https://evil.example/frame"></iframe>',
        '<object data="x.swf"></object><embed src="x.swf"><form action="/x"><input name="q"></form>',
        '<svg><script>alert(1)</script></svg><math><mi>x</mi></math>',
        '<div x-data="{}" x-on:click="steal()" @click="steal()" wire:click="steal" hx-get="/x">Behaviour</div>',
        '<base href="https://evil.example/"><meta http-equiv="refresh" content="0;url=//evil.example"><link rel="stylesheet" href="//evil.example/x.css">',
        '<p name="CapellPrivacy" id="CapellPrivacy">Clobber</p><h2 id="Livewire">Heading</h2>',
    ]);

    $sanitized = profileSanitizer()->sanitize($payload, $profile);

    expect($sanitized)
        ->toContain('Kept text')
        ->not->toMatch('/<script\b/i')
        ->not->toMatch('/<style\b/i')
        ->not->toMatch('/\son[a-z]+\s*=/i')
        ->not->toMatch('/\sstyle\s*=/i')
        ->not->toMatch('/javascript:|vbscript:|data:/i')
        ->not->toContain('srcdoc')
        ->not->toContain('evil.example')
        ->not->toMatch('/<(object|embed|form|input|svg|math|base|meta|link)\b/i')
        ->not->toMatch('/\s(x-data|x-on:click|@click|wire:click|hx-get|name)\s*=/i')
        ->not->toContain('id="CapellPrivacy"')
        ->not->toContain('id="Livewire"');
})->with('html profiles');

it('keeps the strict profile identical to the default call', function (): void {
    $html = '<h2 class="lead" id="intro">Title</h2><figure><img src="/a.png" alt="A"><figcaption>Caption</figcaption></figure>';

    expect(profileSanitizer()->sanitize($html))
        ->toBe(profileSanitizer()->sanitize($html, HtmlSanitizerProfile::Strict))
        ->toBe('<h2>Title</h2><img src="/a.png" alt="A">Caption');
});

it('lets rich text keep figures, validated classes and heading ids', function (): void {
    $html = '<h2 id="getting-started" class="text-lg font-bold">Start</h2>'
        . '<p id="not-here" class="lead" >Body <mark>marked</mark> and <sup>1</sup></p>'
        . '<figure><img src="/a.png" alt="A" width="640" height="abc"><figcaption>Caption</figcaption></figure>'
        . '<table><tr><th scope="col" colspan="2">H</th><td rowspan="0">C</td></tr></table>';

    expect(profileSanitizer()->sanitize($html, HtmlSanitizerProfile::RichText))
        ->toBe('<h2 id="getting-started" class="text-lg font-bold">Start</h2>'
            . '<p class="lead">Body <mark>marked</mark> and <sup>1</sup></p>'
            . '<figure><img src="/a.png" alt="A" width="640"><figcaption>Caption</figcaption></figure>'
            . '<table><tr><th scope="col" colspan="2">H</th><td>C</td></tr></table>');
});

it('drops class tokens that could break out of the attribute or carry CSS escapes', function (): void {
    expect(profileSanitizer()->sanitize('<p class="ok \\61 bad&quot;x md:px-4 w-[50%]">x</p>', HtmlSanitizerProfile::RichText))
        ->toBe('<p class="ok md:px-4 w-[50%]">x</p>');
});

it('limits comments to text formatting and marks visitor links as user generated', function (): void {
    $html = '<h1 id="x">Heading</h1><p class="big">Nice <a href="https://example.com/post">post</a></p><img src="/track.gif"><table><tr><td>T</td></tr></table>';

    expect(profileSanitizer()->sanitize($html, HtmlSanitizerProfile::Comment))
        ->toBe('Heading<p>Nice <a href="https://example.com/post" rel="nofollow ugc noopener noreferrer" target="_blank">post</a></p>T');
});

it('frames only allowlisted HTTPS player paths, sandboxed and waiting for consent', function (): void {
    $html = '<iframe src="https://www.youtube-nocookie.com/embed/abc" title="Video" allowfullscreen="true" style="x" sandbox="allow-top-navigation" allow="camera"><p>fallback</p></iframe>'
        . '<iframe src="http://www.youtube-nocookie.com/embed/abc"></iframe>'
        . '<iframe src="https://user@www.youtube-nocookie.com/embed/abc"></iframe>'
        . '<iframe src="https://www.youtube-nocookie.com:8443/embed/abc"></iframe>'
        . '<iframe src="https://www.youtube-nocookie.com.evil.example/embed/abc"></iframe>'
        . '<iframe src="https://www.youtube.com/redirect?q=https://evil.example"></iframe>'
        . '<iframe src="https://www.youtube-nocookie.com/redirect?q=https://evil.example"></iframe>'
        . '<iframe src="https://www.youtube-nocookie.com/embed/../redirect?q=https://evil.example"></iframe>'
        . '<iframe src="https://www.youtube-nocookie.com/embed/%2e%2e/redirect?q=https://evil.example"></iframe>'
        . '<iframe src="https://www.youtube-nocookie.com/embed/"></iframe>'
        . '<iframe src="https://www.youtube-nocookie.com/embed/&#9;x"></iframe>';

    $sanitized = profileSanitizer()->sanitize($html, HtmlSanitizerProfile::Embed);

    expect($sanitized)
        ->toBe('<iframe title="Video" allowfullscreen="" data-src="https://www.youtube-nocookie.com/embed/abc" data-capell-consent="marketing" sandbox="allow-scripts allow-same-origin allow-presentation allow-popups allow-popups-to-escape-sandbox" referrerpolicy="strict-origin-when-cross-origin" loading="lazy"></iframe>');

    expect(profileSanitizer()->sanitize($html, HtmlSanitizerProfile::RichText))->not->toContain('<iframe');
});

it('never frames the host that renders the page', function (): void {
    $registry = new HtmlSanitizerProfileRegistry;
    $registry->extend(HtmlSanitizerProfile::Embed, new HtmlSanitizerProfileExtension(embedHosts: ['media.example.net' => ['/player/']]));

    app()->instance('request', Request::create('https://media.example.net/page'));

    expect(profileSanitizer($registry)->sanitize('<iframe src="https://media.example.net/player/1"></iframe>', HtmlSanitizerProfile::Embed))->toBe('');
});

it('refuses embed hosts that serve this site, its assets or its uploads', function (string $host): void {
    config([
        'app.url' => 'https://site.example.com',
        'app.asset_url' => 'https://assets.example.com',
        'filesystems.disks.public.url' => 'https://uploads.example.com/storage',
    ]);

    expect(fn () => (new HtmlSanitizerProfileRegistry)->extend(
        HtmlSanitizerProfile::Embed,
        new HtmlSanitizerProfileExtension(embedHosts: [$host => ['/embed/']]),
    ))->toThrow(InvalidArgumentException::class, 'same origin');
})->with(['site.example.com', 'assets.example.com', 'uploads.example.com']);

it('drops utilities that could cover the page with an overlay', function (string $class): void {
    expect(profileSanitizer()->sanitize('<p class="' . $class . ' bg-white p-4">Overlay</p>', HtmlSanitizerProfile::RichText))
        ->toBe('<p class="bg-white p-4">Overlay</p>');
})->with([
    'fixed', 'absolute', 'sticky', 'inset-0', 'inset-x-0', 'left-1/2', 'z-50', 'md:absolute', 'hover:sticky', '!fixed', 'fixed!',
    '-top-4', '[position:fixed]', 'md:[&>*]:fixed', 'max-[600px]:fixed', 'aria-[x]:fixed', 'supports-[display:grid]:z-50',
    '-mt-96', 'h-screen', 'w-screen', 'min-h-screen', 'md:min-h-dvh', '-translate-y-full', 'translate-x-1/2', 'scale-150', 'hover:scale-110',
    'h-[100vh]', 'mt-[-100px]', 'w-[100dvw]', 'unbalanced]:fixed',
    'mt-[calc(0px-200px)]', 'mt-[min(-10rem,0px)]', 'h-[100cqh]', 'w-[50cqw]',
]);

it('keeps ordinary layout and typography utilities, with variants', function (): void {
    $classes = 'relative mx-auto mt-4 max-w-prose md:grid-cols-2 max-[600px]:p-2 supports-[display:grid]:grid hover:text-teal-700 h-64 w-full text-[13px] bg-[#0f766e] grid-cols-[1fr_2fr]';

    expect(profileSanitizer()->sanitize('<p class="' . $classes . '">Body</p>', HtmlSanitizerProfile::RichText))
        ->toBe('<p class="' . $classes . '">Body</p>');
});

it('removes raw-text elements with everything inside them', function (string $element): void {
    // Browsers read these bodies as raw text, so nothing parsed inside them may be hoisted out.
    expect(profileSanitizer()->sanitize(sprintf('<p>Kept</p><%s><p>Raw</p><img src=x onerror=alert(1)></%s>', $element, $element), HtmlSanitizerProfile::RichText))
        ->toBe('<p>Kept</p>');
})->with(['xmp', 'noembed', 'noframes', 'listing']);

it('removes plaintext with everything after it', function (): void {
    expect(profileSanitizer()->sanitize('<p>Kept</p><plaintext><p>Raw</p><img src=x onerror=alert(1)>', HtmlSanitizerProfile::RichText))
        ->toBe('<p>Kept</p>');
});

it('refuses links and images whose URL a browser would read as another host', function (string $url): void {
    expect(profileSanitizer()->sanitize('<a href="' . $url . '">Go</a><img src="' . $url . '" alt="pixel">', HtmlSanitizerProfile::RichText))
        ->toBe('<a>Go</a>');
})->with([
    'tab after the slash' => ['/&#9;/evil.example'],
    'newline after the slash' => ['/&#10;/evil.example'],
    'backslash after the slash' => ['/\\evil.example'],
    'backslash later in the path' => ['/a/..\\..\\/evil.example'],
    'tab inside an absolute url' => ['https://good.example&#9;.evil.example/'],
]);

it("keeps a link to a phone number, except in visitors' comments", function (string $url): void {
    $html = '<a href="' . $url . '">Call us</a>';

    expect(profileSanitizer()->sanitize($html, HtmlSanitizerProfile::RichText))->toContain('href="tel:')
        ->and(profileSanitizer()->sanitize($html))->toContain('href="tel:')
        ->and(profileSanitizer()->sanitize($html, HtmlSanitizerProfile::Comment))->toBe('<a>Call us</a>');
})->with([
    'international' => ['tel:+441234567890'],
    'national with spaces' => ['tel:01234 567 890'],
    'brackets, dots and dashes' => ['tel:+44 (0)20-7946.0958'],
    'short number' => ['tel:999'],
]);

it('removes a link that only looks like a phone number or hides another scheme', function (HtmlSanitizerProfile $profile, string $url): void {
    expect(profileSanitizer()->sanitize('<a href="' . $url . '">Go</a>', $profile))->toBe('<a>Go</a>');
})->with('html profiles with links')->with([
    'no number' => ['tel:'],
    'plus sign only' => ['tel:+'],
    'too short' => ['tel:12'],
    'too long' => ['tel:+1234567890123456'],
    'words' => ['tel:call-us'],
    'script after the scheme' => ['tel:javascript:alert(1)'],
    'script after a number' => ['tel:01234567890;javascript:alert(1)'],
    'phone settings code' => ['tel:*%2306%23'],
    'phone settings code, unescaped' => ['tel:*#06#'],
    'escaped digits' => ['tel:%30%31%32%33%34%35'],
    'non-Latin digits' => ['tel:٠١٢٣٤٥٦٧٨٩'],
    'new line in the number' => ['tel:01234&#10;567890'],
    'new line at the end, encoded twice' => ['tel:01234567890&amp;#10;x'],
    'tab in the scheme' => ['te&#9;l:01234567890'],
    'null in the scheme' => ['tel&#0;:01234567890'],
    'two slashes' => ['tel://01234567890'],
    'space before the colon' => ['tel :01234567890'],
    'script in capitals' => ['JAVASCRIPT:alert(1)'],
    'script after a space' => [' javascript:alert(1)'],
    'script split by a tab' => ['java&#9;script:alert(1)'],
    'script split by a new line' => ['java&#10;script:alert(1)'],
    'script after a control character' => ['&#1;javascript:alert(1)'],
    'script encoded' => ['&#106;avascript:alert(1)'],
    'script encoded twice' => ['&amp;#106;avascript:alert(1)'],
    'script with an encoded colon' => ['javascript&colon;alert(1)'],
    'script percent encoded' => ['%6aavascript:alert(1)'],
    'data' => ['DaTa:text/html,x'],
    'data split by a tab' => ['da&#9;ta:text/html,x'],
    'vbscript' => ['VbScript:msgbox(1)'],
    'vbscript split by a new line' => ['vb&#10;script:msgbox(1)'],
    'another app' => ['sms:01234567890'],
]);

it('keeps ids from the newer profiles to lower-case slugs, sections included', function (HtmlSanitizerProfile $profile): void {
    expect(profileSanitizer()->sanitize('<section id="Livewire">a</section><section id="pricing">b</section>', $profile))
        ->toBe('<section>a</section><section id="pricing">b</section>');
})->with([HtmlSanitizerProfile::RichText, HtmlSanitizerProfile::Embed]);

it('keeps Strict output byte-identical to the sanitiser it replaced', function (string $html, string $expected): void {
    expect(profileSanitizer()->sanitize($html))->toBe($expected)
        ->and(profileSanitizer()->sanitize($html, HtmlSanitizerProfile::Strict))->toBe($expected);
})->with([
    // Expected values are the output of PublicHtmlSanitizer on main before profiles existed.
    'mixed-case section anchors' => ['<section id="Section_1">a</section><section id="FAQ">b</section><section id="faq-2" data-top-extensions-showcase="1">c</section>', '<section id="Section_1">a</section><section id="FAQ">b</section><section id="faq-2" data-top-extensions-showcase="1">c</section>'],
    'handlers and scripts' => ['<p onclick="alert(1)"><a href="javascript:alert(2)">Book</a></p><script>alert(3)</script><span class="label">Safe</span>', '<p><a>Book</a></p><span>Safe</span>'],
    'figures unwrapped, classes dropped' => ['<h2 class="lead" id="intro">Title</h2><figure><img src="/a.png" alt="A" width="640" height="abc"><figcaption>Caption</figcaption></figure>', '<h2>Title</h2><img src="/a.png" alt="A" width="640">Caption'],
    'positioning classes and frames' => ['<div class="fixed inset-0 z-50 sticky absolute">x</div><iframe src="https://www.youtube.com/embed/abc"></iframe><iframe src="https://www.youtube-nocookie.com/embed/abc"></iframe>', '<div>x</div>'],
    'comments and external links' => ['<h2>Title</h2><!-- editor note --><p>Body with <a href="https://example.com">a link</a> &amp; text</p><ul><li>One</li></ul>', '<h2>Title</h2><p>Body with <a href="https://example.com" rel="nofollow noopener noreferrer" target="_blank">a link</a> &amp; text</p><ul><li>One</li></ul>'],
    'table attributes' => ['<table><thead><tr><th scope="col" colspan="2">H</th></tr></thead><tbody><tr><td rowspan="2">C</td></tr></tbody></table>', '<table><thead><tr><th>H</th></tr></thead><tbody><tr><td>C</td></tr></tbody></table>'],
    'safe links and images' => ['<a href="/pricing#plans" title="Plans">Plans</a><a href="mailto:hi@example.com">Mail</a><a href="#top">Top</a><img src="https://cdn.example.com/x.png" alt="X">', '<a href="/pricing#plans" title="Plans">Plans</a><a href="mailto:hi@example.com">Mail</a><a href="#top">Top</a><img src="https://cdn.example.com/x.png" alt="X">'],
    'links and images with spaces in their paths' => ['<a href="/my page">Team</a><img src="/storage/Team Photo.jpg" alt="Team"><a href="https://example.com/a b">Ext</a>', '<a href="/my%20page">Team</a><img src="/storage/Team%20Photo.jpg" alt="Team"><a href="https://example.com/a%20b" rel="nofollow noopener noreferrer" target="_blank">Ext</a>'],
    'stray closing tags and block elements' => ['<p>a</p></div><p>b tail kept</p><dl><dt>T</dt><dd>D</dd></dl><pre><code>x</code></pre><blockquote>q</blockquote><hr><br>', '<p>a</p><p>b tail kept</p><dl><dt>T</dt><dd>D</dd></dl><pre><code>x</code></pre><blockquote>q</blockquote><hr><br>'],
]);

it('differs from the replaced Strict sanitiser only where it closed a bypass', function (string $html, string $before, string $after): void {
    expect(profileSanitizer()->sanitize($html))->toBe($after)->not->toBe($before);
})->with([
    // Main kept these; a browser reads the first as //evil.example and the second as markup.
    'tab inside a relative link' => ['<a href="/&#9;/evil.example">Go</a>', '<a href="/%09/evil.example">Go</a>', '<a>Go</a>'],
    'raw-text element body' => ['<xmp><p>Raw</p></xmp>', '<p>Raw</p>', ''],
]);

it('keeps an embed when its own output is sanitised again', function (): void {
    $once = profileSanitizer()->sanitize('<iframe src="https://www.youtube-nocookie.com/embed/abc" title="Video"></iframe>', HtmlSanitizerProfile::Embed);

    expect($once)->toContain('data-src="https://www.youtube-nocookie.com/embed/abc"')
        ->and(profileSanitizer()->sanitize($once, HtmlSanitizerProfile::Embed))->toBe($once)
        ->and(profileSanitizer()->sanitize('<iframe data-src="https://www.youtube.com/redirect?q=https://evil.example"></iframe>', HtmlSanitizerProfile::Embed))->toBe('')
        ->and(profileSanitizer()->sanitize('<iframe src="https://www.youtube-nocookie.com/embed/a b"></iframe>', HtmlSanitizerProfile::Embed))->toBe('')
        ->and(profileSanitizer()->sanitize('<iframe src="https://evil.example/x" data-src="https://www.youtube-nocookie.com/embed/abc"></iframe>', HtmlSanitizerProfile::Embed))->toBe('');
});

it('never frames another site served by this installation', function (): void {
    $registry = new HtmlSanitizerProfileRegistry;
    $registry->extend(HtmlSanitizerProfile::Embed, new HtmlSanitizerProfileExtension(embedHosts: ['brand.example.net' => ['/player/']]));
    SiteDomain::factory()->create(['domain' => 'brand.example.net']);

    expect(profileSanitizer($registry)->sanitize('<iframe src="https://brand.example.net/player/1"></iframe>', HtmlSanitizerProfile::Embed))->toBe('');
});

it('looks each site domain up once per request', function (): void {
    app()->instance('request', Request::create('https://shop.example.org/page'));
    $html = '<iframe src="https://www.youtube-nocookie.com/embed/a"></iframe><iframe src="https://www.youtube-nocookie.com/embed/b"></iframe>';
    DB::enableQueryLog();

    profileSanitizer()->sanitize($html, HtmlSanitizerProfile::Embed);
    profileSanitizer()->sanitize($html, HtmlSanitizerProfile::Embed);

    $lookups = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'domain'))->count();

    app()->instance('request', Request::create('https://shop.example.org/next'));
    profileSanitizer()->sanitize($html, HtmlSanitizerProfile::Embed);

    $lookupsAfterNextRequest = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'domain'))->count();

    expect($lookups)->toBeLessThanOrEqual(1)
        ->and($lookupsAfterNextRequest)->toBeGreaterThan($lookups)
        ->and($lookupsAfterNextRequest)->toBeLessThanOrEqual(2);
});

it('lets a package extend a profile with safe markup and embed hosts', function (): void {
    $registry = new HtmlSanitizerProfileRegistry;
    $registry->extend(HtmlSanitizerProfile::RichText, new HtmlSanitizerProfileExtension(['details' => ['open'], 'summary' => []]));
    $registry->extend(HtmlSanitizerProfile::Embed, new HtmlSanitizerProfileExtension(embedHosts: ['embed.example.org' => ['/player/']]));

    $sanitizer = profileSanitizer($registry);

    expect($sanitizer->sanitize('<details open onclick="x()"><summary>More</summary>Body</details>', HtmlSanitizerProfile::RichText))
        ->toBe('<details open>' . '<summary>More</summary>Body</details>')
        ->and($sanitizer->sanitize('<details open><summary>More</summary></details>', HtmlSanitizerProfile::Embed))
        ->toBe('<details open><summary>More</summary></details>')
        ->and($sanitizer->sanitize('<details open><summary>More</summary></details>', HtmlSanitizerProfile::Comment))
        ->toBe('More')
        ->and($sanitizer->sanitize('<iframe src="https://embed.example.org/player/x"></iframe>', HtmlSanitizerProfile::Embed))
        ->toContain('data-src="https://embed.example.org/player/x"')
        ->and($sanitizer->sanitize('<iframe src="https://embed.example.org/x"></iframe>', HtmlSanitizerProfile::Embed))
        ->toBe('');
});

it('refuses extensions that would bypass a profile', function (callable $extend): void {
    expect($extend)->toThrow(InvalidArgumentException::class);
})->with([
    'script element' => [fn (): HtmlSanitizerProfileExtension => new HtmlSanitizerProfileExtension(['script' => []])],
    'iframe element' => [fn (): HtmlSanitizerProfileExtension => new HtmlSanitizerProfileExtension(['iframe' => ['src']])],
    'custom element' => [fn (): HtmlSanitizerProfileExtension => new HtmlSanitizerProfileExtension(['capell-widget' => []])],
    'event handler' => [fn (): HtmlSanitizerProfileExtension => new HtmlSanitizerProfileExtension(['p' => ['onclick']])],
    'inline style' => [fn (): HtmlSanitizerProfileExtension => new HtmlSanitizerProfileExtension(['p' => ['style']])],
    'unvalidated url' => [fn (): HtmlSanitizerProfileExtension => new HtmlSanitizerProfileExtension(['p' => ['href']])],
    'srcset' => [fn (): HtmlSanitizerProfileExtension => new HtmlSanitizerProfileExtension(['img' => ['srcset']])],
    'alpine binding' => [fn (): HtmlSanitizerProfileExtension => new HtmlSanitizerProfileExtension(['div' => ['x-html']])],
    'colon binding' => [fn (): HtmlSanitizerProfileExtension => new HtmlSanitizerProfileExtension(['div' => [':href']])],
    'clobbering name' => [fn (): HtmlSanitizerProfileExtension => new HtmlSanitizerProfileExtension(['p' => ['name']])],
    'attribution source' => [fn (): HtmlSanitizerProfileExtension => new HtmlSanitizerProfileExtension(['a' => ['attributionsrc']])],
    'raw-text element' => [fn (): HtmlSanitizerProfileExtension => new HtmlSanitizerProfileExtension(['xmp' => []])],
    'wildcard host' => [fn (): HtmlSanitizerProfileExtension => new HtmlSanitizerProfileExtension(embedHosts: ['*.example.org' => ['/embed/']])],
    'ip host' => [fn (): HtmlSanitizerProfileExtension => new HtmlSanitizerProfileExtension(embedHosts: ['127.0.0.1' => ['/embed/']])],
    'whole host' => [fn (): HtmlSanitizerProfileExtension => new HtmlSanitizerProfileExtension(embedHosts: ['embed.example.org' => []])],
    'root path' => [fn (): HtmlSanitizerProfileExtension => new HtmlSanitizerProfileExtension(embedHosts: ['embed.example.org' => ['/']])],
    'hosts outside embed' => [fn () => (new HtmlSanitizerProfileRegistry)->extend(HtmlSanitizerProfile::RichText, new HtmlSanitizerProfileExtension(embedHosts: ['embed.example.org' => ['/embed/']]))],
    'strict profile' => [fn () => (new HtmlSanitizerProfileRegistry)->extend(HtmlSanitizerProfile::Strict, new HtmlSanitizerProfileExtension(['details' => []]))],
    'comment profile' => [fn () => (new HtmlSanitizerProfileRegistry)->extend(HtmlSanitizerProfile::Comment, new HtmlSanitizerProfileExtension(['h3' => []]))],
    'svg upload' => [fn () => (new HtmlSanitizerProfileRegistry)->extend(HtmlSanitizerProfile::SvgUpload, new HtmlSanitizerProfileExtension)],
]);

it('resolves the contract to the profile sanitiser with the booted registry', function (): void {
    resolve(HtmlSanitizerProfileRegistry::class)->extend(HtmlSanitizerProfile::RichText, new HtmlSanitizerProfileExtension(['details' => []]));

    expect(resolve(SanitizesPublicHtml::class)->sanitize('<details>Kept</details>', HtmlSanitizerProfile::RichText))->toBe('<details>Kept</details>')
        ->and((new PublicHtmlSanitizer)->sanitize('<details>Kept</details>', HtmlSanitizerProfile::RichText))->toBe('<details>Kept</details>');
});

it('sanitises SVG uploads through the svg profile and fails closed', function (): void {
    expect(profileSanitizer()->sanitize('<svg xmlns="http://www.w3.org/2000/svg" onload="x()"><path d="M0 0"/></svg>', HtmlSanitizerProfile::SvgUpload))
        ->toBe('<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0"/></svg>')
        ->and(profileSanitizer()->sanitize('<p>not svg</p>', HtmlSanitizerProfile::SvgUpload))->toBe('');
});
