<?php

declare(strict_types=1);

namespace Capell\Core\Support\Install\Patches;

use Capell\Core\Support\Install\PanelProviderTargetResolver;
use Capell\Core\Support\Install\PanelProviderWriter;
use Capell\Core\Support\Patching\Patch;
use Capell\Core\Support\Patching\PatchStatus;
use Capell\Core\Support\Patching\PhpFileEditor;
use Override;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;
use RuntimeException;

/**
 * The one change an embedded install makes to the host's panel: `->plugin(CapellAdminPlugin::make()->embedded())`
 * at the end of the panel chain, and its `use` line. Core cannot import Admin, so the plugin is named by string.
 */
final readonly class EmbeddedPanelPluginPatch implements Patch
{
    public const string PLUGIN_CLASS = 'Capell\\Admin\\Filament\\Plugin\\CapellAdminPlugin';

    private const string PLUGIN_SHORT_NAME = 'CapellAdminPlugin';

    public function __construct(private ?string $providerPath) {}

    #[Override]
    public function id(): string
    {
        return 'embedded-panel-plugin-patch';
    }

    #[Override]
    public function group(): string
    {
        return 'providers';
    }

    #[Override]
    public function label(): string
    {
        return __('capell-core::install.patches.embedded_panel_plugin_label');
    }

    #[Override]
    public function description(): string
    {
        return __('capell-core::install.patches.embedded_panel_plugin_description');
    }

    #[Override]
    public function docUrl(): ?string
    {
        return null;
    }

    #[Override]
    public function defaultEnabled(): bool
    {
        return true;
    }

    #[Override]
    public function probe(): PatchStatus
    {
        $path = $this->target();
        if ($path === null) {
            return PatchStatus::Unsupported;
        }

        $editor = new PhpFileEditor($path);
        $return = $this->panelReturn($editor);
        $plugin = $this->capellPluginCall($editor);

        if ($plugin instanceof Expr) {
            return $this->callsEmbedded($plugin) ? PatchStatus::AlreadyApplied : PatchStatus::Customised;
        }

        return $return instanceof Return_ ? PatchStatus::Applicable : PatchStatus::Customised;
    }

    #[Override]
    public function reason(): ?string
    {
        return match ($this->probe()) {
            PatchStatus::Unsupported => (string) __('capell-core::install.embedded.patch_no_target'),
            PatchStatus::Customised => (string) __('capell-core::install.embedded.patch_customised'),
            default => null,
        };
    }

    #[Override]
    public function apply(): void
    {
        $path = $this->target();
        throw_unless($path !== null && $this->probe() === PatchStatus::Applicable, RuntimeException::class, 'Cannot apply patch when status is: ' . $this->probe()->value);

        $editor = new PhpFileEditor($path);
        $return = $this->panelReturn($editor);
        throw_unless($return instanceof Return_ && $return->expr instanceof Expr, RuntimeException::class, 'The panel() method of ' . $path . ' cannot be edited.');

        $editor->addUseStatements([self::PLUGIN_CLASS]);
        $plugin = new MethodCall(new StaticCall(new Name(self::PLUGIN_SHORT_NAME), 'make'), 'embedded');
        $return->expr = new MethodCall($return->expr, 'plugin', [new Arg($plugin)]);

        // Only the new call goes on its own line; the rest of the host's file keeps its formatting.
        $contents = str_replace(
            ')->plugin(' . self::PLUGIN_SHORT_NAME . '::make()->embedded());',
            ")\n            ->plugin(" . self::PLUGIN_SHORT_NAME . '::make()->embedded());',
            $editor->print(),
        );

        resolve(PanelProviderWriter::class)->save($path, $editor->originalContent(), $contents);
    }

    public function target(): ?string
    {
        return resolve(PanelProviderTargetResolver::class)->resolve($this->providerPath)[0] ?? null;
    }

    /** The `return $panel->...;` that is the only statement of panel(), which is the shape the patch can edit. */
    private function panelReturn(PhpFileEditor $editor): ?Return_
    {
        $class = $editor->findClass();
        if (! $class instanceof Class_) {
            return null;
        }

        $method = $editor->findMethodInClass($class->name?->name, 'panel');
        if ($method?->stmts === null || count($method->stmts) !== 1) {
            return null;
        }

        $statement = $method->stmts[0];

        return $statement instanceof Return_ && $statement->expr instanceof MethodCall ? $statement : null;
    }

    /** Searched across the whole file: a panel() the patch cannot edit may still register the plugin. */
    private function capellPluginCall(PhpFileEditor $editor): ?Expr
    {
        foreach (new NodeFinder()->findInstanceOf($editor->getAst(), MethodCall::class) as $call) {
            $argument = $call->args[0] ?? null;
            if ($call->name instanceof Identifier && $call->name->name === 'plugin'
                && $argument instanceof Arg && $this->makesCapellPlugin($argument->value)) {
                return $argument->value;
            }
        }

        return null;
    }

    private function makesCapellPlugin(Expr $expression): bool
    {
        while ($expression instanceof MethodCall) {
            $expression = $expression->var;
        }

        return $expression instanceof StaticCall
            && $expression->class instanceof Name
            && in_array(ltrim($expression->class->toString(), '\\'), [self::PLUGIN_SHORT_NAME, self::PLUGIN_CLASS], true)
            && $expression->name instanceof Identifier
            && $expression->name->name === 'make';
    }

    private function callsEmbedded(Expr $expression): bool
    {
        while ($expression instanceof MethodCall) {
            if ($expression->name instanceof Identifier && $expression->name->name === 'embedded') {
                return true;
            }

            $expression = $expression->var;
        }

        return false;
    }
}
