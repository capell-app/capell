<?php

declare(strict_types=1);

namespace Capell\Tests\Support;

use DOMDocument;
use DOMElement;
use DOMXPath;
use JsonException;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Runs a copy button's Alpine expression in Node against a stand-in browser, so a test can
 * prove what the button does when the Clipboard API is present, refused or missing.
 */
final class ClipboardScriptRunner
{
    /** The first element an XPath query finds in rendered HTML, to read a copy button's Alpine attributes from. */
    public static function element(string $html, string $xpath): DOMElement
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $nodes = new DOMXPath($document)->query($xpath);
        $element = $nodes === false ? null : $nodes->item(0);

        throw_unless($element instanceof DOMElement, RuntimeException::class, 'No element matches ' . $xpath . '.');

        return $element;
    }

    /**
     * @param  'missing'|'works'|'denied'  $clipboard  missing is a plain-HTTP host, where browsers leave navigator.clipboard undefined
     * @param  array<string, mixed>  $scope  Alpine-style variables the expression reads or assigns, such as $el
     * @return array{result: mixed, error: ?string, writeText: list<string>, execCommand: list<array{command: string, value: string, selected: bool}>, leftoverFields: int, fieldStyles: list<array<string, string>>, focus: list<array{target: string, preventScroll: bool}>, focusReturned: bool, scope: array<string, mixed>}
     *
     * @throws JsonException
     */
    public static function run(string $expression, string $clipboard, array $scope = []): array
    {
        $script = <<<'JS_WRAP'
        const [expression, clipboard, scopeJson] = process.argv.slice(1);
        const calls = { writeText: [], execCommand: [], fields: [], focus: [] };
        // The copy button has focus when it is clicked, as it does for a keyboard user. Selecting the
        // hidden field takes focus, as it does in browsers, and removing a focused field leaves it on the body.
        const button = { focus(options) { calls.focus.push({ target: 'button', preventScroll: options?.preventScroll === true }); globalThis.document.activeElement = button; } };
        const body = { children: [], appendChild(element) { this.children.push(element); } };
        globalThis.document = {
            body,
            activeElement: button,
            createElement() {
                const field = { value: '', style: {}, selected: false, setAttribute() {}, focus(options) { calls.focus.push({ target: 'field', preventScroll: options?.preventScroll === true }); globalThis.document.activeElement = field; }, select() { field.selected = true; globalThis.document.activeElement = field; }, remove() { body.children = body.children.filter((child) => child !== field); if (globalThis.document.activeElement === field) { globalThis.document.activeElement = body; } } };
                calls.fields.push(field);
                return field;
            },
            execCommand(command) {
                const field = calls.fields.at(-1);
                calls.execCommand.push({ command, value: field?.value ?? '', selected: field?.selected ?? false });
                return true;
            },
        };
        const navigator = clipboard === 'missing' ? {} : { clipboard: { async writeText(text) { calls.writeText.push(text); if (clipboard === 'denied') { throw new Error('Write permission denied.'); } } } };
        globalThis.window = { navigator };
        Object.defineProperty(globalThis, 'navigator', { value: navigator, configurable: true });
        const scope = { ...JSON.parse(scopeJson), setTimeout() {} };
        let result = null;
        let error = null;
        try {
            // Like Alpine, read the handler as one expression, or as statements when it is not one.
            let handler;
            try {
                handler = new Function('scope', 'with (scope) { return (' + expression + '); }');
            } catch (syntax) {
                if (!(syntax instanceof SyntaxError)) { throw syntax; }
                handler = new Function('scope', 'with (scope) { ' + expression + ' }');
            }
            result = await handler(scope);
        } catch (thrown) {
            error = String(thrown);
        }
        delete scope.setTimeout;
        console.log(JSON.stringify({ result: result ?? null, error, writeText: calls.writeText, execCommand: calls.execCommand, leftoverFields: body.children.length, fieldStyles: calls.fields.map((field) => field.style), focus: calls.focus, focusReturned: globalThis.document.activeElement === button, scope }));
        JS_WRAP;

        $process = new Process(['node', '--input-type=module', '-e', $script, $expression, $clipboard, json_encode((object) $scope, JSON_THROW_ON_ERROR)]);
        $process->setTimeout(30);
        $process->run();

        throw_unless($process->isSuccessful(), RuntimeException::class, 'Node could not run the copy expression: ' . $process->getErrorOutput());

        /** @var array{result: mixed, error: ?string, writeText: list<string>, execCommand: list<array{command: string, value: string, selected: bool}>, leftoverFields: int, fieldStyles: list<array<string, string>>, focus: list<array{target: string, preventScroll: bool}>, focusReturned: bool, scope: array<string, mixed>} $outcome */
        $outcome = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

        return $outcome;
    }
}
