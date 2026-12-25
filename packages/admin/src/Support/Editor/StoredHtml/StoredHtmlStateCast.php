<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Editor\StoredHtml;

use Filament\Forms\Components\RichEditor\StateCasts\RichEditorStateCast;
use Illuminate\Contracts\Support\Htmlable;
use Override;

/**
 * Where every text box reads stored HTML and hands it back. What is read always
 * fits the editor's rules, and text saved untouched is the text that was stored.
 */
final class StoredHtmlStateCast extends RichEditorStateCast
{
    /** @return array<string, mixed> */
    #[Override]
    public function set(mixed $state): array
    {
        if ($state instanceof Htmlable) {
            $state = $state->toHtml();
        }

        if (! is_string($state) || json_validate($state)) {
            return StoredHtmlDocument::fit(parent::set($state));
        }

        // PHP's HTML reader puts text that starts a page in a paragraph of its own, unless something is around it.
        $document = StoredHtmlDocument::fit(parent::set('<div>' . $state . '</div>'));

        if ($this->richEditor->isJson()) {
            return $document;
        }

        return StoredHtmlDocument::remember($document, $state, $this->html($document));
    }

    /** @return string|array<string, mixed> */
    #[Override]
    public function get(mixed $state): string|array
    {
        if (! is_array($state)) {
            return parent::get($state);
        }

        if ($this->richEditor->isJson()) {
            return parent::get(StoredHtmlDocument::loosen($state));
        }

        $html = $this->html($state);

        return StoredHtmlDocument::recall($state, $html) ?? $html;
    }

    /** @param  array<string, mixed>  $document */
    private function html(array $document): string
    {
        $html = parent::get(StoredHtmlDocument::loosen($document));

        return is_string($html) ? StoredHtmlDocument::placeCaptions($html) : '';
    }
}
