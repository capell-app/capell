<?php

declare(strict_types=1);

namespace Capell\Tests\Support;

use Override;
use Pest\Arch\Factories\ObjectDescriptionFactory;
use Pest\Arch\Support\PhpCoreExpressions;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Clone_;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\Empty_;
use PhpParser\Node\Expr\Eval_;
use PhpParser\Node\Expr\Exit_;
use PhpParser\Node\Expr\Isset_;
use PhpParser\Node\Expr\Print_;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\NodeVisitorAbstract;
use PHPUnit\Architecture\Services\ServiceContainer;

/**
 * Lets go of the syntax tree of each file the architecture rules have read.
 *
 * Pest keeps a description of every file for the whole process, and each one holds the file's full
 * syntax tree: more than a gigabyte once a few rules have covered Core and Admin. After a file is
 * described, Pest reads its tree again only to name the first line that uses something forbidden.
 * So when the next file is read, this leaves the previous one with the first node of each name.
 */
final class ParsedTreeReleaser extends NodeVisitorAbstract
{
    /** The language constructs Pest treats as something a file uses. */
    private const array CONSTRUCTS = [Clone_::class, Empty_::class, Eval_::class, Exit_::class, Isset_::class, Print_::class];

    private ?Namespace_ $namespace = null;

    /** @var array<string, Expr> */
    private array $firstUses = [];

    public static function install(): void
    {
        // Pest sets up the shared traverser when it describes its first file, replacing any before it.
        ObjectDescriptionFactory::make(__FILE__);

        ServiceContainer::$nodeTraverser->addVisitor(new self);
    }

    /** @param  array<Node>  $nodes */
    #[Override]
    public function beforeTraverse(array $nodes): null
    {
        $this->release();

        return null;
    }

    #[Override]
    public function enterNode(Node $node): null
    {
        if ($node instanceof Namespace_) {
            $this->release();
            $this->namespace = $node;
        } elseif ($node instanceof Name) {
            $this->firstUses[$node->toString()] ??= new ConstFetch($node);
        } elseif ($node instanceof Expr && in_array($node::class, self::CONSTRUCTS, true)) {
            $this->firstUses[PhpCoreExpressions::getName($node)] ??= $node;
        }

        return null;
    }

    private function release(): void
    {
        if ($this->namespace instanceof Namespace_) {
            // The descriptions share this node, so changing it here changes what they hold.
            $this->namespace->stmts = array_map(static fn (Expr $use): Expression => new Expression($use), array_values($this->firstUses));
        }

        $this->namespace = null;
        $this->firstUses = [];
    }
}
