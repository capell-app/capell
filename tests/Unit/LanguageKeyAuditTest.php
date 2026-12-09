<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

/**
 * @return array{unused: list<string>, external_only: list<string>, families: list<string>}
 */
function runLanguageKeyAudit(): array
{
    $base = sys_get_temp_dir() . '/capell-lang-audit-' . bin2hex(random_bytes(4));
    File::ensureDirectoryExists($base . '/packages/demo/resources/lang/en');
    File::ensureDirectoryExists($base . '/packages/demo/src');
    File::ensureDirectoryExists($base . '/packages/core/resources/lang/en');
    File::ensureDirectoryExists($base . '/external/src');
    File::ensureDirectoryExists($base . '/external/bootstrap/cache');

    File::put($base . '/external/capell.json', '{"theme": {"labelKey": "capell-demo::g.manifest_label"}}');
    File::put($base . '/external/bootstrap/cache/manifests.php', "<?php return ['capell-demo::g.cache_only'];");

    File::put($base . '/packages/demo/resources/lang/en/g.php', <<<'PHP'
        <?php

        return [
            'called' => 'Called',
            'plain' => 'Plain string',
            'fam' => ['a' => 'A', 'b' => 'B'],
            'interp' => ['x' => 'X'],
            'tpl' => ['one' => ['label' => 'One']],
            'ext' => 'Used by another checkout',
            'dead' => 'Nothing uses this',
            'reason_direct' => 'Stem key one',
            'reason_dependency' => 'Stem key two',
            'outside_one' => 'Stem outside a call',
            'manifest_label' => 'Used only by a capell.json manifest',
            'cache_only' => 'Used only by generated bootstrap cache',
        ];
        PHP);

    File::put($base . '/packages/core/resources/lang/en/h.php', <<<'PHP'
        <?php

        return [
            'bare' => 'Used as capell::h.bare',
            'bare_dead' => 'Nothing uses this',
        ];
        PHP);

    File::put($base . '/packages/demo/src/Uses.php', <<<'PHP'
        <?php

        $a = __('capell-demo::g.called');
        $b = ['label' => 'capell-demo::g.plain'];
        $c = __('capell-demo::g.fam.' . $key);
        $d = __("capell-demo::g.interp.{$key}");
        $e = sprintf('capell-demo::g.tpl.%s.label', $key);
        $f = __('capell::h.bare');
        $g = __(
            'capell-demo::g.reason_' . $code,
        );
        $h = ['label' => 'capell-demo::g.outside_' . $code];
        PHP);

    File::put($base . '/external/src/Uses.php', <<<'PHP'
        <?php

        $a = 'capell-demo::g.ext';
        PHP);

    $process = new Process(
        ['bash', dirname(__DIR__, 2) . '/scripts/audit-language-keys.sh', '--root=packages', '--external-root=external', '--format=json'],
        $base,
    );
    $process->mustRun();

    File::deleteDirectory($base);

    /** @var array{unused: list<array{key: string}>, external_only: list<string>, dynamic_families: list<string>} $report */
    $report = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

    return [
        'unused' => array_column($report['unused'], 'key'),
        'external_only' => $report['external_only'],
        'families' => $report['dynamic_families'],
    ];
}

it('counts plain strings, runtime-built prefixes and other checkouts as using a key, so only dead keys are reported unused', function (): void {
    $report = runLanguageKeyAudit();

    expect($report['unused'])->toBe(['capell-core::h.bare_dead', 'capell-demo::g.cache_only', 'capell-demo::g.dead'])
        ->and($report['external_only'])->toBe(['capell-demo::g.ext', 'capell-demo::g.manifest_label'])
        // A multi-line __() call is the dynamic-call rule's case; the plain stem rule alone covers the key built outside __().
        ->and($report['families'])->toContain('capell-demo::g.reason_*');
});
