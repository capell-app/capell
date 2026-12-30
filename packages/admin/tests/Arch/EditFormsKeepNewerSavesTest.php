<?php

declare(strict_types=1);

use Capell\Admin\Filament\Actions\Concerns\KeepsNewerSavesInWindow;
use Capell\Admin\Filament\Actions\EditAction;
use Capell\Admin\Filament\Concerns\KeepsNewerSaves;
use Capell\Admin\Filament\Pages\AbstractAdminSettingsPage;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Filament\Resources\Pages\EditRecord;

/*
 * Two people can have the same form open. A form that saves a whole record, or a page of settings, keeps what the
 * other one saved: it uses SavesAllOrNothing, KeepsNewerSavesStepByStep, or Capell's own EditAction or EditOptionAction.
 */
it('keeps a newer save in every form that edits a record or settings', function (): void {
    $source = dirname(__DIR__, 2) . '/src/';
    $forms = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source . 'Filament', FilesystemIterator::SKIP_DOTS)) as $file) {
        $class = 'Capell\\Admin\\' . str_replace(['/', '.php'], ['\\', ''], substr((string) $file, strlen($source)));

        if ((str_contains((string) $file, '/Pages/')) && class_exists($class) && (is_subclass_of($class, EditRecord::class) || is_a($class, AbstractAdminSettingsPage::class, true))) {
            $forms[] = $class;
        }
    }

    expect($forms)->toContain(EditPage::class)
        ->and(array_values(array_filter($forms, static fn (string $form): bool => ! in_array(KeepsNewerSaves::class, class_uses_recursive($form), true))))->toBe([])
        ->and(class_uses_recursive(EditAction::class))->toContain(KeepsNewerSavesInWindow::class);

    // The page editor compares every autosave itself. Any other form that looks for itself says here why.
    $looksItself = array_filter($forms, static fn (string $form): bool => new ReflectionMethod($form, 'keepsNewerSaves')->getFileName() !== new ReflectionClass(KeepsNewerSaves::class)->getFileName());
    expect(array_values($looksItself))->toBe([EditPage::class]);
});

it('opens no record in a window that forgets the other person', function (): void {
    $windows = [];

    $sources = new AppendIterator;

    foreach (glob(dirname(__DIR__, 3) . '/*/src', GLOB_ONLYDIR) ?: [] as $source) {
        $sources->append(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS)));
    }

    foreach ($sources as $file) {
        $code = (string) file_get_contents((string) $file);

        if (str_contains($code, 'use Filament\Actions\EditAction;') && preg_match('/\bEditAction::make\(/', $code) === 1 || str_contains($code, Filament\Actions\EditAction::class . '::make(')) {
            $windows[] = (string) $file;
        }

        // A plain action that opens with everything a record or a page of settings holds.
        foreach (array_slice(preg_split('/(?=\b\w*Action::make\()/', $code) ?: [], 1) as $action) {
            if (preg_match('/^Action::make\(/', $action) === 1 && preg_match('/->fillForm\(.{0,400}?(attributesToArray\(\)|Settings::class\)->toArray\(\))/s', $action) === 1) {
                $windows[] = (string) $file;
            }
        }

        if (str_contains($code, '->editOptionForm(') && ! str_contains($code, 'EditOptionAction::of(')) {
            $windows[] = (string) $file;
        }
    }

    expect($windows)->toBe([], 'Use EditAction, EditRelatedAction, EditSettingsAction or EditOptionAction of Capell\Admin\Filament\Actions.');
});
