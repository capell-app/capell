<?php

declare(strict_types=1);

use Capell\Core\Support\Manifest\ManifestValidator;
use Capell\Tests\Support\QueryMatcher;
use Pest\Arch\Factories\ObjectDescriptionFactory;
use Pest\Arch\Support\PhpCoreExpressions;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PHPUnit\Architecture\Elements\ObjectDescription;

it('lets go of a file the architecture rules have read, and still finds where it uses each name', function (): void {
    $describe = static fn (string $class): ObjectDescription => expectPresent(
        ObjectDescriptionFactory::make((string) new ReflectionClass($class)->getFileName(), false),
    );
    // The first line each name is used on, looked up as Pest does to print it beside a broken rule.
    $firstUses = static function (ObjectDescription $object): array {
        $lines = [];

        foreach ($object->uses as $use) {
            $lines[$use] = new NodeFinder()->findFirst($object->stmts, static fn (Node $node): bool => match (true) {
                $node instanceof Name => $node->toString() === $use,
                $node instanceof Expr => $node::class === PhpCoreExpressions::getClass($use) && PhpCoreExpressions::getName($node) === $use,
                default => false,
            })?->getStartLine();
        }

        return $lines;
    };

    // Counted, because a failure would otherwise print the whole tree.
    $methodsHeld = static fn (ObjectDescription $object): int => count(new NodeFinder()->findInstanceOf($object->stmts, ClassMethod::class));

    $object = $describe(ManifestValidator::class);
    $usesOfTheWholeFile = $firstUses($object);

    expect($methodsHeld($object))->toBeGreaterThan(0)
        ->and($usesOfTheWholeFile)->toHaveKey('isset')->not->toContain(null);

    $describe(QueryMatcher::class);

    expect($methodsHeld($object))->toBe(0)
        ->and($firstUses($object))->toBe($usesOfTheWholeFile);
});
