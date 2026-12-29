<?php

declare(strict_types=1);

use Capell\Core\Enums\ContentStructure;
use Capell\Frontend\Actions\RenderContentAction;
use Capell\Frontend\Contracts\HtmlMinifier;

describe('RenderContentAction', function (): void {
    it('returns empty string for null content', function (): void {
        expect(RenderContentAction::run(null))->toBe('');
    });

    it('returns empty array for null content with asArray', function (): void {
        expect(RenderContentAction::run(null, null, [], false, false, true))->toBeArray()->toBeEmpty();
    });

    it('renders HTML content', function (): void {
        $html = '<div>Test</div>';
        expect(RenderContentAction::run($html))->toBe('<div>Test</div>');
    });

    it('renders HTML content with decodeEntities', function (): void {
        $html = '<div>&amp; &lt; &gt; &quot; &#39;</div>';
        $expected = '<div>& < > " \'</div>';
        $actual = RenderContentAction::run($html, null, [], false, true);
        expect($actual)->toBe($expected);
    });

    it('renders HTML content with stripTags', function (): void {
        $html = '<div>Test <span>Inner</span></div>';
        $actual = RenderContentAction::run($html, null, [], true);
        expect($actual)->toBe('Test Inner');
    });

    it('draws text as text on a page that was switched to blocks and not saved since', function (): void {
        expect(RenderContentAction::run('<p>Opening hours</p>', ContentStructure::Blocks))->toBe('<p>Opening hours</p>');
    });

    it('never prints stored blocks as code on a page that was switched to HTML and not saved since', function (): void {
        $stored = json_encode([['type' => 'content', 'data' => ['content' => '<p>Opening hours</p>', '__capell' => ['instance_id' => 'private']]]], JSON_THROW_ON_ERROR);

        expect(RenderContentAction::run($stored, ContentStructure::Html))->not->toContain('instance_id')->not->toContain('"type"');
    });

    it('prints nothing for a page whose blocks were all taken away before it was switched to HTML', function (): void {
        expect(RenderContentAction::run('[]', ContentStructure::Html))->toBe('');
    });

    it('leaves text that only looks like a list alone', function (): void {
        expect(RenderContentAction::run('[{"name": "an example in a manual"}]', ContentStructure::Html))->toContain('an example in a manual');
    });

    it('uses the configured html minifier contract when enabled', function (): void {
        app()->instance(HtmlMinifier::class, new class implements HtmlMinifier
        {
            public function minify(string $html): string
            {
                return 'minified:' . $html;
            }
        });

        expect(RenderContentAction::run('<div>Test</div>'))->toBe('minified:<div>Test</div>');
    });
});
