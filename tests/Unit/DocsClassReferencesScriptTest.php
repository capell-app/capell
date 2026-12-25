<?php

declare(strict_types=1);

use Symfony\Component\Filesystem\Filesystem;

require_once dirname(__DIR__, 2) . '/scripts/check-docs-class-references.php';

function docsClassReferenceFixture(string $guide, string $path = 'docs/packages/guide.md'): string
{
    $root = sys_get_temp_dir() . '/capell-docs-classes-' . bin2hex(random_bytes(6));
    mkdir($root . '/packages/core/src/Support', 0777, true);
    file_put_contents($root . '/packages/core/composer.json', json_encode(['autoload' => ['psr-4' => ['Capell\\Core\\' => 'src']]], JSON_THROW_ON_ERROR));
    file_put_contents($root . '/packages/core/src/Support/Existing.php', "<?php\n");
    (new Filesystem)->dumpFile($root . '/' . $path, $guide);

    return $root;
}

it('accepts classes and namespaces that exist in the monorepo', function (): void {
    $root = docsClassReferenceFixture("Use `Capell\\Core\\Support\\Existing`, the `Capell\\Core\\Support` namespace and the JSON form `Capell\\\\Core\\\\Support\\\\Existing`.\n");

    try {
        expect(capellDocsMissingClassReferences($root))->toBe([]);
    } finally {
        (new Filesystem)->remove($root);
    }
});

it('names a class a guide invents together with its file and line', function (string $path, string $prefix): void {
    $root = docsClassReferenceFixture("Intro\n\n`" . $prefix . "Capell\\Core\\Support\\StaticSite\\StaticSiteExtensionRegistry::instance()`\n", $path);

    try {
        expect(capellDocsMissingClassReferences($root))->toBe([
            $path . ':3 Capell\\Core\\Support\\StaticSite\\StaticSiteExtensionRegistry',
        ]);
    } finally {
        (new Filesystem)->remove($root);
    }
})->with([
    'a guide' => ['docs/packages/guide.md', ''],
    'a leading backslash' => ['docs/packages/guide.md', '\\'],
    'the README' => ['README.md', ''],
    'an AI skill' => ['packages/core/resources/boost/skills/capell/references/testing.md', ''],
    'an AI guideline' => ['packages/core/resources/boost/guidelines/core.blade.php', ''],
]);

it('leaves namespaces the monorepo does not own to their own repositories', function (): void {
    $root = docsClassReferenceFixture("`Capell\\HtmlCache\\Support\\StaticSite\\StaticSiteExtensionRegistry`, `Acme\\Missing` and `Acme\\Capell\\Core\\Missing`.\n");

    try {
        expect(capellDocsMissingClassReferences($root))->toBe([]);
    } finally {
        (new Filesystem)->remove($root);
    }
});

it('finds no invented class in the shipped documentation', function (): void {
    expect(capellDocsMissingClassReferences(dirname(__DIR__, 2)))->toBe([]);
});
