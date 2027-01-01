<?php

declare(strict_types=1);

use Capell\Admin\Providers\AdminServiceProvider;
use Capell\Core\Providers\CapellServiceProvider;
use Capell\Core\Support\Extensions\CapellExtensionApi;
use Capell\Frontend\Providers\FrontendServiceProvider;
use Capell\Marketplace\Providers\MarketplaceServiceProvider;
use Capell\Tests\Support\CommandFixture;
use Capell\Tests\Support\ScriptFixture;
use Composer\Semver\Semver;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

it('defines the public v1 split package release contract', function (): void {
    $root = dirname(__DIR__, 2);
    /** @var list<array{name: string, path: string}> $splitPackages */
    $splitPackages = json_decode(
        file_get_contents($root . '/config/release-packages.json'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );

    expect(array_column($splitPackages, 'name'))->toBe([
        'capell-app/core', 'capell-app/admin', 'capell-app/frontend', 'capell-app/marketplace',
    ]);

    foreach ($splitPackages as $definition) {
        $splitPackage = basename((string) $definition['path']);
        $manifest = json_decode(
            file_get_contents($root . '/packages/' . $splitPackage . '/composer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        expect($manifest['name'])->toBe('capell-app/' . $splitPackage)
            ->and($manifest['extra']['branch-alias']['dev-main'] ?? null)->toBe('1.x-dev');

        $capellManifest = json_decode(
            file_get_contents($root . '/packages/' . $splitPackage . '/capell.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        expect(Semver::satisfies(
            CapellExtensionApi::CURRENT_VERSION,
            (string) ($capellManifest['capellApiVersion'] ?? ''),
        ))->toBeTrue(sprintf(
            '%s must support Capell extension API %s before its split artifact can be published.',
            $manifest['name'],
            CapellExtensionApi::CURRENT_VERSION,
        ));
    }

    $marketplaceManifest = json_decode(
        file_get_contents($root . '/packages/marketplace/composer.json'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );

    $coreManifest = json_decode(
        file_get_contents($root . '/packages/core/composer.json'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );

    // Siblings stay on the public v1 line. The floor within it may be a patch release: the sibling floor check
    // raises it to the first release that contains every sibling class the package uses.
    $v1SiblingFloor = '/^\^1\.\d+(\.\d+)?$/';

    expect($coreManifest['require']['spatie/laravel-settings'])->toBe('^3.0')
        ->and($marketplaceManifest['require']['capell-app/admin'])->toMatch($v1SiblingFloor)
        ->and($marketplaceManifest['require']['capell-app/core'])->toMatch($v1SiblingFloor);

    foreach (['admin', 'frontend'] as $foundationPackage) {
        $manifest = json_decode(
            file_get_contents($root . '/packages/' . $foundationPackage . '/composer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        expect($manifest['require']['capell-app/core'])->toMatch($v1SiblingFloor);
    }

    $descriptions = collect($splitPackages)
        ->mapWithKeys(function (array $definition) use ($root): array {
            $splitPackage = basename((string) $definition['path']);
            $composer = json_decode(
                file_get_contents($root . '/packages/' . $splitPackage . '/composer.json'),
                true,
                512,
                JSON_THROW_ON_ERROR,
            );

            return [$composer['name'] => $composer['description'] ?? null];
        });

    // Packagist prints this text on each package's page.
    foreach ($descriptions as $package => $description) {
        expect(trim((string) $description))->not->toBe('', $package);
    }

    $frontendCapellManifest = json_decode(
        file_get_contents($root . '/packages/frontend/capell.json'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );

    expect($frontendCapellManifest['commands']['install'] ?? null)->toBe('capell:frontend-install');

});

it('gates publication on the approved plan and runs the reusable smoke after publication', function (): void {
    $root = dirname(__DIR__, 2);
    /** @var array<string, mixed> $workflow */
    $workflow = Yaml::parseFile($root . '/.github/workflows/split-monorepo.yml');
    expect(array_keys($workflow['on']))->toBe(['workflow_dispatch'])
        ->and($workflow['permissions'])->toBe(['contents' => 'read'])
        ->and($workflow['jobs']['publish']['permissions'])->toBe(['actions' => 'read', 'contents' => 'write'])
        ->and($workflow['jobs']['publish']['needs'])->toBe('prepare-plan')
        ->and($workflow['jobs']['public-release-smoke'])->toMatchArray([
            'needs' => 'publish', 'uses' => './.github/workflows/public-release-smoke.yml',
            'with' => ['plan_path' => 'release-plan.json', 'plan_artifact' => 'approved-release-plan'],
        ]);
    foreach ($workflow['jobs'] as $name => $job) {
        if ($name !== 'publish') {
            expect($job['permissions'] ?? $workflow['permissions'])->toBe(['contents' => 'read']);
        }
    }

    $steps = array_column($workflow['jobs']['publish']['steps'], null, 'name');
    expect($steps['Create split repository token']['with'])->toMatchArray([
        'permission-contents' => 'write', 'permission-workflows' => 'write',
        'repositories' => 'admin,core,frontend,marketplace',
    ]);
    /** @var array<string, mixed> $smoke */
    $smoke = Yaml::parseFile($root . '/.github/workflows/public-release-smoke.yml');
    expect(array_keys($smoke['on']))->toBe(['workflow_call'])
        ->and($smoke['on']['workflow_call']['secrets']['ACCESS_TOKEN']['required'])->toBeTrue()
        ->and($smoke['jobs'])->toHaveKey('n-minus-one-upgrade');
});

it('accepts only workspace-relative release plans before staging them for approval', function (string $path, bool $accepted): void {
    $fixture = new CommandFixture;
    $source = str_repeat('a', 40);
    $workflowSha = str_repeat('b', 40);
    $plan = ['approved' => true, 'source' => ['commit' => $source]];
    $fixture->files->write('release-plan.json', json_encode($plan, JSON_THROW_ON_ERROR));
    $fixture->files->write('staged/.keep', '');
    $fixture->fake('php');
    $fixture->files->write('bin/git', <<<'SH'
        #!/bin/sh
        printf '{"command":"git","cwd":"%s","arguments":["%s","%s","%s","%s"]}\n' "$PWD" "$1" "$2" "$3" "$4" >> "$COMMAND_FIXTURE_LOG"
        [ "$*" = "merge-base --is-ancestor aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb" ] || exit 99
        exit 0
        SH);
    chmod($fixture->files->root . '/bin/git', 0755);
    /** @var array<string, mixed> $workflow */
    $workflow = Yaml::parseFile(dirname(__DIR__, 2) . '/.github/workflows/split-monorepo.yml');
    $steps = array_column($workflow['jobs']['prepare-plan']['steps'], null, 'name');
    try {
        $process = $fixture->run(['bash', '-e', '-c', $steps['Validate committed release plan']['run']], [
            'PLAN_PATH' => $path, 'GITHUB_WORKSPACE' => $fixture->files->root, 'RUNNER_TEMP' => $fixture->files->root . '/staged',
            'RELEASE_WORKFLOW_SHA' => $workflowSha,
        ]);
        expect($process->getExitCode() === 0)->toBe($accepted, $process->getErrorOutput());
        if ($accepted) {
            expect(json_decode((string) file_get_contents($fixture->files->root . '/staged/release-plan.json'), true, flags: JSON_THROW_ON_ERROR))->toBe($plan)
                ->and(array_column($fixture->calls('git'), 'arguments'))->toBe([
                    ['merge-base', '--is-ancestor', $source, $workflowSha],
                ]);
        } else {
            expect($fixture->files->root . '/staged/release-plan.json')->not->toBeFile()
                ->and($fixture->calls('php'))->toBe([])
                ->and($fixture->calls('git'))->toBe([]);
        }
    } finally {
        $fixture->close();
    }
})->with([
    ['release-plan.json', true], ['', false], ['/release-plan.json', false],
    ['../release-plan.json', false], ['./release-plan.json', false],
]);

it('splits only catalogue packages and removes tags already published when a later split fails', function (): void {
    $fixture = new CommandFixture;
    $fixture->files->copy('scripts/local-split-packages.sh');
    $fixture->files->copy('config/release-packages.json');
    foreach (['core', 'admin'] as $package) {
        $fixture->files->write('packages/' . $package . '/composer.json', '{}');
    }

    $fixture->fake('git', 'if (in_array("subtree", $argv, true)) { echo "split-result"; }');
    // The boundary fails the second split; no repository or remote is touched.
    $fixture->files->write('bin/git-failure', <<<'BASH'
        #!/usr/bin/env bash
        if [[ "$*" == *'subtree split --prefix packages/admin'* ]]; then
            exit 19
        fi
        exec "$(dirname "$0")/git-recorder" "$@"
        BASH);
    rename($fixture->files->root . '/bin/git', $fixture->files->root . '/bin/git-recorder');
    rename($fixture->files->root . '/bin/git-failure', $fixture->files->root . '/bin/git');
    chmod($fixture->files->root . '/bin/git', 0755);
    try {
        $process = $fixture->run(['bash', 'scripts/local-split-packages.sh', '--tag', 'v1.2.3', '--package', 'core', '--package', 'admin', '--remote-template', 'fixture://%s']);
        expect($process->getExitCode())->toBe(19)
            ->and(array_column($fixture->calls('git-recorder'), 'arguments'))->toContain(
                ['push', 'fixture://core', 'split-result:refs/heads/main'],
                ['push', 'fixture://core', 'split-result:refs/tags/v1.2.3'],
                ['push', 'fixture://core', ':refs/tags/v1.2.3'],
            );
    } finally {
        $fixture->close();
    }
});

it('runs the release validator without a Laravel bootstrap', function (bool $valid): void {
    $root = dirname(__DIR__, 2);
    $fixture = new ScriptFixture;
    $source = str_repeat('a', 40);
    $tree = new Process(['git', 'rev-parse', 'HEAD:packages/core'], $root);
    $tree->mustRun();

    $entry = [
        'name' => 'capell-app/core', 'path' => 'packages/core', 'repository' => 'capell-app/core',
        'version' => '1.0.0', 'previous_version' => null, 'source_commit' => $source,
        'subtree_hash' => trim($tree->getOutput()), 'direct_capell_dependencies' => [],
        'resolved_minimum_versions' => [], 'maturity' => 'stable',
    ];
    $plan = [
        'schema_version' => 1, 'source' => ['commit' => $valid ? $source : 'main'],
        'inventory' => [['name' => $entry['name'], 'path' => $entry['path'], 'repository' => $entry['repository'], 'version' => $entry['version']]],
        'ledger' => [$entry],
        'packages' => [[
            ...$entry, 'split_repository' => $entry['repository'], 'current_version' => null,
            'proposed_version' => '1.0.0', 'source_tag' => 'core/v1.0.0', 'release_type' => 'baseline',
            'publication_state' => 'pending', 'tag_sha' => null, 'reason' => 'Initial release.',
        ]],
        'dependency_order' => [$entry['name']],
    ];

    try {
        $fixture->write('plan.json', json_encode($plan, JSON_THROW_ON_ERROR));
        $process = new Process([PHP_BINARY, '-n', $root . '/scripts/release.php', 'validate', $fixture->root . '/plan.json'], $root);
        $process->run();

        expect($process->getExitCode())->toBe($valid ? 0 : 1, $process->getErrorOutput())
            ->and($process->getOutput() . $process->getErrorOutput())
            ->toContain($valid ? 'Plan is valid.' : 'Source commit must be an exact SHA.');
    } finally {
        $fixture->close();
    }
})->with(['valid plan' => true, 'unresolved source ref' => false]);

it('reads public Packagist package slugs from the Packagist catalogue', function (): void {
    $root = dirname(__DIR__, 2);
    $catalogue = json_decode(
        file_get_contents($root . '/config/packagist-packages.json'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );
    $temporary = sys_get_temp_dir() . '/capell-packagist-test-' . bin2hex(random_bytes(8));
    mkdir($temporary, 0700, true);
    file_put_contents($temporary . '/curl', "#!/usr/bin/env bash\nprintf '404'\n");
    chmod($temporary . '/curl', 0700);

    $output = [];
    $exitCode = 1;

    try {
        exec(sprintf(
            'PATH=%s bash %s --dry-run 2>&1',
            escapeshellarg($temporary . ':' . getenv('PATH')),
            escapeshellarg($root . '/scripts/create-packagist-packages.sh'),
        ), $output, $exitCode);
    } finally {
        unlink($temporary . '/curl');
        rmdir($temporary);
    }

    $result = implode(PHP_EOL, $output);

    expect($exitCode)->toBe(0)
        ->and($catalogue['packages'])->toBe([
            'capell',
            'core',
            'admin',
            'frontend',
            'marketplace',
            'block-library',
            'filament-peek',
            'html-cache',
            'layout-builder',
            'media-library',
            'navigation',
            'site-stats',
            'theme-foundation',
            'theme-liquid-glass',
            'welcome-tour',
        ])
        ->and($result)->toContain('Create capell-app/core')
        ->toContain('Create capell-app/admin')
        ->toContain('Create capell-app/frontend')
        ->toContain('Create capell-app/marketplace')
        ->toContain('Create capell-app/capell')
        ->toContain('Create capell-app/block-library')
        ->toContain('Create capell-app/filament-peek')
        ->toContain('Create capell-app/html-cache')
        ->toContain('Create capell-app/layout-builder')
        ->toContain('Create capell-app/media-library')
        ->toContain('Create capell-app/navigation')
        ->toContain('Create capell-app/site-stats')
        ->toContain('Create capell-app/theme-foundation')
        ->toContain('Create capell-app/theme-liquid-glass')
        ->toContain('Create capell-app/welcome-tour')
        ->not->toContain('Create capell-app/password-policy')
        ->not->toContain('Create capell-app/publishing-studio')
        ->not->toContain('Array to string conversion')
        ->not->toContain('capell-app/Array');
});

it('defines the MIT root package as the aggregate of the public foundation', function (): void {
    $root = dirname(__DIR__, 2);
    $manifest = json_decode(
        file_get_contents($root . '/composer.json'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );

    expect($manifest['name'])->toBe('capell-app/capell')
        ->and($manifest['license'])->toBe('MIT')
        ->and($manifest['replace'])->toBe([
            'capell-app/admin' => 'self.version',
            'capell-app/core' => 'self.version',
            'capell-app/frontend' => 'self.version',
            'capell-app/marketplace' => 'self.version',
        ])
        ->and($manifest['autoload']['psr-4'])->toHaveKeys([
            'Capell\\Admin\\',
            'Capell\\Core\\',
            'Capell\\Frontend\\',
            'Capell\\Marketplace\\',
        ])
        ->and($manifest['extra']['laravel']['providers'])->toContain(
            CapellServiceProvider::class,
            AdminServiceProvider::class,
            FrontendServiceProvider::class,
            MarketplaceServiceProvider::class,
        );
});

it('tells Composer that the retired web installer cannot be installed beside Capell', function (): void {
    $root = dirname(__DIR__, 2);

    foreach (['composer.json', 'packages/core/composer.json'] as $manifestPath) {
        $manifest = json_decode(file_get_contents($root . '/' . $manifestPath), true, 512, JSON_THROW_ON_ERROR);

        expect($manifest['conflict'] ?? [])->toHaveKey('capell-app/installer', '*');
    }
});

it('keeps out the Navigation releases that would replace a menu somebody saved', function (): void {
    $root = dirname(__DIR__, 2);

    foreach (['composer.json', 'packages/core/composer.json'] as $manifestPath) {
        $manifest = json_decode(file_get_contents($root . '/' . $manifestPath), true, 512, JSON_THROW_ON_ERROR);
        $refused = $manifest['conflict']['capell-app/navigation'] ?? '';

        expect(Semver::satisfiedBy(['1.0.1', '1.0.64', '1.0.65', '1.1.0'], $refused))->toBe(['1.0.1', '1.0.64']);
    }
});

it('keeps out the Theme Foundation releases that print the stand-in for the business name or show no logo from the library', function (string $path): void {
    $manifest = json_decode(file_get_contents(dirname(__DIR__, 2) . $path), true, 512, JSON_THROW_ON_ERROR);
    $refused = $manifest['conflict']['capell-app/theme-foundation'] ?? '';

    expect($refused)->not->toBe('')
        ->and(Semver::satisfiedBy(['1.0.1', '1.0.65', '1.0.66', '1.0.67', '1.1.0'], $refused))->toBe(['1.0.1', '1.0.65', '1.0.66']);
})->with(['the package' => '/packages/core/composer.json', 'the full library' => '/composer.json']);

it('keeps out the Livewire releases that let a stranger run code on the site', function (string $path): void {
    $manifest = json_decode(file_get_contents(dirname(__DIR__, 2) . $path), true, 512, JSON_THROW_ON_ERROR);
    $refused = $manifest['conflict']['livewire/livewire'] ?? '';

    expect($refused)->not->toBe('')
        ->and(Semver::satisfiedBy(['3.8.15', '4.0.0', '4.3.1', '4.3.2', '4.4.9', '4.4.13', '4.4.14', '4.5.0'], $refused))->toBe(['4.3.2', '4.4.9', '4.4.13']);
})->with([
    'Core, also without the public site' => '/packages/core/composer.json',
    'the public site' => '/packages/frontend/composer.json',
    'the full library' => '/composer.json',
]);

it('keeps Admin and Marketplace from staying behind when Core moves on', function (): void {
    $manifest = json_decode(file_get_contents(dirname(__DIR__, 2) . '/packages/core/composer.json'), true, 512, JSON_THROW_ON_ERROR);

    $tooOld = [
        // Up to 1.0.100 its uninstall dialog says that removing the package deletes the data, which Core no longer does.
        'capell-app/admin' => ['1.0.1', '1.0.99', '1.0.100'],
        'capell-app/marketplace' => ['1.0.1', '1.0.99'],
    ];

    foreach ($tooOld as $package => $versions) {
        $refused = $manifest['conflict'][$package] ?? '';

        expect($refused)->not->toBe('', $package)
            ->and(Semver::satisfiedBy(['1.0.1', '1.0.99', '1.0.100', '1.0.101', '1.1.0'], $refused))->toBe($versions);
    }
});

// Up to 1.0.69 it puts the live words over what a workspace already says about a page, without asking.
it('keeps out the Publishing Studio releases that can lose words of a page', function (string $path): void {
    $manifest = json_decode(file_get_contents(dirname(__DIR__, 2) . $path), true, 512, JSON_THROW_ON_ERROR);
    $refused = $manifest['conflict']['capell-app/publishing-studio'] ?? '';

    expect($refused)->not->toBe('')
        ->and(Semver::satisfiedBy(['1.0.1', '1.0.69', '1.0.70', '1.1.0'], $refused))->toBe(['1.0.1', '1.0.69']);
})->with(['the package' => '/packages/admin/composer.json', 'the full library' => '/composer.json']);

it('tells an owner to update Core together with the packages released beside it', function (): void {
    $root = dirname(__DIR__, 2);
    $texts = Finder::create()->files()->in([$root . '/docs', $root . '/packages'])
        ->exclude(['node_modules', 'tests', 'vendor'])
        ->name(['*.blade.php', '*.md', '*.php', '*.stub'])
        ->append([$root . '/README.md']);
    $alone = [];
    $together = 0;

    foreach ($texts as $text) {
        $path = $text->getPathname();

        foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $number => $line) {
            if (! str_contains($line, 'composer update')) {
                continue;
            }

            $command = explode('composer update', $line, 2)[1];
            $together += str_contains($command, "'capell-app/*'") ? 1 : 0;

            if (str_contains($command, 'capell-app/core')) {
                $alone[] = sprintf('%s:%d', substr($path, strlen($root) + 1), $number + 1);
            }
        }
    }

    expect($alone)->toBe([])
        ->and($together)->toBeGreaterThan(0);
});

it('documents the verified dual installation paths without exposing a real credential', function (): void {
    $root = dirname(__DIR__, 2);
    $readme = file_get_contents($root . '/README.md');
    $installMatrix = file_get_contents($root . '/docs/getting-started/install-matrix.md');

    expect($readme)->toContain("composer require capell-app/capell\nphp artisan capell:install\n")
        ->toContain('short-lived credential')
        ->toContain('docs/getting-started/install-matrix.md#paid-package-access')
        ->not->toMatch('/capell_membership_[A-Za-z0-9]{20,}/')
        ->and($installMatrix)->toContain('https://capell.app/composer')
        ->toContain('capell:site-spec-import')
        ->toContain('expires 30 minutes after it is issued')
        ->toContain('Owners, Billing members, and members with private Composer access')
        ->toContain('stored only as a hash by Capell')
        ->toContain('keep that file out of source control')
        ->not->toMatch('/capell_membership_[A-Za-z0-9]{20,}/');
});

it('installs with composer require and capell:install in the README, with no starter kit route', function (): void {
    $readme = file_get_contents(dirname(__DIR__, 2) . '/README.md');

    expect(strpos($readme, "## Install\n"))->toBeInt()
        ->and(strpos($readme, 'composer require capell-app/capell'))->toBeGreaterThan(strpos($readme, "## Install\n"))
        ->and($readme)->not->toContain('capell-app/starter-kit')
        ->not->toContain('new-project-from-the-starter-kit');
});

it('teaches only the composer require and capell:install route in the getting-started guides', function (): void {
    $guides = Finder::create()->files()->in(dirname(__DIR__, 2) . '/docs/getting-started')->name('*.md');
    $starterKitGuides = [];

    foreach ($guides as $guide) {
        if (preg_match('/starter[ -](?:kit|project)|SeedStarterSiteAction|StudioRenderDataContributor|starter\\.css/i', $guide->getContents()) === 1) {
            $starterKitGuides[] = $guide->getRelativePathname();
        }
    }

    sort($starterKitGuides);

    expect($starterKitGuides)->toBe([]);
});

it('documents one public distribution and commercial licensing story', function (): void {
    $root = dirname(__DIR__, 2);
    $readme = file_get_contents($root . '/README.md');
    $install = file_get_contents($root . '/docs/getting-started/install.md');
    $installMatrix = file_get_contents($root . '/docs/getting-started/install-matrix.md');
    $supportPolicy = file_get_contents($root . '/packages/core/README.md');

    expect($readme)
        ->toContain('The free Capell CMS packages are MIT-licensed and install from public Packagist repositories without a Capell account.')
        ->toContain('The free Capell CMS packages are MIT-licensed')
        ->toContain('Paid marketplace packages remain commercially licensed')
        ->not->toContain('not published through a public source repository')
        ->not->toContain('distributed through private Composer access')
        ->and($install)
        ->toContain('free Capell 1.x CMS packages')
        ->toContain('The free Capell CMS packages are MIT-licensed')
        ->toContain('install from public Packagist repositories without a Capell account or Marketplace credentials')
        ->not->toContain('Configure private Capell access')
        ->not->toContain('Do not substitute public Packagist')
        ->and($installMatrix)
        ->toContain('Capell 1.x demo')
        ->toContain('Install the free Capell CMS packages')
        ->toContain('Paid Marketplace packages use separate commercial terms and entitlement-scoped Composer access');

    foreach ([$readme, $install, $installMatrix, $supportPolicy] as $publicDocument) {
        expect($publicDocument)->not->toContain('0.0.x');
    }
});

it('promises fixes for the newest version only, wherever it speaks of support', function (): void {
    $root = dirname(__DIR__, 2);
    $promises = [
        $root . '/README.md',
        $root . '/SECURITY.md',
        $root . '/docs/operations/support-policy.md',
        $root . '/docs/packages/extension-api-versioning.md',
        ...glob($root . '/packages/*/README.md') ?: [],
        ...glob($root . '/packages/*/SECURITY.md') ?: [],
    ];

    foreach ($promises as $path) {
        expect((string) file_get_contents($path))->toMatch('/only the newest [^.]*version gets fixes/i', $path);
    }

    // A buyer plans maintenance by these pages: none may promise a term, or fixes for an older version.
    $pages = Finder::create()->files()->in([$root . '/docs', $root . '/packages'])->exclude(['vendor', 'node_modules'])->name('*.md');

    foreach ([$root . '/README.md', $root . '/SECURITY.md', ...array_keys(iterator_to_array($pages))] as $page) {
        expect((string) file_get_contents($page))
            ->not->toMatch('/(?:security|bug)[ -]fix[^.\n|]*\b\d+[ -](?:month|year)/i', $page)
            ->not->toMatch('/\bLTS (?:policy|line|version|release)/', $page);
    }
});

it('keeps free CMS AI claims separate from optional delivery packages', function (): void {
    $root = dirname(__DIR__, 2);
    $readme = file_get_contents($root . '/README.md');
    $aiReadyGuide = file_get_contents($root . '/docs/getting-started/ai-ready.md');

    expect($readme)
        ->toContain('optional packages')
        ->not->toContain('Publish your pages to answer engines as clean, RAG-ready JSON')
        ->and($aiReadyGuide)
        ->toContain('optional AI packages')
        ->toContain('permission checks')
        ->toContain('public-rendering boundary')
        ->not->toContain('Capell is AI-ready because')
        ->not->toContain('`llms.txt`');
});

it('includes the MIT licence in every foundation split', function (): void {
    $root = dirname(__DIR__, 2);
    $foundationPackages = ['core', 'admin', 'frontend', 'marketplace'];

    foreach ($foundationPackages as $package) {
        $packageRoot = $root . '/packages/' . $package;
        $packageManifest = json_decode(
            file_get_contents($packageRoot . '/composer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        expect($packageManifest['license'])->toBe('MIT')
            ->and(file_get_contents($packageRoot . '/LICENSE.md'))
            ->toContain('Permission is hereby granted, free of charge');
    }
});

it('keeps split package readmes standalone', function (): void {
    $root = dirname(__DIR__, 2);

    foreach (['admin', 'core', 'frontend', 'marketplace'] as $package) {
        $readme = file_get_contents($root . '/packages/' . $package . '/README.md');

        expect($readme)
            ->not->toContain('../../docs/')
            ->not->toContain('packages/' . $package . '/')
            ->not->toContain('vendor/bin/pest packages/' . $package . '/')
            ->toContain("\nvendor/bin/pest tests\n")
            ->toContain('https://img.shields.io/github/v/release/capell-app/' . $package . '?')
            ->toContain('https://github.com/capell-app/' . $package . '/releases/latest')
            ->not->toContain('github/v/release/capell-app/capell?')
            ->not->toContain('github.com/capell-app/capell/releases/latest')
            ->toContain('https://docs.capell.app');
    }
});

it('generates changelog notes for empty or placeholder releases and rejects empty generated notes', function (string $body, string $generated, ?string $expected): void {
    /** @var array<string, mixed> $workflow */
    $workflow = Yaml::parseFile(dirname(__DIR__, 2) . '/.github/workflows/update-changelog.yml');
    $steps = array_column($workflow['jobs']['update']['steps'], null, 'name');
    $fixture = new CommandFixture;
    $fixture->files->write('notes.cjs', <<<'JS_WRAP'
    const fs = require('node:fs');
    const fixture = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
    const outputs = {}; const failures = [];
    const core = { setOutput: (key, value) => outputs[key] = value, setFailed: message => failures.push(message), info: () => {} };
    const context = { payload: { release: { tag_name: 'v1.2.3', body: fixture.body, published_at: '2026-01-01T12:00:00Z' } }, repo: { owner: 'example', repo: 'core' } };
    const github = { rest: { repos: { generateReleaseNotes: async () => ({ data: { body: fixture.generated } }) } } };
    const AsyncFunction = Object.getPrototypeOf(async function () {}).constructor;
    new AsyncFunction('core', 'context', 'github', fixture.script)(core, context, github).then(() => console.log(JSON.stringify({outputs, failures})));
    JS_WRAP);
    $fixture->files->write('fixture.json', json_encode(['body' => $body, 'generated' => $generated, 'script' => $steps['Prepare changelog inputs']['with']['script']], JSON_THROW_ON_ERROR));
    try {
        $process = $fixture->run(['node', 'notes.cjs', 'fixture.json']);
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        if ($expected === null) {
            expect($result['failures'])->toBe(['Release notes are empty after generation.'])
                ->and($result['outputs'])->toBe([]);
        } else {
            expect($result['failures'])->toBe([])
                ->and($result['outputs'])->toMatchArray(['latest_version' => 'v1.2.3', 'release_notes' => $expected, 'release_date' => '2026-01-01']);
        }
    } finally {
        $fixture->close();
    }
})->with([
    ['', 'Added useful feature', 'Added useful feature'],
    ['Release v1.2.3 for Capell 4.x.', 'Fixed navigation', 'Fixed navigation'],
    ['Existing useful notes', 'Unused generated notes', 'Existing useful notes'],
    ['', '', null],
]);

it('publishes recovery and exit guidance without recycled doc heroes', function (): void {
    $root = dirname(__DIR__, 2);
    $docsIndex = file_get_contents($root . '/docs/README.md');
    $backups = file_get_contents($root . '/docs/operations/backups.md');
    $exitPlan = file_get_contents($root . '/docs/operations/export-and-exit.md');

    expect($docsIndex)
        ->toContain('operations/export-and-exit.md')
        ->and(explode('## Worked production recovery example', $backups, 2)[1] ?? '')
        ->toContain('php artisan capell:backup:restore')
        ->and($exitPlan)
        ->toContain('migration-assistant:export')
        ->toContain('Do not delete the source environment');

    $recycledHeroPattern = '/\\A#[^\\n]+\\n\\n!\\[[^]]+\\]\\(\\.\\.\\/images\\/generated\\/admin\\/(?:site-health-page|theme-library-admin-flow)\\.png\\)$/m';
    $docs = glob($root . '/docs/{frontend,packages,performance,operations,development,platform}/*.md', GLOB_BRACE) ?: [];

    expect($docs)->not->toBeEmpty();

    foreach ($docs as $doc) {
        expect((string) file_get_contents($doc))->not->toMatch($recycledHeroPattern);
    }
});

it('keeps ledger IDs out of published documentation pages', function (): void {
    $root = dirname(__DIR__, 2);
    // The docs site excludes these maintainer notes (capell-docs sources.config.json).
    $unpublished = '#^docs/(admin/record-state-ux-|performance/boot-optimization-candidates)#';

    $offenders = collect(Finder::create()->files()->in($root . '/docs')->name('*.md'))
        ->reject(fn (SplFileInfo $file): bool => preg_match($unpublished, 'docs/' . $file->getRelativePathname()) === 1
            || preg_match('/\A---\R(?:(?!---).*\R)*?audience: internal\R/', $file->getContents()) === 1)
        ->filter(fn (SplFileInfo $file): bool => preg_match('/\b(?:CAP|LSP)-\d{2,}\b/i', $file->getContents()) === 1)
        ->map(fn (SplFileInfo $file): string => $file->getRelativePathname())
        ->values()
        ->all();

    expect($offenders)->toBe([]);
});
