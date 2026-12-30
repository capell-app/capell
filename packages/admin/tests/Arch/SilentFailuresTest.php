<?php

declare(strict_types=1);

use Capell\Admin\Testing\Filament\SilentFailures;

it('never lets something fail in front of a person without a reason', function (): void {
    $folders = array_values(array_filter(glob(dirname(__DIR__, 3) . '/*/src') ?: [], is_dir(...)));

    expect($folders)->not->toBeEmpty()
        ->and(SilentFailures::in($folders, except: [
            'MarketplaceConnectionFormModel.php' => 'Every way a connection can fail has a sentence of its own, and the log has the detail.',
            'MarketplaceAccountConnectionCallbackController.php' => 'It says why the connection was refused, and the log has the detail.',
            'Testing/Filament/AdminListSweep.php' => 'It leaves the reason out on purpose, to see whether the list still says one.',
        ]))->toBe([]);
});

it('finds a failure without a reason', function (string $source, bool $isSilent): void {
    expect(SilentFailures::inSource($source) !== [])->toBe($isSilent);
})->with([
    'a record only counted as failed' => ['<?php $action->reportBulkProcessingFailure();', true],
    'a record with its reason' => ['<?php $action->reportBulkProcessingFailure("in-use", $why);', false],
    'any error behind a message of its own' => ['<?php try { a(); } catch (Throwable $e) { if (b()) { c(); } Notification::make()->title("Failed")->send(); }', true],
    'any error with its reason' => ['<?php try { a(); } catch (Throwable $e) { Notification::make()->title("Failed")->body(FailureReason::of($e)->toHtml())->send(); }', false],
    'a refusal that is expected' => ['<?php try { a(); } catch (OrderRefused $e) { Notification::make()->title($e->why())->send(); }', false],
]);

it('finds a delete whose work does not answer', function (string $work, bool $reported): void {
    $source = "<?php\nDeleteAction::make('delete')\n->label('Delete')\n->using({$work}),\nEditAction::make()->using(function (\$record): void {})";

    expect(SilentFailures::inSource($source) !== [])->toBe($reported);
})->with([
    'nothing' => ['function (Rule $record): void { $record->delete(); }', true],
    'nothing, and it does not say so' => ['function (Rule $record) { $record->delete(); }', true],
    'true' => ['function (Rule $record): bool { $record->delete(); return true; }', false],
]);
