<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/scripts/SiblingFloorConstraints.php';

/**
 * @param  array<string, string>  $files  Relative path => contents.
 */
function siblingFloorScratchRoot(array $files): string
{
    $root = sys_get_temp_dir() . '/capell-sibling-floors-' . bin2hex(random_bytes(8));

    foreach ($files as $path => $contents) {
        if (! is_dir(dirname($root . '/' . $path))) {
            mkdir(dirname($root . '/' . $path), 0777, true);
        }

        file_put_contents($root . '/' . $path, $contents);
    }

    return $root;
}

function siblingFloorRemoveRoot(string $root): void
{
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }

    rmdir($root);
}

/** @param array<string, string> $require */
function siblingFloorManifest(string $package, array $require): string
{
    return json_encode([
        'name' => 'capell-app/' . $package,
        'require' => $require,
        'autoload' => ['psr-4' => ['Capell\\' . ucfirst($package) . '\\' => 'src/']],
    ], JSON_THROW_ON_ERROR);
}

it('reports a floor that admits a sibling release without a class the package uses, and accepts the raised floor', function (): void {
    $consumerSource = <<<'PHP'
        <?php

        namespace Capell\Marketplace;

        use Capell\Admin\Contracts\DashboardAlertContributor;
        use Capell\Admin\Removed\GoneClass;

        final class Listener implements DashboardAlertContributor
        {
            public function page(): string
            {
                return \Capell\Admin\Pages\ExtensionsPage::class;
            }
        }
        PHP;

    $root = siblingFloorScratchRoot([
        'packages/admin/composer.json' => siblingFloorManifest('admin', []),
        'packages/admin/src/Contracts/DashboardAlertContributor.php' => '<?php',
        'packages/admin/src/Pages/ExtensionsPage.php' => '<?php',
        'packages/marketplace/composer.json' => siblingFloorManifest('marketplace', ['capell-app/admin' => '^1.0']),
        'packages/marketplace/src/Listener.php' => $consumerSource,
    ]);

    // The page shipped in the first release; the contract only arrived in 1.0.87.
    $published = [
        'admin/v1.0.0' => ['packages/admin/src/Pages/ExtensionsPage.php'],
        'admin/v1.0.86' => ['packages/admin/src/Pages/ExtensionsPage.php'],
        'admin/v1.0.87' => ['packages/admin/src/Pages/ExtensionsPage.php', 'packages/admin/src/Contracts/DashboardAlertContributor.php'],
    ];
    $listTags = fn (): array => [...array_keys($published), 'v1.0.87', 'not-a-release'];
    $fileExistsAtTag = fn (string $tag, string $path): bool => in_array($path, $published[$tag] ?? [], true);

    try {
        expect(SiblingFloorConstraints::failures($root, $listTags, $fileExistsAtTag))->toBe([
            'packages/marketplace/composer.json: capell-app/admin ^1.0 admits admin/v1.0.0, which lacks '
                . 'Capell\Admin\Contracts\DashboardAlertContributor. Raise the floor to ^1.0.87.',
        ]);

        file_put_contents(
            $root . '/packages/marketplace/composer.json',
            siblingFloorManifest('marketplace', ['capell-app/admin' => '^1.0.87']),
        );

        expect(SiblingFloorConstraints::failures($root, $listTags, $fileExistsAtTag))->toBe([]);
    } finally {
        siblingFloorRemoveRoot($root);
    }
});

it('asks for the next sibling release when no published release contains a class the package uses yet', function (): void {
    $root = siblingFloorScratchRoot([
        'packages/admin/composer.json' => siblingFloorManifest('admin', []),
        'packages/admin/src/Contracts/NewContract.php' => '<?php',
        'packages/marketplace/composer.json' => siblingFloorManifest('marketplace', ['capell-app/admin' => '^1.0.87']),
        'packages/marketplace/src/Listener.php' => "<?php\n\nuse Capell\\Admin\\Contracts\\NewContract;\n",
    ]);
    $listTags = fn (): array => ['admin/v1.0.86', 'admin/v1.0.87'];

    try {
        expect(SiblingFloorConstraints::failures($root, $listTags, fn (): bool => false))->toBe([
            'packages/marketplace/composer.json: capell-app/admin ^1.0.87 admits admin/v1.0.87, which lacks '
                . 'Capell\Admin\Contracts\NewContract. Raise the floor to ^1.0.88.',
        ]);

        file_put_contents(
            $root . '/packages/marketplace/composer.json',
            siblingFloorManifest('marketplace', ['capell-app/admin' => '^1.0.88']),
        );

        expect(SiblingFloorConstraints::failures($root, $listTags, fn (): bool => false))->toBe([]);
    } finally {
        siblingFloorRemoveRoot($root);
    }
});

it('ignores requirements on packages outside the foundation and siblings that were never released', function (): void {
    $root = siblingFloorScratchRoot([
        'packages/core/composer.json' => siblingFloorManifest('core', []),
        'packages/core/src/Support/NewSupport.php' => '<?php',
        'packages/installer/composer.json' => siblingFloorManifest('installer', [
            'capell-app/core' => '^1.0',
            'laravel/framework' => '^13.0',
        ]),
        'packages/installer/src/Installer.php' => "<?php\n\nuse Capell\\Core\\Support\\NewSupport;\n",
    ]);

    try {
        expect(SiblingFloorConstraints::failures($root, fn (): array => [], fn (): bool => false))->toBe([]);
    } finally {
        siblingFloorRemoveRoot($root);
    }
});
