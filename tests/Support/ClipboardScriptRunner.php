<?php

declare(strict_types=1);

namespace Capell\Tests\Support;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Runs a copy button's Alpine expression in Node against a stand-in browser, so a test can
 * prove what the button does when the Clipboard API is present, refused or missing.
 */
final class ClipboardScriptRunner
{
    /**
     * @param  'missing'|'works'|'denied'  $clipboard  missing is a plain-HTTP host, where browsers leave navigator.clipboard undefined
     * @param  array<string, mixed>  $scope  Alpine-style variables the expression reads or assigns, such as $el
     * @return array{result: mixed, error: ?string, writeText: list<string>, execCommand: list<array{command: string, value: string, selected: bool}>, leftoverFields: int, scope: array<string, mixed>}
     *
     * @throws JsonException
     */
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

    public static function run(string $expression, string $clipboard, array $scope = []): array
    {
        $script = <<<'JS_WRAP'
        const [expression, clipboard, scopeJson] = process.argv.slice(1);
        const calls = { writeText: [], execCommand: [], fields: [] };
        const body = { children: [], appendChild(element) { this.children.push(element); } };
        globalThis.document = {
            body,
            createElement() {
                const field = { value: '', style: {}, selected: false, setAttribute() {}, select() { field.selected = true; }, remove() { body.children = body.children.filter((child) => child !== field); } };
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
            result = await new Function('scope', 'with (scope) { return (' + expression + '); }')(scope);
        } catch (thrown) {
            error = String(thrown);
        }
        delete scope.setTimeout;
        console.log(JSON.stringify({ result: result ?? null, error, writeText: calls.writeText, execCommand: calls.execCommand, leftoverFields: body.children.length, scope }));
        JS_WRAP;

        $process = new Process(['node', '--input-type=module', '-e', $script, $expression, $clipboard, json_encode((object) $scope, JSON_THROW_ON_ERROR)]);
        $process->setTimeout(30);
        $process->run();

        throw_unless($process->isSuccessful(), RuntimeException::class, 'Node could not run the copy expression: ' . $process->getErrorOutput());

        /** @var array{result: mixed, error: ?string, writeText: list<string>, execCommand: list<array{command: string, value: string, selected: bool}>, leftoverFields: int, scope: array<string, mixed>} $outcome */
        $outcome = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

        return $outcome;
    }
}
