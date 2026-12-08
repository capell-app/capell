<?php

declare(strict_types=1);

namespace Capell\Core\Support\Browser;

/**
 * Builds the Alpine expression a copy button runs.
 *
 * Browsers only offer navigator.clipboard on secure origins, so on a plain-HTTP host such as
 * a local *.test site a bare navigator.clipboard.writeText() throws and the button does nothing.
 * The expression uses the Clipboard API when it exists and otherwise copies through a hidden,
 * selected text field. It always resolves to whether the text was copied and never rejects,
 * so a caller can show its "Copied" state only on success.
 */
final class ClipboardScript
{
    /** The copy function; kept on one logical line so it can sit inside any HTML attribute. */
    private const string COPY_FUNCTION = <<<'JS'
        ((text) => { const fallback = () => { const field = document.createElement('textarea'); field.value = text; field.setAttribute('readonly', ''); field.style.position = 'fixed'; field.style.opacity = '0'; document.body.appendChild(field); field.select(); try { return document.execCommand('copy'); } catch { return false; } finally { field.remove(); } }; return window.navigator.clipboard ? window.navigator.clipboard.writeText(text).then(() => true, fallback) : Promise.resolve(fallback()); })
        JS;

    /**
     * @param  string  $textExpression  A JavaScript expression for the text to copy, such as `$el.dataset.command`.
     * @return string An expression that resolves to true once copied, or false when the browser refused.
     */
    public static function copy(string $textExpression): string
    {
        return self::COPY_FUNCTION . '(' . $textExpression . ')';
    }
}
