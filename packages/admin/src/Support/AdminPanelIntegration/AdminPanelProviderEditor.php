<?php

declare(strict_types=1);

namespace Capell\Admin\Support\AdminPanelIntegration;

use Capell\Admin\Data\AdminPanelIntegration\AdminPanelChangeResultData;
use Capell\Admin\Enums\AdminPanelChangeStatus;
use Capell\Admin\Enums\AdminPanelFailureCategory;
use Capell\Admin\Enums\FilamentColorEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Filament\Plugin\CapellAdminPlugin;
use Capell\Admin\Http\Middleware\SetSitePermissionScope;
use Capell\Core\Support\Install\PanelProviderWriter;
use Capell\Core\Support\Patching\PhpComments;
use Capell\Core\Support\Patching\PhpFileEditor;
use Filament\Http\Middleware\Authenticate;
use PhpParser\Comment;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayItem;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;

final class AdminPanelProviderEditor
{
    private const string DOCS_URL = 'https://capellcms.com/docs/admin-setup';

    /** The entries that Filament writes into the lists of a new panel. */
    private const array FILAMENT_ENTRIES = ['AccountWidget', 'Authenticate', 'Dashboard', 'FilamentInfoWidget'];

    private readonly PhpFileEditor $editor;

    /** The panel's settings without the comments. */
    private readonly string $code;

    private ?Return_ $panelReturn = null;

    public function __construct(private readonly string $panelPath)
    {
        $this->editor = new PhpFileEditor($panelPath);
        $this->code = PhpComments::strip($this->editor->originalContent());
    }

    /**
     * @param  array<int, array{in: string, for: string}>  $discoverConfigurators
     */
    public function addPlugin(array $discoverConfigurators): AdminPanelChangeResultData
    {
        if ($this->hasCapellAdminPluginCall()) {
            return $this->alreadyApplied('plugin', 'CapellAdminPlugin is already registered.');
        }

        $return = $this->editablePanelReturn();
        if (! $return instanceof Return_) {
            return $this->manual('plugin', 'Add CapellAdminPlugin::make()->discoverConfigurators(...) manually.');
        }

        $this->editor->addUseStatements([CapellAdminPlugin::class]);

        $plugin = new StaticCall(new Name('CapellAdminPlugin'), 'make');

        foreach ($discoverConfigurators === [] ? $this->defaultDiscoverConfigurators() : $discoverConfigurators as $configurator) {
            $plugin = new MethodCall($plugin, 'discoverConfigurators', [
                new Arg(new FuncCall(new Name('app_path'), [new Arg(new String_($configurator['in']))]), false, false, [], new Identifier('in')),
                new Arg(new String_($configurator['for']), false, false, [], new Identifier('for')),
            ]);
        }

        if (! $this->appendPanelMethodCall($return, 'plugin', [new Arg($plugin)])) {
            return $this->manual('plugin', 'Add CapellAdminPlugin::make()->discoverConfigurators(...) manually.');
        }

        return $this->applied('plugin', 'Added Capell admin plugin.');
    }

    public function addColors(): AdminPanelChangeResultData
    {
        if ($this->hasMethodCall('colors')) {
            return $this->alreadyApplied('colors', 'Panel already defines colors.');
        }

        $return = $this->editablePanelReturn();
        if (! $return instanceof Return_) {
            return $this->manual('colors', 'Add ->colors(FilamentColorEnum::colors()) manually.');
        }

        $this->editor->addUseStatements([FilamentColorEnum::class]);
        if (! $this->appendPanelMethodCall($return, 'colors', [
            new Arg(new StaticCall(new Name('FilamentColorEnum'), 'colors')),
        ])) {
            return $this->manual('colors', 'Add ->colors(FilamentColorEnum::colors()) manually.');
        }

        return $this->applied('colors', 'Added Capell colors.');
    }

    public function addWidgets(): AdminPanelChangeResultData
    {
        if (str_contains($this->code, 'CapellAdmin::getWidgets()')) {
            return $this->alreadyApplied('widgets', 'Capell widgets are already registered.');
        }

        $return = $this->editablePanelReturn();
        if (! $return instanceof Return_ || $this->isSwitchedOffAboveOwnEntry($return, 'CapellAdmin::getWidgets()')) {
            return $this->manual('widgets', 'Add ->widgets([...CapellAdmin::getWidgets()]) manually.');
        }

        $this->editor->addUseStatements([CapellAdmin::class]);
        $existingWidgets = $this->findMethodCall('widgets');
        $spreadWidgets = new ArrayItem(new StaticCall(new Name('CapellAdmin'), 'getWidgets'), null, false, [], true);

        $existingWidgetsArray = $existingWidgets instanceof MethodCall ? $this->firstArrayArgument($existingWidgets) : null;

        if ($existingWidgetsArray instanceof Array_) {
            $existingWidgetsArray->items[] = $spreadWidgets;

            return $this->applied('widgets', 'Added Capell widgets to existing widgets array.');
        }

        if ($existingWidgets instanceof MethodCall) {
            return $this->manual('widgets', 'Add ...CapellAdmin::getWidgets() to the existing widgets configuration.');
        }

        if (! $this->appendPanelMethodCall($return, 'widgets', [
            new Arg(new Array_([$spreadWidgets])),
        ])) {
            return $this->manual('widgets', 'Add ->widgets([...CapellAdmin::getWidgets()]) manually.');
        }

        return $this->applied('widgets', 'Added Capell widgets.');
    }

    public function addDashboardPage(): AdminPanelChangeResultData
    {
        if (str_contains($this->code, 'CapellDashboard::class')) {
            return $this->alreadyApplied('dashboard', 'Capell dashboard is already registered.');
        }

        $return = $this->editablePanelReturn();
        if (! $return instanceof Return_ || $this->isSwitchedOffAboveOwnEntry($return, 'CapellDashboard::class')) {
            return $this->manual('dashboard', 'Add CapellDashboard::class to the panel pages manually.');
        }

        $this->editor->addUseStatements([CapellDashboard::class]);
        $existingPages = $this->findMethodCall('pages');
        $dashboardPage = new ArrayItem(new ClassConstFetch(new Name('CapellDashboard'), 'class'));

        $existingPagesArray = $existingPages instanceof MethodCall ? $this->firstArrayArgument($existingPages) : null;

        if ($existingPagesArray instanceof Array_) {
            $existingPagesArray->items = array_values(array_filter(
                $existingPagesArray->items,
                fn (?ArrayItem $item): bool => ! $this->isDefaultFilamentDashboardPage($item),
            ));
            $existingPagesArray->items[] = $dashboardPage;

            return $this->applied('dashboard', 'Added Capell dashboard to existing pages array.');
        }

        if ($existingPages instanceof MethodCall) {
            return $this->manual('dashboard', 'Add CapellDashboard::class to the existing pages configuration.');
        }

        if (! $this->appendPanelMethodCall($return, 'pages', [
            new Arg(new Array_([$dashboardPage])),
        ])) {
            return $this->manual('dashboard', 'Add CapellDashboard::class to the panel pages manually.');
        }

        return $this->applied('dashboard', 'Added Capell dashboard.');
    }

    public function addNavigation(): AdminPanelChangeResultData
    {
        $hasItems = str_contains($this->code, 'CapellAdmin::getNavigationItems()');
        $hasGroups = str_contains($this->code, 'CapellAdmin::getNavigationGroups()');

        if ($hasItems && $hasGroups) {
            return $this->alreadyApplied('navigation', 'Capell navigation is already registered.');
        }

        $return = $this->editablePanelReturn();
        if (! $return instanceof Return_) {
            return $this->manual('navigation', 'Add Capell navigation items and groups manually.');
        }

        $hasNavigationItems = $this->hasMethodCall('navigationItems');
        $hasNavigationGroups = $this->hasMethodCall('navigationGroups');

        if (($hasNavigationItems && ! $hasItems) || ($hasNavigationGroups && ! $hasGroups)) {
            return $this->manual('navigation', 'Merge CapellAdmin::getNavigationItems() and CapellAdmin::getNavigationGroups() into the existing navigation configuration manually.');
        }

        $this->editor->addUseStatements([CapellAdmin::class]);

        if (! $hasNavigationItems && ! $this->appendPanelMethodCall($return, 'navigationItems', [
            new Arg(new StaticCall(new Name('CapellAdmin'), 'getNavigationItems')),
        ])) {
            return $this->manual('navigation', 'Add Capell navigation items and groups manually.');
        }

        if (! $hasNavigationGroups && ! $this->appendPanelMethodCall($return, 'navigationGroups', [
            new Arg(new StaticCall(new Name('CapellAdmin'), 'getNavigationGroups')),
        ])) {
            return $this->manual('navigation', 'Add Capell navigation items and groups manually.');
        }

        return $this->applied('navigation', 'Added Capell navigation items and groups.');
    }

    public function addSitePermissionScopeMiddleware(): AdminPanelChangeResultData
    {
        if (str_contains($this->code, 'SetSitePermissionScope::class')) {
            return $this->alreadyApplied('site-permission-scope', 'Site permission scope middleware is already registered.');
        }

        $return = $this->editablePanelReturn();
        if (! $return instanceof Return_ || $this->isSwitchedOffAboveOwnEntry($return, 'SetSitePermissionScope::class')) {
            return $this->manual('site-permission-scope', 'Add SetSitePermissionScope::class to the panel authMiddleware array manually with isPersistent: true.');
        }

        $siteScopeMiddleware = new ArrayItem(new ClassConstFetch(new Name('SetSitePermissionScope'), 'class'));

        $this->editor->addUseStatements([
            Authenticate::class,
            SetSitePermissionScope::class,
        ]);

        $authMiddleware = $this->findMethodCall('authMiddleware') instanceof MethodCall
            ? []
            : [new ArrayItem(new ClassConstFetch(new Name('Authenticate'), 'class'))];

        if (! $this->appendPanelMethodCall($return, 'authMiddleware', [
            new Arg(new Array_([...$authMiddleware, $siteScopeMiddleware])),
            new Arg(new ConstFetch(new Name('true')), false, false, [], new Identifier('isPersistent')),
        ])) {
            return $this->manual('site-permission-scope', 'Add SetSitePermissionScope::class to the panel authMiddleware array manually with isPersistent: true.');
        }

        return $this->applied('site-permission-scope', 'Added persistent site permission scope middleware.');
    }

    public function backup(): string
    {
        return $this->editor->backup();
    }

    public function save(): void
    {
        resolve(PanelProviderWriter::class)->save($this->panelPath, $this->editor->originalContent(), $this->preview());
    }

    public function preview(): string
    {
        return $this->formatPanelChain($this->editor->print());
    }

    public function path(): string
    {
        return $this->panelPath;
    }

    private function isDefaultFilamentDashboardPage(?ArrayItem $item): bool
    {
        if (! $item instanceof ArrayItem || ! $item->value instanceof ClassConstFetch) {
            return false;
        }

        $class = $item->value->class;

        if (! $class instanceof Name) {
            return false;
        }

        return $class->toString() === 'Dashboard'
            && str_contains($this->code, 'use Filament\\Pages\\Dashboard;');
    }

    /** Whether a comment names the setting right above an entry of the panel's own. */
    private function isSwitchedOffAboveOwnEntry(Return_ $return, string $setting): bool
    {
        return array_any(
            (new NodeFinder)->findInstanceOf([$return], ArrayItem::class),
            static fn (ArrayItem $item): bool => array_any($item->getComments(), static fn (Comment $comment): bool => str_contains($comment->getText(), $setting))
                && ! ($item->value instanceof ClassConstFetch
                    && $item->value->class instanceof Name
                    && in_array($item->value->class->getLast(), self::FILAMENT_ENTRIES, true)),
        );
    }

    /**
     * @param  list<Arg>  $args
     */
    private function appendPanelMethodCall(Return_ $return, string $method, array $args): bool
    {
        if (! $return->expr instanceof Expr) {
            return false;
        }

        $return->expr = new MethodCall($return->expr, $method, $args);

        return true;
    }

    /**
     * @return array<int, array{in: string, for: string}>
     */
    private function defaultDiscoverConfigurators(): array
    {
        return [['in' => 'Filament/Configurators', 'for' => 'App\\Filament\\Configurators']];
    }

    private function editablePanelReturn(): ?Return_
    {
        if ($this->panelReturn instanceof Return_) {
            return $this->panelReturn;
        }

        $class = $this->editor->findClass();
        if (! $class instanceof Class_) {
            return null;
        }

        $panelMethod = $this->editor->findMethodInClass($class->name?->name, 'panel');
        if ($panelMethod?->stmts === null || count($panelMethod->stmts) !== 1) {
            return null;
        }

        $statement = $panelMethod->stmts[0];
        if (! $statement instanceof Return_ || ! $statement->expr instanceof MethodCall) {
            return null;
        }

        $this->panelReturn = $statement;

        return $this->panelReturn;
    }

    private function hasMethodCall(string $method): bool
    {
        return $this->findMethodCall($method) instanceof MethodCall;
    }

    private function findMethodCall(string $method): ?MethodCall
    {
        $return = $this->editablePanelReturn();
        $methodCall = $return?->expr;

        while ($methodCall instanceof MethodCall) {
            if ($methodCall->name instanceof Identifier && $methodCall->name->name === $method) {
                return $methodCall;
            }

            $methodCall = $methodCall->var;
        }

        return null;
    }

    private function hasCapellAdminPluginCall(): bool
    {
        $methodCall = $this->editablePanelReturn()?->expr;

        while ($methodCall instanceof MethodCall) {
            $argument = $methodCall->args[0] ?? null;

            if ($methodCall->name instanceof Identifier
                && $methodCall->name->name === 'plugin'
                && $argument instanceof Arg
                && $this->usesCapellAdminPluginFactory($argument->value)) {
                return true;
            }

            $methodCall = $methodCall->var;
        }

        return false;
    }

    private function usesCapellAdminPluginFactory(Expr $expression): bool
    {
        while ($expression instanceof MethodCall) {
            $expression = $expression->var;
        }

        return $expression instanceof StaticCall
            && $expression->class instanceof Name
            && in_array($expression->class->toString(), ['CapellAdminPlugin', CapellAdminPlugin::class], true)
            && $expression->name instanceof Identifier
            && $expression->name->name === 'make';
    }

    private function firstArrayArgument(MethodCall $methodCall): ?Array_
    {
        $argument = $methodCall->args[0] ?? null;

        if (! $argument instanceof Arg || ! $argument->value instanceof Array_) {
            return null;
        }

        return $argument->value;
    }

    private function formatPanelChain(string $contents): string
    {
        return (string) preg_replace_callback(
            '/return\s+\$panel(?P<chain>.*?);/s',
            function (array $matches): string {
                // Comments and strings keep their own line breaks.
                $chain = preg_replace(
                    '~(?:(?://|\#(?!\[))[^\n]*+|/\*.*?\*/|\'(?:\\\\.|[^\'\\\\])*+\'|"(?:\\\\.|[^"\\\\])*+")(*SKIP)(*FAIL)|\)->~s',
                    ")\n            ->",
                    $matches['chain'],
                );
                $chain = preg_replace(
                    '/CapellAdminPlugin::make\(\)\n {12}->discoverConfigurators/',
                    "CapellAdminPlugin::make()\n                ->discoverConfigurators",
                    (string) $chain,
                );

                return 'return $panel' . $chain . ';';
            },
            $contents,
        );
    }

    private function applied(string $change, string $message): AdminPanelChangeResultData
    {
        return new AdminPanelChangeResultData($change, AdminPanelChangeStatus::Applied, $message);
    }

    private function alreadyApplied(string $change, string $message): AdminPanelChangeResultData
    {
        return new AdminPanelChangeResultData($change, AdminPanelChangeStatus::AlreadyApplied, $message);
    }

    private function manual(string $change, string $message): AdminPanelChangeResultData
    {
        return new AdminPanelChangeResultData(
            $change,
            AdminPanelChangeStatus::Manual,
            $message,
            AdminPanelFailureCategory::UnsupportedShape,
            self::DOCS_URL,
        );
    }
}
