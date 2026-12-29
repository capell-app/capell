<?php

declare(strict_types=1);

namespace Capell\Tests\Support;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\Cast;
use PhpParser\Node\Expr\Cast\Bool_;
use PhpParser\Node\Expr\Cast\Double;
use PhpParser\Node\Expr\Cast\Int_;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Instanceof_;
use PhpParser\Node\Expr\Isset_;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\MatchArm;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Param;
use PhpParser\Node\Scalar;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\UnionType;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use Symfony\Component\Finder\Finder;

/**
 * Finds words from a record that an admin screen would not show as typed.
 *
 * A name, title or address is shown as somebody typed it, so it goes through e() before it becomes part of an
 * HtmlString, or of an option of a list that takes HTML. Each value is followed back to where it came from; one
 * that did not pass e(), a view or a number on its way is reported.
 */
final class StoredWordsInMarkup
{
    /** What a list that takes HTML gets its words from. */
    private const array OPTION_SETTERS = ['options', 'getsearchresultsusing', 'getoptionlabelusing', 'getoptionlabelsusing', 'getoptionlabelfromrecordusing'];

    private const array SAFE_FUNCTIONS = ['e', 'htmlspecialchars', 'number_format', 'count', 'view', 'mb_ord', 'generate_href_html', 'route', 'method_exists'];

    /** Functions whose result holds what they were given. */
    private const array PASSING_FUNCTIONS = [
        'sprintf', 'implode', 'join', 'nl2br', 'trim', 'ltrim', 'rtrim', 'str_replace', 'preg_replace', 'substr', 'mb_substr', 'ucfirst', 'strval',
        'array_filter', 'array_values', 'array_merge', 'array_unique', 'array_reverse', 'asort', 'collect', 'str', 'strtoupper', 'strtolower', 'filled',
    ];

    private const array SAFE_METHODS = ['tohtml', 'render', 'count', 'getkey', 'isempty', 'isnotempty', 'geturl', 'getmaxlength', 'translatedformat', 'diffforhumans'];

    /** Methods that hand on what they are called on. */
    private const array PASSING_METHODS = [
        'implode', 'join', 'tostring', 'limit', 'trim', 'all', 'toarray', 'values', 'filter', 'prepend', 'append', 'push', 'headline', 'ucfirst', 'when', 'unique', 'take', 'slice',
    ];

    private const array MAPPING_METHODS = ['map', 'mapwithkeys', 'flatmap', 'transform'];

    private const array SAFE_TYPES = ['int', 'float', 'bool', 'null', 'HtmlString', 'Htmlable', 'View'];

    /** @var list<string> */
    private array $found = [];

    /** @var array<int, true> */
    private array $seen = [];

    private readonly NodeFinder $finder;

    /** @param  list<string>  $escapes  Static methods that already escape, as Class::method */
    private function __construct(private readonly array $escapes)
    {
        $this->finder = new NodeFinder;
    }

    /**
     * @param  list<string>  $directories
     * @param  list<string>  $escapes
     * @return list<string> Each finding as "path: expression"
     */
    public static function scan(string $root, array $directories, array $escapes = []): array
    {
        $found = [];

        foreach (Finder::create()->files()->name('*.php')->in(array_map(static fn (string $directory): string => $root . '/' . $directory, $directories))->path('~(^|/)(Filament|Livewire)/~')->sortByName() as $file) {
            $source = $file->getContents();

            if (! str_contains($source, 'HtmlString') && ! str_contains($source, 'allowHtml')) {
                continue;
            }

            foreach (self::inSource($source, $escapes) as $expression) {
                $found[] = ltrim(str_replace($root, '', $file->getPathname()), '/') . ': ' . $expression;
            }
        }

        return $found;
    }

    /**
     * @param  list<string>  $escapes
     * @return list<string>
     */
    public static function inSource(string $source, array $escapes = []): array
    {
        $nodes = (new ParserFactory)->createForHostVersion()->parse($source) ?? [];
        $nodes = new NodeTraverser(new NameResolver, new ParentConnectingVisitor)->traverse($nodes);

        $scan = new self($escapes);

        foreach ($scan->finder->findInstanceOf($nodes, New_::class) as $new) {
            if ($new->class instanceof Name && $new->class->getLast() === 'HtmlString' && ($new->args[0] ?? null) instanceof Arg) {
                $scan->follow($new->args[0]->value);
            }
        }

        foreach ($scan->finder->findInstanceOf($nodes, MethodCall::class) as $call) {
            if ($call->name instanceof Identifier && $call->name->toLowerString() === 'allowhtml' && ! self::isFalse($call->args[0] ?? null)) {
                $scan->followOptions($call);
            }
        }

        return array_values(array_unique($scan->found));
    }

    private static function isFalse(mixed $argument): bool
    {
        return $argument instanceof Arg && $argument->value instanceof ConstFetch && $argument->value->name->toLowerString() === 'false';
    }

    /** Every call on the same field, before and after the one that lets it take HTML. */
    private function followOptions(MethodCall $call): void
    {
        $chain = [$call];

        for ($node = $call->var; $node instanceof MethodCall; $node = $node->var) {
            $chain[] = $node;
        }

        for ($node = $call->getAttribute('parent'); $node instanceof MethodCall; $node = $node->getAttribute('parent')) {
            $chain[] = $node;
        }

        foreach ($chain as $link) {
            if ($link->name instanceof Identifier && in_array($link->name->toLowerString(), self::OPTION_SETTERS, true) && ($link->args[0] ?? null) instanceof Arg) {
                $this->follow($link->args[0]->value);
            }
        }
    }

    private function followAll(?Node ...$nodes): void
    {
        foreach ($nodes as $node) {
            $this->follow($node);
        }
    }

    /** @param  list<Expr>  $arguments */
    private function followReplacement(array $arguments): void
    {
        $this->followCallback($arguments[1] ?? null);
        $this->follow($arguments[2] ?? null);
    }

    private function follow(?Node $node): void
    {
        if (! $node instanceof Node || isset($this->seen[spl_object_id($node)])) {
            return;
        }

        $this->seen[spl_object_id($node)] = true;

        match (true) {
            $node instanceof InterpolatedString => $this->followAll(...$node->parts),
            $node instanceof Scalar, $node instanceof InterpolatedStringPart, $node instanceof ConstFetch, $node instanceof ClassConstFetch,
            $node instanceof Int_, $node instanceof Double, $node instanceof Bool_, $node instanceof New_,
            $node instanceof Instanceof_, $node instanceof BooleanNot, $node instanceof Isset_ => null,
            $node instanceof Concat, $node instanceof Coalesce => $this->followAll($node->left, $node->right),
            $node instanceof BinaryOp => null,
            $node instanceof Cast => $this->follow($node->expr),
            $node instanceof Ternary => $this->followAll($node->if ?? $node->cond, $node->else),
            $node instanceof Match_ => $this->followAll(...array_map(static fn (MatchArm $arm): Expr => $arm->body, $node->arms)),
            $node instanceof Array_ => $this->followAll(...array_map(static fn (ArrayItem $item): Expr => $item->value, $node->items)),
            $node instanceof Assign => $this->follow($node->expr),
            $node instanceof ArrayDimFetch => $this->follow($node->var),
            $node instanceof Closure, $node instanceof ArrowFunction => $this->followResult($node),
            $node instanceof Variable => $this->followVariable($node),
            $node instanceof FuncCall => $this->followFunction($node),
            $node instanceof MethodCall, $node instanceof NullsafeMethodCall => $this->followMethod($node),
            $node instanceof StaticCall => $this->followStatic($node),
            default => $this->report($node),
        };
    }

    private function followFunction(FuncCall $call): void
    {
        $name = $call->name instanceof Name ? strtolower($call->name->getLast()) : '';
        $arguments = $this->arguments($call);

        if (in_array($name, self::SAFE_FUNCTIONS, true)) {
            return;
        }

        match (true) {
            in_array($name, ['__', 'trans'], true) => $this->follow($arguments[1] ?? null),
            $name === 'trans_choice' => $this->follow($arguments[2] ?? null),
            $name === 'array_map' => $this->followCallback($arguments[0] ?? null),
            $name === 'preg_replace_callback' => $this->followReplacement($arguments),
            in_array($name, self::PASSING_FUNCTIONS, true) => $this->followAll(...$arguments),
            default => $this->report($call),
        };
    }

    private function followMethod(MethodCall|NullsafeMethodCall $call): void
    {
        $name = $call->name instanceof Identifier ? $call->name->toLowerString() : '';
        $arguments = $this->arguments($call);

        if (in_array($name, self::SAFE_METHODS, true)) {
            return;
        }

        if ($call->var instanceof Variable && in_array($call->var->name, ['this', 'component'], true) && $this->followOwnMethod($call, $name)) {
            return;
        }

        match (true) {
            in_array($name, self::MAPPING_METHODS, true) => $this->followCallback($arguments[0] ?? null),
            in_array($name, self::PASSING_METHODS, true) => $this->follow($call->var),
            default => $this->report($call),
        };
    }

    private function followStatic(StaticCall $call): void
    {
        $class = $call->class instanceof Name ? $call->class->getLast() : '';
        $name = $call->name instanceof Identifier ? $call->name->toString() : '';
        $arguments = $this->arguments($call);

        if (in_array(strtolower($name), self::SAFE_METHODS, true)) {
            return;
        }

        if (in_array($class, ['self', 'static'], true) && $this->followOwnMethod($call, strtolower($name))) {
            return;
        }

        if (in_array($class . '::' . $name, ['Blade::render', 'Blade::renderComponent', 'Js::from', 'static::getSelectOption', 'self::getSelectOption', 'Str::headline', ...$this->escapes], true)) {
            return;
        }

        in_array($class . '::' . $name, ['Str::limit', 'Str::of', 'Str::ucfirst'], true)
            ? $this->follow($arguments[0] ?? null)
            : $this->report($call);
    }

    /** A method of the same class is read itself, so a screen may build its words in a method of its own. */
    private function followOwnMethod(Node $call, string $name): bool
    {
        $class = $this->parent($call, ClassLike::class);

        foreach ($class instanceof ClassLike ? $class->getMethods() : [] as $method) {
            if ($method->name->toLowerString() === $name) {
                $this->followResult($method);

                return true;
            }
        }

        return false;
    }

    private function followCallback(?Node $callback): void
    {
        if ($callback instanceof FuncCall && $callback->isFirstClassCallable()) {
            if (! $callback->name instanceof Name || ! in_array(strtolower($callback->name->getLast()), self::SAFE_FUNCTIONS, true)) {
                $this->report($callback);
            }

            return;
        }

        if (($callback instanceof MethodCall || $callback instanceof StaticCall) && $callback->isFirstClassCallable()
            && $callback->name instanceof Identifier && $this->followOwnMethod($callback, $callback->name->toLowerString())) {
            return;
        }

        $this->follow($callback);
    }

    private function followResult(FunctionLike $function): void
    {
        if ($this->isSafeType($function->getReturnType())) {
            return;
        }

        if ($function instanceof ArrowFunction) {
            $this->follow($function->expr);

            return;
        }

        foreach ($this->finder->findInstanceOf($function->getStmts() ?? [], Return_::class) as $return) {
            if ($this->parent($return, FunctionLike::class) === $function) {
                $this->follow($return->expr);
            }
        }
    }

    private function followVariable(Variable $variable): void
    {
        for ($function = $this->parent($variable, FunctionLike::class); $function instanceof FunctionLike; $function = $this->parent($function, FunctionLike::class)) {
            foreach ($function->getParams() as $parameter) {
                if ($parameter->var instanceof Variable && $parameter->var->name === $variable->name && $this->isSafeType($parameter->type)) {
                    return;
                }
            }

            if ($this->isEscapedInPlace($variable, $function) || $this->followAssignments($variable, $function)) {
                return;
            }

            if ($this->hasParameter($function, $variable)) {
                $this->report($variable);

                return;
            }

            if ($function instanceof ClassMethod) {
                break;
            }
        }

        $this->report($variable);
    }

    /** $name = e($name) */
    private function isEscapedInPlace(Variable $variable, FunctionLike $function): bool
    {
        return $this->finder->findFirst($function->getStmts() ?? [], static fn (Node $node): bool => $node instanceof Assign
            && $node->var instanceof Variable && $node->var->name === $variable->name
            && $node->expr instanceof FuncCall && $node->expr->name instanceof Name && $node->expr->name->toLowerString() === 'e'
            && ($node->expr->args[0] ?? null) instanceof Arg && $node->expr->args[0]->value instanceof Variable && $node->expr->args[0]->value->name === $variable->name) instanceof Node;
    }

    private function followAssignments(Variable $variable, FunctionLike $function): bool
    {
        $assigned = false;

        foreach ($this->finder->find($function->getStmts() ?? [], static fn (Node $node): bool => $node instanceof Assign || $node instanceof AssignOp || $node instanceof Foreach_) as $node) {
            if ($node instanceof Foreach_) {
                if ($node->valueVar instanceof Variable && $node->valueVar->name === $variable->name) {
                    $assigned = true;
                    $this->follow($node->expr);
                }

                continue;
            }

            assert($node instanceof Assign || $node instanceof AssignOp);
            $target = $node->var;

            while ($target instanceof ArrayDimFetch) {
                $target = $target->var;
            }

            if ($target instanceof Variable && $target->name === $variable->name) {
                $assigned = true;
                $this->follow($node->expr);
            }
        }

        return $assigned;
    }

    private function hasParameter(FunctionLike $function, Variable $variable): bool
    {
        return array_any($function->getParams(), static fn (Param $parameter): bool => $parameter->var instanceof Variable && $parameter->var->name === $variable->name);
    }

    private function isSafeType(?Node $type): bool
    {
        return match (true) {
            $type instanceof NullableType => $this->isSafeType($type->type),
            $type instanceof UnionType => array_all($type->types, $this->isSafeType(...)),
            $type instanceof Identifier => in_array($type->toLowerString(), self::SAFE_TYPES, true),
            $type instanceof Name => in_array($type->getLast(), self::SAFE_TYPES, true),
            default => false,
        };
    }

    /**
     * @template TNode of object
     *
     * @param  class-string<TNode>  $type
     * @return TNode|null
     */
    private function parent(Node $node, string $type): ?object
    {
        do {
            $node = $node->getAttribute('parent');
        } while ($node instanceof Node && ! $node instanceof $type);

        return $node instanceof $type ? $node : null;
    }

    /** @return list<Expr> */
    private function arguments(FuncCall|MethodCall|NullsafeMethodCall|StaticCall $call): array
    {
        return array_values(array_map(static fn (Arg $argument): Expr => $argument->value, array_filter($call->args, static fn (Node $argument): bool => $argument instanceof Arg)));
    }

    private function report(Node $node): void
    {
        $this->found[] = $node instanceof Expr ? (new Standard)->prettyPrintExpr($node) : $node->getType();
    }
}
