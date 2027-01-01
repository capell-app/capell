<?php

declare(strict_types=1);

use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Illuminate\Support\Facades\File;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\ParserFactory;

const STOPS_THE_WHOLE_SELECTION = 'ValidateForceDeleteAction asks the policy about each record first, and one refusal stops the whole selection.';

/*
 * The right to delete or restore several records at once says nothing about each of them: one can belong to another site,
 * or need the right to publish. So every such action asks the policy about each record, or is named here with the reason.
 */
const BULK_ACTIONS_THAT_DO_NOT_ASK = [
    // '<file> <action>' => 'why nobody can reach a record here that the policy would refuse',
    'packages/admin/src/Filament/Resources/Blueprints/Tables/BlueprintsTable.php ForceDeleteBulkAction' => STOPS_THE_WHOLE_SELECTION,
    'packages/admin/src/Filament/Resources/Languages/Tables/LanguagesTable.php ForceDeleteBulkAction' => STOPS_THE_WHOLE_SELECTION,
    'packages/admin/src/Filament/Resources/Pages/Tables/PagesTable.php RestorePageBulkAction' => 'RestorePageCascadeAction asks the policy about each page while it holds the lock on it.',
    'packages/admin/src/Filament/Resources/Sites/Tables/SiteDomainsTable.php ForceDeleteBulkAction' => STOPS_THE_WHOLE_SELECTION,
    'packages/admin/src/Filament/Resources/Themes/Tables/ThemesTable.php ForceDeleteBulkAction' => STOPS_THE_WHOLE_SELECTION,
];

/** @return list<string> the actions in this source that delete or restore several records and do not ask about each */
function bulkActionsThatDoNotAsk(string $source): array
{
    $nodes = new NodeTraverser(new NameResolver, new ParentConnectingVisitor)
        ->traverse(new ParserFactory()->createForNewestSupportedVersion()->parse($source) ?? []);
    $found = [];

    foreach ((new NodeFinder)->findInstanceOf($nodes, StaticCall::class) as $make) {
        $class = $make->class instanceof Name ? $make->class->toString() : '';

        if (! array_any([DeleteBulkAction::class, RestoreBulkAction::class, ForceDeleteBulkAction::class], static fn (string $action): bool => is_a($class, $action, true))) {
            continue;
        }

        $asks = false;

        for ($call = $make->getAttribute('parent'), $inner = $make; $call instanceof MethodCall && $call->var === $inner; $inner = $call, $call = $call->getAttribute('parent')) {
            $asks = $asks || ($call->name instanceof Identifier && $call->name->toString() === 'authorizeIndividualRecords');
        }

        if (! $asks) {
            $found[] = class_basename($class);
        }
    }

    return $found;
}

it('asks about each record before several are deleted or restored at once', function (): void {
    $root = dirname(__DIR__, 4);
    $unasked = [];

    foreach (File::glob($root . '/packages/*/src') as $directory) {
        foreach (File::allFiles($directory) as $file) {
            $source = $file->getExtension() === 'php' ? $file->getContents() : '';

            if (! str_contains($source, 'BulkAction')) {
                continue;
            }

            foreach (bulkActionsThatDoNotAsk($source) as $action) {
                $unasked[substr($file->getPathname(), strlen($root) + 1) . ' ' . $action] = $action;
            }
        }
    }

    expect(array_diff_key($unasked, BULK_ACTIONS_THAT_DO_NOT_ASK))->toBe([], 'Add ->authorizeIndividualRecords(...) to these actions, or say in this test why they need none.')
        ->and(array_diff_key(BULK_ACTIONS_THAT_DO_NOT_ASK, $unasked))->toBe([], 'These reasons are no longer needed.');
});

it('notices an action that does not ask', function (string $action, int $found): void {
    $source = '<?php use Filament\Actions\DeleteBulkAction; use Filament\Actions\RestoreBulkAction; return [' . $action . '];';

    expect(bulkActionsThatDoNotAsk($source))->toHaveCount($found);
})->with([
    'nothing said' => ['DeleteBulkAction::make()', 1],
    'other settings only' => ["RestoreBulkAction::make('restore')->label('Restore')", 1],
    'asked' => ["DeleteBulkAction::make()->label('Delete')->authorizeIndividualRecords('delete')->color('danger')", 0],
    'one of two' => ["DeleteBulkAction::make()->authorizeIndividualRecords('delete'), RestoreBulkAction::make()", 1],
]);
