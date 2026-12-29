<?php

declare(strict_types=1);

use Capell\Core\Support\Security\PublicOutputLeakPolicy;
use Capell\Frontend\Data\PublicHtmlSafetyDetectionData;
use Capell\Frontend\Support\Security\PublicHtmlSafetyInspector;

it('consumes the core public output leak policy', function (): void {
    $policy = new PublicOutputLeakPolicy;
    $inspector = new PublicHtmlSafetyInspector($policy);

    expect($policy->authoringAttributes())->not->toBeEmpty();

    foreach ($policy->authoringAttributes() as $attribute) {
        expect($inspector->containsAuthoringSurface(sprintf('<div %s="value"></div>', $attribute)))->toBeTrue();
    }
});

it('detects frontend authoring markers in public html', function (string $html): void {
    $inspector = new PublicHtmlSafetyInspector;

    expect($inspector->containsAuthoringSurface($html))->toBeTrue();
})->with([
    '<div data-capell-authoring="page:1">Edit</div>',
    '<button data-capell-editor-url="https://example.com/admin/pages/1/edit?signature=abc">Edit</button>',
    '<div class="capell-editor">Edit</div>',
    '<script type="application/json">{"field_path":"content.blocks.0.title"}</script>',
    '<script type="application/json">{"__capell":{"instance_id":"editor-instance","state_version":1}}</script>',
    '<div data-state="{&quot;__capell&quot;:{&quot;state_version&quot;:1}}"></div>',
    '<script type = "application/json">{"model_id":42}</script>',
    '<script>window.capellPreview = {"model_id":42}</script>',
    '<script>window.capellPreview = {model_id: 42}</script>',
    '<script>window.capellPreview = {"modelId":42,"signedEditorUrl":"/admin/pages/1/edit"}</script>',
    "<script>window.capellPreview = {'field_path': 'content.blocks.0.title'}</script>",
    '<div data-state="{&quot;model_id&quot;:42,&quot;field_path&quot;:&quot;title&quot;}"></div>',
    '<div data-state="{&quot;signedUrl&quot;:&quot;/admin/pages/1/edit&quot;}"></div>',
    '<div x-data=\'{"editor_url":"/admin/pages/1/edit"}\'></div>',
    '<div data-model-id="42" data-field-path="title"></div>',
    '<script src="/vendor/capell-authoring/toolbar.js"></script>',
    '<style>.capell-editor-toolbar { display: block; }</style>',
]);

it('allows ordinary public html that mentions editing concepts as content', function (): void {
    $inspector = new PublicHtmlSafetyInspector;

    $html = <<<'HTML'
        <article>
            <h1>Editorial calendar</h1>
            <p>Our editors explain how the article was produced.</p>
            <a href="/about/editorial-policy">Editorial policy</a>
        </article>
    HTML;

    expect($inspector->containsAuthoringSurface($html))->toBeFalse();
});

it('allows generic signed url JSON keys for non-admin public URLs', function (): void {
    $inspector = new PublicHtmlSafetyInspector;

    $html = <<<'HTML'
        <script type="application/json">
            {"signed_url": "https://cdn.example.test/media/image.jpg?signature=public-cdn"}
        </script>
    HTML;

    expect($inspector->containsAuthoringSurface($html))->toBeFalse();
});

it('detects generic signed url JSON keys when they contain admin URLs', function (): void {
    $inspector = new PublicHtmlSafetyInspector;

    $html = '<div data-state="{&quot;signedUrl&quot;:&quot;/admin/pages/1/edit&quot;}"></div>';

    expect($inspector->containsAuthoringSurface($html))->toBeTrue();
});

it('detects unquoted generic signed url JavaScript keys when they contain admin URLs', function (): void {
    $inspector = new PublicHtmlSafetyInspector;

    $html = '<script>window.capellPreview = { signedUrl: "/admin/pages/1/edit" }</script>';

    expect($inspector->containsAuthoringSurface($html))->toBeTrue();
});

it('allows unquoted generic signed url JavaScript keys for non-admin public URLs', function (): void {
    $inspector = new PublicHtmlSafetyInspector;

    $html = '<script>window.asset = { signedUrl: "https://cdn.example.test/media/image.jpg?signature=public-cdn" }</script>';

    expect($inspector->containsAuthoringSurface($html))->toBeFalse();
});

it('allows code samples that mention authoring marker names as content', function (): void {
    $inspector = new PublicHtmlSafetyInspector;

    $html = <<<'HTML'
        <article>
            <h1>Frontend authoring API</h1>
            <pre><code>&lt;div data-model-id="42"&gt;Example&lt;/div&gt;</code></pre>
            <p>JSON examples may include "model_id" or "field_path" in prose.</p>
        </article>
    HTML;

    expect($inspector->containsAuthoringSurface($html))->toBeFalse();
});

it('reports the matched authoring marker', function (): void {
    $inspector = new PublicHtmlSafetyInspector;

    $detection = $inspector->detectAuthoringSurface('<div data-capell-authoring="page:1">Edit</div>');
    assert($detection instanceof PublicHtmlSafetyDetectionData);

    expect($detection)
        ->not->toBeNull()
        ->and($detection->category)->toBe('authoring_marker')
        ->and($detection->matched)->toBe('data-capell-authoring')
        ->and($detection->reason)->toBe('Public HTML contains an authoring marker.');
});

it('reports signed admin URLs as authoring surface', function (): void {
    $inspector = new PublicHtmlSafetyInspector;

    $detection = $inspector->detectAuthoringSurface('<a href="/admin/pages/1/edit?signature=abc">Edit</a>');
    assert($detection instanceof PublicHtmlSafetyDetectionData);

    expect($detection)
        ->not->toBeNull()
        ->and($detection->category)->toBe('signed_admin_url')
        ->and($detection->matched)->toBe('/admin/...signature=')
        ->and($detection->reason)->toBe('Public HTML contains a signed admin URL.');
});

it('reports signed admin URLs using the configured admin path', function (): void {
    config()->set('capell-admin.path', 'cms');

    $inspector = new PublicHtmlSafetyInspector;

    $detection = $inspector->detectAuthoringSurface('<a href="/cms/pages/1/edit?signature=abc">Edit</a>');
    assert($detection instanceof PublicHtmlSafetyDetectionData);

    expect($detection)
        ->not->toBeNull()
        ->and($detection->category)->toBe('signed_admin_url')
        ->and($detection->matched)->toBe('/cms/...signature=');
});

it('reports signed admin URLs with escaped query separators', function (): void {
    config()->set('capell-admin.path', 'cms');

    $inspector = new PublicHtmlSafetyInspector;

    $detection = $inspector->detectAuthoringSurface('<a href="/cms/pages/1/edit?expires=123&amp;signature=abc">Edit</a>');
    assert($detection instanceof PublicHtmlSafetyDetectionData);

    expect($detection)
        ->not->toBeNull()
        ->and($detection->category)->toBe('signed_admin_url');
});

it('reports signed admin URLs with JSON escaped slashes and ampersands', function (): void {
    $inspector = new PublicHtmlSafetyInspector;

    $detection = $inspector->detectAuthoringSurface('<script>window.url="\\/admin\\/pages\\/1\\/edit?expires=123\\u0026signature=abc"</script>');
    assert($detection instanceof PublicHtmlSafetyDetectionData);

    expect($detection)
        ->not->toBeNull()
        ->and($detection->category)->toBe('signed_admin_url');
});

it('reports signed admin URLs with unicode escaped signature text', function (): void {
    $inspector = new PublicHtmlSafetyInspector;

    $detection = $inspector->detectAuthoringSurface('<script>window.url="\\/admin\\/pages\\/1\\/edit?expires=123\\u0026\\u0073\\u0069\\u0067\\u006e\\u0061\\u0074\\u0075\\u0072\\u0065=abc"</script>');
    assert($detection instanceof PublicHtmlSafetyDetectionData);

    expect($detection)
        ->not->toBeNull()
        ->and($detection->category)->toBe('signed_admin_url');
});

it('reports signed admin URLs with escaped slashes in large public html', function (): void {
    $inspector = new PublicHtmlSafetyInspector;

    $html = '<!DOCTYPE html><html><head>'
        . str_repeat('<style>.utility::before { content: "\\uE001"; color: #123456; background: #ffffff; }</style>', 5000)
        . '</head><body><script>window.url="\\/admin\\/pages\\/1\\/edit?expires=123\\u0026signature=abc"</script></body></html>';

    $detection = $inspector->detectAuthoringSurface($html);
    assert($detection instanceof PublicHtmlSafetyDetectionData);

    expect($detection)
        ->not->toBeNull()
        ->and($detection->category)->toBe('signed_admin_url');
});

it('reports signed admin URLs with unicode escaped signature text in large public html', function (): void {
    $inspector = new PublicHtmlSafetyInspector;

    $html = '<!DOCTYPE html><html><head>'
        . str_repeat('<style>.utility::before { content: "\\uE001"; color: #123456; background: #ffffff; }</style>', 5000)
        . '</head><body><script>window.url="\\/admin\\/pages\\/1\\/edit?expires=123\\u0026\\u0073\\u0069\\u0067\\u006e\\u0061\\u0074\\u0075\\u0072\\u0065=abc"</script></body></html>';

    $detection = $inspector->detectAuthoringSurface($html);
    assert($detection instanceof PublicHtmlSafetyDetectionData);

    expect($detection)
        ->not->toBeNull()
        ->and($detection->category)->toBe('signed_admin_url');
});

it('reports signed admin URLs with unicode escaped admin paths in large public html', function (): void {
    $inspector = new PublicHtmlSafetyInspector;

    $html = '<!DOCTYPE html><html><head>'
        . str_repeat('<style>.utility::before { content: "\\uE001"; color: #123456; background: #ffffff; }</style>', 5000)
        . '</head><body><script>window.url="\\/\\u0061dmin\\/pages\\/1\\/edit?expires=123\\u0026signature=abc"</script></body></html>';

    $detection = $inspector->detectAuthoringSurface($html);
    assert($detection instanceof PublicHtmlSafetyDetectionData);

    expect($detection)
        ->not->toBeNull()
        ->and($detection->category)->toBe('signed_admin_url');
});

it('reports signed admin URLs with unicode escaped signature text beyond the first scan window in large public html', function (): void {
    $inspector = new PublicHtmlSafetyInspector;

    $html = '<!DOCTYPE html><html><head>'
        . str_repeat('<style>.utility::before { content: "\\uE001"; color: #123456; background: #ffffff; }</style>', 5000)
        . '</head><body><script>window.url="\\/admin\\/pages\\/1\\/edit?'
        . str_repeat('state=public\\u0026', 400)
        . '\\u0073\\u0069\\u0067\\u006e\\u0061\\u0074\\u0075\\u0072\\u0065=abc"</script></body></html>';

    $detection = $inspector->detectAuthoringSurface($html);
    assert($detection instanceof PublicHtmlSafetyDetectionData);

    expect($detection)
        ->not->toBeNull()
        ->and($detection->category)->toBe('signed_admin_url');
});

it('ignores json escaped surrogate pairs that cannot be decoded individually', function (): void {
    $inspector = new PublicHtmlSafetyInspector;

    $html = '<script>window.label="\\ud83d\\ude80 public launch"</script>';

    expect($inspector->containsAuthoringSurface($html))->toBeFalse();
});

it('does not scan non-script prose for marker keys', function (): void {
    $inspector = new PublicHtmlSafetyInspector;

    $html = <<<'HTML'
        <pre><code>{"field_path": "example only"}</code></pre>
    HTML;

    expect($inspector->containsAuthoringSurface($html))->toBeFalse();
});

it('returns no detection for ordinary public html', function (): void {
    $inspector = new PublicHtmlSafetyInspector;

    expect($inspector->detectAuthoringSurface('<article><h1>News</h1></article>'))->toBeNull();
});

it('scans large public html without expanding json escape variants when none are present', function (): void {
    $inspector = new PublicHtmlSafetyInspector;

    $html = '<!DOCTYPE html><html><head>'
        . str_repeat('<style>.utility::before { content: "\\uE001"; color: #123456; background: #ffffff; }</style>', 5000)
        . '</head><body><main><h1>Public page</h1></main></body></html>';

    expect($inspector->containsAuthoringSurface($html))->toBeFalse();
});

describe('undocumented data-capell-* runtime attributes', function (): void {
    // A render hook / extension emits HTML at runtime, bypassing the
    // Blade-source arch test, so an undocumented `data-capell-*` attribute could
    // smuggle authoring data into public output. The scanner must reject it.
    it('flags undocumented data-capell-* attributes a render hook could emit', function (string $html): void {
        $inspector = new PublicHtmlSafetyInspector;

        expect($inspector->containsAuthoringSurface($html))->toBeTrue();
    })->with([
        'internal id' => '<div data-capell-internal-id="42">Promo</div>',
        'settings leak' => '<section data-capell-secret-settings=\'{"apiKey":"x"}\'>Promo</section>',
        'self-closing' => '<img data-capell-asset-ref="7"/>',
        'bare attribute' => '<div data-capell-debug>Promo</div>',
        'uppercase variant' => '<div DATA-CAPELL-Editor-State="x">Promo</div>',
        // Leak listed before an allowed attribute on the same tag: a greedy
        // single-match-per-tag scan would miss this.
        'leak before allowed attribute' => '<div data-capell-secret="x" data-capell-widget-runtime="y">Promo</div>',
    ]);

    it('allows the documented public-safe runtime attributes', function (string $html): void {
        $inspector = new PublicHtmlSafetyInspector;

        expect($inspector->containsAuthoringSurface($html))->toBeFalse();
    })->with([
        'widget runtime' => '<div data-capell-widget-runtime="carousel" data-capell-widget-assets="[]">x</div>',
        'interaction' => '<button data-capell-interaction data-capell-interaction-event="click" data-capell-interaction-id="cta">Go</button>',
        'stylesheet recovery' => '<link data-capell-stylesheet-recovery data-capell-stylesheet-fallback="/build/fallback/app.css" data-capell-stylesheet-fallback-active><script data-capell-stylesheet-recovery-runtime></script>',
        'consent notice for a waiting frame' => '<div data-capell-consent-placeholder role="note"><p>Waiting for consent</p><button type="button">Choose cookie settings</button></div><iframe data-capell-consent="marketing" data-src="https://www.youtube-nocookie.com/embed/x" hidden></iframe>',
        'consent-gated embed and script' => '<iframe data-capell-consent="youtube" data-src="https://www.youtube-nocookie.com/embed/x"></iframe><script type="text/plain" data-capell-consent="analytics" src="/analytics.js"></script>',
        // The insights package renders a public, anonymous-facing consent banner
        // and analytics tracker. These data-capell-insights-* attributes are
        // client-side consent/analytics wiring, not an authoring surface.
        'insights consent banner' => '<section data-capell-insights-consent-banner hidden><button data-capell-insights-consent-action="accept">Accept</button></section>',
        'insights tracker' => '<a data-capell-insights-tracker data-capell-insights-label="cta" data-capell-insights-location="hero">Go</a>',
        'click label' => '<a href="/signup" data-capell-track="hero-signup">Sign up</a>',
        'click label with digits' => "<button data-capell-track='step-2-signup'>Next</button>",
    ]);

    // A click label is public only because it is a slug naming a control. Any other value,
    // such as a record ID or a person's name, is treated as a leak.
    it('flags a click label outside the slug format', function (string $html): void {
        $inspector = new PublicHtmlSafetyInspector;

        expect($inspector->detectAuthoringSurface($html)?->matched)->toBe('data-capell-track');
    })->with([
        'record id' => '<a href="/signup" data-capell-track="42">Sign up</a>',
        'unquoted record id' => '<button data-capell-track=42>Go</button>',
        'personal name' => '<button data-capell-track="Jane Smith">Go</button>',
        'underscored id' => "<button data-capell-track='user_42'>Go</button>",
        'after a valid label' => '<a href="/a" data-capell-track="hero-signup">A</a><a href="/b" data-capell-track="42">B</a>',
    ]);

    it('still flags an unknown attribute that only starts with the click label name', function (): void {
        $inspector = new PublicHtmlSafetyInspector;

        expect($inspector->detectAuthoringSurface('<a href="/signup" data-capell-track-id="42">Sign up</a>')?->matched)
            ->toBe('data-capell-track-id');
    });

    it('allows undocumented attribute names that only appear inside code samples', function (): void {
        $inspector = new PublicHtmlSafetyInspector;

        $html = <<<'HTML'
            <article>
                <p>Add the attribute to your tag:</p>
                <pre><code>&lt;div data-capell-internal-id="42"&gt;&lt;/div&gt;</code></pre>
                <code>data-capell-secret</code>
            </article>
        HTML;

        expect($inspector->containsAuthoringSurface($html))->toBeFalse();
    });

    it('does not flag the attribute name when it only appears in body text, not as an attribute', function (): void {
        $inspector = new PublicHtmlSafetyInspector;

        $html = '<p>We renamed data-capell-foo last release.</p>';

        expect($inspector->containsAuthoringSurface($html))->toBeFalse();
    });
});

describe('baked session-bound CSRF markers', function (): void {
    // A CSRF token is bound to whoever's session happened to render the
    // response. If it reaches a page that can enter the shared HTML cache,
    // every later visitor is served that one visitor's token and every
    // subsequent submission fails Laravel's CSRF check.
    // This is a cache-eligibility signal, not an authoring-surface leak: a
    // single-visitor fragment response legitimately contains a real token,
    // so it is checked via a dedicated method, never via
    // containsAuthoringSurface()/detectAuthoringSurface().
    it('flags a double-quoted baked csrf token', function (): void {
        $inspector = new PublicHtmlSafetyInspector;

        $html = '<form method="post"><input type="hidden" name="_token" value="abc123"></form>';

        expect($inspector->containsBakedCsrfToken($html))->toBeTrue();
    });

    it('flags a single-quoted baked csrf token', function (): void {
        $inspector = new PublicHtmlSafetyInspector;

        $html = "<form method='post'><input type='hidden' name='_token' value='abc123'></form>";

        expect($inspector->containsBakedCsrfToken($html))->toBeTrue();
    });

    it('flags a populated csrf meta tag regardless of attribute order', function (): void {
        $inspector = new PublicHtmlSafetyInspector;

        $html = '<meta content="abc123" name="csrf-token">';

        expect($inspector->containsBakedCsrfToken($html))->toBeTrue();
    });

    it('flags a populated Livewire csrf data attribute', function (): void {
        $inspector = new PublicHtmlSafetyInspector;

        $html = '<script data-csrf="abc123"></script>';

        expect($inspector->containsBakedCsrfToken($html))->toBeTrue();
    });

    it('flags a populated Livewire script configuration csrf value', function (): void {
        $inspector = new PublicHtmlSafetyInspector;

        $html = '<script data-navigate-once="true">window.livewireScriptConfig = {"csrf":"abc123","uri":"/livewire/update"};</script>';

        expect($inspector->containsBakedCsrfToken($html))->toBeTrue();
    });

    it('flags unquoted csrf attribute values', function (string $html): void {
        $inspector = new PublicHtmlSafetyInspector;

        expect($inspector->containsBakedCsrfToken($html))->toBeTrue();
    })->with([
        'input token' => '<input name=_token value=abc123>',
        'meta token' => '<meta name=csrf-token content=abc123>',
        'Livewire script token' => '<script data-csrf=abc123></script>',
    ]);

    it('reports baked csrf tokens as a session-bound marker', function (): void {
        $inspector = new PublicHtmlSafetyInspector;

        $detection = $inspector->detectBakedCsrfToken('<input type="hidden" name="_token" value="abc123">');
        assert($detection instanceof PublicHtmlSafetyDetectionData);

        expect($detection)
            ->not->toBeNull()
            ->and($detection->category)->toBe('baked_csrf_token')
            ->and($detection->matched)->toBe('name="_token"')
            ->and($detection->reason)->toBe('Public HTML bakes a session-specific CSRF token into content that may reach the shared cache.');
    });

    it('does not flag "_token" mentioned only in prose', function (): void {
        $inspector = new PublicHtmlSafetyInspector;

        $html = '<p>Forms use a hidden _token field for CSRF protection.</p>';

        expect($inspector->containsBakedCsrfToken($html))->toBeFalse();
    });

    it('allows an ordinary input with no csrf token', function (): void {
        $inspector = new PublicHtmlSafetyInspector;

        expect($inspector->containsBakedCsrfToken('<input type="text" name="email" value="">'))->toBeFalse();
    });

    it('is not treated as an authoring-surface leak, since a fragment response legitimately contains a real token', function (): void {
        $inspector = new PublicHtmlSafetyInspector;

        $html = '<form method="post"><input type="hidden" name="_token" value="abc123"></form>';

        expect($inspector->containsBakedCsrfToken($html))->toBeTrue()
            ->and($inspector->containsAuthoringSurface($html))->toBeFalse();
    });

    // capell-app's own established, already-shipped fix for this exact bug
    // class: an EMPTY placeholder token, hydrated client-side from a
    // separate, never-cached endpoint (see newsletter-form.blade.php,
    // shell.blade.php's <meta name="csrf-token" content="">, and
    // routes/web.php's security.csrf-token route). This pattern renders on
    // nearly every public marketing page today and must never be flagged —
    // doing so would make the entire marketing site HTML-cache-ineligible.
    it('does not flag empty csrf placeholders (the established client-hydrated pattern)', function (): void {
        $inspector = new PublicHtmlSafetyInspector;

        $html = '<input type="hidden" name="_token" value="" data-csrf-token-field /><meta name="csrf-token" content=""><script data-csrf=""></script>';

        expect($inspector->containsBakedCsrfToken($html))->toBeFalse();
    });

    it('does not flag the empty marketplace csrf input next to another populated form field', function (): void {
        $inspector = new PublicHtmlSafetyInspector;

        $html = '<input type="hidden" name="_token" value=""><input type="hidden" name="return_path" value="/checkout">';

        expect($inspector->containsBakedCsrfToken($html))->toBeFalse();
    });

    it('does not flag whitespace-only csrf placeholders', function (): void {
        $inspector = new PublicHtmlSafetyInspector;

        $html = '<input type="hidden" name="_token" value=" "><meta name="csrf-token" content=" "><script data-csrf=" "></script>';

        expect($inspector->containsBakedCsrfToken($html))->toBeFalse();
    });

    it('does not flag Livewire script configuration with an empty csrf value', function (): void {
        $inspector = new PublicHtmlSafetyInspector;

        $html = '<script>window.livewireScriptConfig = {"csrf":"","uri":"/livewire/update"};</script>';

        expect($inspector->containsBakedCsrfToken($html))->toBeFalse();
    });

    it('does not flag a multiline, Blade-formatted empty-value csrf placeholder', function (): void {
        $inspector = new PublicHtmlSafetyInspector;

        $html = <<<'HTML'
            <input
                type="hidden"
                name="_token"
                value=""
                data-csrf-token-field
            />
            HTML;

        expect($inspector->containsBakedCsrfToken($html))->toBeFalse();
    });

    it('does not flag a csrf input with no value attribute at all', function (): void {
        $inspector = new PublicHtmlSafetyInspector;

        expect($inspector->containsBakedCsrfToken('<input type="hidden" name="_token">'))->toBeFalse();
    });

    it('flags a real token regardless of attribute order', function (): void {
        $inspector = new PublicHtmlSafetyInspector;

        expect($inspector->containsBakedCsrfToken('<input value="abc123" type="hidden" name="_token">'))->toBeTrue()
            ->and($inspector->containsBakedCsrfToken('<input name="_token" value="abc123" type="hidden">'))->toBeTrue();
    });

    it('flags a multiline, Blade-formatted real token', function (): void {
        $inspector = new PublicHtmlSafetyInspector;

        $html = <<<'HTML'
            <input
                type="hidden"
                name="_token"
                value="abc123"
            />
            HTML;

        expect($inspector->containsBakedCsrfToken($html))->toBeTrue();
    });

    it('does not flag an entity-escaped csrf example inside a code sample', function (): void {
        $inspector = new PublicHtmlSafetyInspector;

        $html = '<pre><code>&lt;input type="hidden" name="_token" value="abc123"&gt;</code></pre>';

        expect($inspector->containsBakedCsrfToken($html))->toBeFalse();
    });

    it('does not flag a near-miss attribute name', function (): void {
        $inspector = new PublicHtmlSafetyInspector;

        expect($inspector->containsBakedCsrfToken('<input type="hidden" name="_tokenized" value="abc123">'))->toBeFalse();
    });
});

it('allows semantic agent islands but rejects authoring payloads and undeclared agent markers', function (): void {
    $inspector = new PublicHtmlSafetyInspector;
    expect($inspector->containsAuthoringSurface('<script type="application/ld+json" data-capell-agent-schema>{"@type":"Product","name":"Public product"}</script>'))->toBeFalse()
        ->and($inspector->containsAuthoringSurface('<script type="application/json" data-capell-agent-tools>{"capellAgentSchema":1,"tools":[]}</script>'))->toBeFalse()
        ->and($inspector->containsAuthoringSurface('<script type="application/json" data-capell-agent-tools>{"model_id":42}</script>'))->toBeTrue()
        ->and($inspector->containsAuthoringSurface('<script type="application/ld+json" data-capell-agent-schema>{"field_path":"secret"}</script>'))->toBeTrue()
        ->and($inspector->containsAuthoringSurface('<script data-capell-agent-admin>{}</script>'))->toBeTrue();
});

it('distinguishes runtime asset wiring from authoring state in diagnostic search matches', function (): void {
    $inspector = new PublicHtmlSafetyInspector;
    expect($inspector->containsAuthoringSurface('<div data-capell-widget-assets="example">Public widget</div>'))->toBeFalse()
        ->and($inspector->containsAuthoringSurface('<div data-capell-authoring="page:1" hidden>Editor</div>'))->toBeTrue();
});
