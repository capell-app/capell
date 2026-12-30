<?php

declare(strict_types=1);

namespace Capell\Tests\Support;

use Filament\Forms\Components\FileUpload;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use Symfony\Component\Finder\Finder;

/**
 * Finds upload fields that do not say which files they take.
 *
 * A field names the kinds of file it takes, or it checks each file, or it hands the file on without storing it.
 * Capell's own picture fields check each file themselves.
 */
final class UncheckedUploadFields
{
    private const string CAPELL_FIELD = \Capell\Admin\Filament\Components\Forms\FileUpload::class;

    /** Filament's field, and Capell's own, which adds only how a stored file is shown. */
    private const array FIELDS = [FileUpload::class, self::CAPELL_FIELD];

    /** Rules that read the file itself, a drawing included. */
    private const array CHECKS = ['StorableUploadRule', 'LibraryUploadRule', 'ThemeFontUploadPolicy::validationRules'];

    /**
     * @param  list<string>  $directories
     * @return list<string> Each finding as "path: field"
     */
    public static function scan(string $root, array $directories): array
    {
        $found = [];

        foreach (Finder::create()->files()->name('*.php')->in(array_map(static fn (string $directory): string => $root . '/' . $directory, $directories))->contains('FileUpload')->sortByName() as $file) {
            foreach (self::inSource($file->getContents()) as $field) {
                $found[] = ltrim(str_replace($root, '', $file->getPathname()), '/') . ': ' . $field;
            }
        }

        return $found;
    }

    /** @return list<string> */
    public static function inSource(string $source): array
    {
        $nodes = (new ParserFactory)->createForHostVersion()->parse($source) ?? [];
        $nodes = new NodeTraverser(new NameResolver, new ParentConnectingVisitor)->traverse($nodes);

        $finder = new NodeFinder;
        $found = [];

        foreach ($finder->findInstanceOf($nodes, StaticCall::class) as $make) {
            if (self::isUploadField($make->class) && $make->name instanceof Identifier && $make->name->toString() === 'make'
                && ! self::isChecked(self::chain($make))) {
                $found[] = (new Standard)->prettyPrintExpr($make);
            }
        }

        // A field of its own kind has the check wherever it is used.
        foreach ($finder->findInstanceOf($nodes, Class_::class) as $class) {
            if ($class->namespacedName?->toString() !== self::CAPELL_FIELD && self::isUploadField($class->extends) && ! self::isChecked(array_values($finder->findInstanceOf($class->stmts, MethodCall::class)))) {
                $found[] = 'class ' . $class->name?->toString();
            }
        }

        return $found;
    }

    private static function isUploadField(?Node $name): bool
    {
        return $name instanceof Name && in_array($name->toString(), self::FIELDS, true);
    }

    /** @return list<MethodCall> */
    private static function chain(StaticCall $make): array
    {
        $chain = [];

        for ($node = $make->getAttribute('parent'); $node instanceof MethodCall; $node = $node->getAttribute('parent')) {
            $chain[] = $node;
        }

        return $chain;
    }

    /** @param  list<MethodCall>  $calls */
    private static function isChecked(array $calls): bool
    {
        return array_any($calls, static function (MethodCall $call): bool {
            $argument = ($call->args[0] ?? null) instanceof Arg ? $call->args[0]->value : null;

            if (! $argument instanceof Expr || ! $call->name instanceof Identifier) {
                return false;
            }

            $written = (new Standard)->prettyPrintExpr($argument);

            return match ($call->name->toLowerString()) {
                'rule', 'rules' => array_any(self::CHECKS, static fn (string $check): bool => str_contains($written, $check)),
                'acceptedfiletypes' => $argument instanceof Array_ && preg_match('~svg|image/\*|\*/\*~i', $written) !== 1,
                'storefiles' => $argument instanceof ConstFetch && $argument->name->toLowerString() === 'false',
                default => false,
            };
        });
    }
}
