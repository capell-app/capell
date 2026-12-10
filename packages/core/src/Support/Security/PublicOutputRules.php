<?php

declare(strict_types=1);

namespace Capell\Core\Support\Security;

use Symfony\Component\Finder\Finder;

/**
 * Checks a theme or widget package's public Blade views against the four public-output rules in
 * docs/frontend/public-output-rules.md. Public pages are cached and served to every visitor, so their
 * views must not carry editing controls, record identifiers, database work or diagnostics.
 *
 * Views count as public as PublicBladeSourceScanner decides: everything under resources/views except
 * admin directories.
 */
final class PublicOutputRules
{
    public const string DOCS_URL = 'https://docs.capell.app/core/frontend/public-output-rules/';

    /** Echo of a record key: {{ $page->id }}, {!! $item->getKey() !!}, {{ $site->uuid }}. */
    private const string RECORD_KEY_ECHO = '/(\{\{|\{!!)[^}]*->\s*(?:(?:id|uuid)\b|getKey\s*\(\s*\))[^}]*(\}\}|!!\})/';

    /**
     * Literal fragments per rule. Matching is case-sensitive and on the raw view source.
     *
     * @var array<string, list<string>>
     */
    private const array PATTERNS = [
        // Markers the frontend authoring layer adds for signed-in editors. Livewire itself (wire:navigate,
        // wire:ignore, a public form component) is allowed: it is how themes embed public interactive parts.
        'editing-controls' => [
            'data-capell-authoring',
            'data-capell-editable',
            'data-capell-editor',
            'data-field-path',
            'data-model-id',
            'data-permission',
            'authoring/regions',
            'CapellFrontendAuthoring',
            'capell-frontend-authoring',
            'x-filament',
            'filament::',
        ],
        'record-details' => [
            'recordKey',
            'edit_url',
            'signed-editor',
            'signed_editor',
            'signedRoute(',
            'temporarySignedRoute(',
            "route('filament.",
            '@can(',
            '->can(',
        ],
        'queries' => [
            'DB::',
            'Cache::',
            'loadMissing(',
            '->load(',
        ],
        'diagnostics' => [
            '@dump',
            '@dd',
        ],
    ];

    /**
     * Debug functions, matched as calls that are not methods or part of a longer name.
     *
     * @var list<string>
     */
    private const array DEBUG_FUNCTIONS = ['dump', 'dd', 'var_dump', 'print_r', 'var_export', 'debug_backtrace', 'phpinfo'];

    /**
     * Secret names, matched as whole names so a publishable key such as maps_api_key passes.
     *
     * @var list<string>
     */
    private const array SECRET_NAMES = ['client_secret', 'webhook_secret', 'private_key', 'api_key'];

    /** A static query on a model class; helper classes such as Arr and Collection are not models. */
    private const string MODEL_QUERY = '/(?<!\w)(?!(?:Arr|Str|Collection|Number|Js|Lang|Date|Carbon)::)[A-Z]\w*::(query|where|find|all)\s*\(/';

    /** @var array<string, string> */
    private const array LABELS = [
        'editing-controls' => 'No editing controls in public views',
        'record-details' => 'No record IDs, permissions, secrets or signed admin URLs in public views',
        'queries' => 'No database queries, lazy loads or cache calls in public views',
        'diagnostics' => 'No diagnostics or debug output in public views',
    ];

    /**
     * Each rule with the views that break it, in rule order.
     *
     * @return list<array{id: string, label: string, violations: list<string>}>
     */
    public function check(string $packageRoot): array
    {
        $violations = array_fill_keys(array_keys(self::PATTERNS), []);

        foreach ($this->publicViews($packageRoot) as $relativePath => $contents) {
            $source = $this->withoutBladeComments($contents);

            foreach (self::PATTERNS as $rule => $patterns) {
                foreach ($patterns as $pattern) {
                    if ($this->contains($source, $pattern)) {
                        $violations[$rule][] = $relativePath . ' contains ' . $pattern;
                    }
                }
            }

            if (preg_match(self::RECORD_KEY_ECHO, $source, $match) === 1) {
                $violations['record-details'][] = $relativePath . ' prints a record key: ' . $match[0];
            }

            foreach (self::DEBUG_FUNCTIONS as $function) {
                if (preg_match('/(?<![\w>$:@])' . $function . '\s*\(/', $source) === 1) {
                    $violations['diagnostics'][] = $relativePath . ' calls ' . $function;
                }
            }

            foreach (self::SECRET_NAMES as $name) {
                if (preg_match('/(?<!\w)' . $name . '(?!\w)/', $source) === 1) {
                    $violations['record-details'][] = $relativePath . ' contains ' . $name;
                }
            }

            if (preg_match(self::MODEL_QUERY, $source, $match) === 1) {
                $violations['queries'][] = $relativePath . ' contains ::' . $match[1] . '(';
            }

            // The cache() helper is lower case and is a call, not the word in prose or part of a longer name.
            if (preg_match('/(?<![\w>$:\\\\])cache\(/', $source) === 1) {
                $violations['queries'][] = $relativePath . ' contains cache()';
            }
        }

        $results = [];

        foreach (self::LABELS as $rule => $label) {
            $ruleViolations = array_values(array_unique($violations[$rule]));
            sort($ruleViolations);
            $results[] = ['id' => $rule, 'label' => $label, 'violations' => $ruleViolations];
        }

        return $results;
    }

    /**
     * Every violation across the four rules, as `<rule>: <view> contains <pattern>`.
     *
     * @return list<string>
     */
    public function violations(string $packageRoot): array
    {
        $all = [];

        foreach ($this->check($packageRoot) as $rule) {
            foreach ($rule['violations'] as $violation) {
                $all[] = $rule['id'] . ': ' . $violation;
            }
        }

        return $all;
    }

    /** @return iterable<string, string> */
    private function publicViews(string $packageRoot): iterable
    {
        $viewsPath = rtrim($packageRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'resources' . DIRECTORY_SEPARATOR . 'views';

        if (! is_dir($viewsPath)) {
            return;
        }

        $scanner = new PublicBladeSourceScanner;

        foreach ((new Finder)->files()->in($viewsPath)->name('*.blade.php')->sortByName() as $file) {
            $relativePath = 'resources/views/' . str_replace(DIRECTORY_SEPARATOR, '/', $file->getRelativePathname());

            if ($scanner->isPublicView($relativePath)) {
                yield $relativePath => $file->getContents();
            }
        }
    }

    private function withoutBladeComments(string $contents): string
    {
        return (string) preg_replace('/\{\{--.*?--\}\}/s', '', $contents);
    }

    private function contains(string $source, string $pattern): bool
    {
        return str_contains($source, $pattern);
    }
}
