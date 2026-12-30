<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms;

use Capell\Admin\Filament\Actions\EditOptionAction;
use Capell\Admin\Filament\Resources\Themes\Schemas\ThemeForm;
use Capell\Admin\Filament\Resources\Themes\Tables\ThemesTable;
use Capell\Core\Models\Theme;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Override;

class ThemeSelect extends CapellSelect
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-admin::form.theme'))
            ->relationship(
                name: 'theme',
                titleAttribute: 'name',
                modifyQueryUsing: fn (Builder $query) => $query->enabled()->ordered(),
            )
            ->getOptionLabelFromRecordUsing(fn (Theme $record): string => self::optionLabel($record))
            ->allowHtml()
            ->autoDefault();
    }

    /**
     * The theme's name, with its preview as a small icon in front when it has one.
     */
    public static function optionLabel(Theme $theme): string
    {
        $admin = is_array($theme->admin) ? $theme->admin : [];
        $image = is_string($admin['image'] ?? null) && $admin['image'] !== ''
            ? $admin['image']
            : $theme->readyGeneratedImage();

        if ($image === null) {
            return e($theme->name);
        }

        // On one line, also where the page's stylesheet makes every picture a block.
        return '<span style="display:inline-flex;align-items:center;gap:0.5rem">'
            . '<img src="' . e(Storage::disk('public')->url($image)) . '" alt="" width="20" height="20" style="flex:none" />'
            . '<span>' . e($theme->name) . '</span></span>';
    }

    public function withCreateForm(): self
    {
        return $this->createOptionForm(fn (Schema $schema): Schema => ThemeForm::configure($schema->model(Theme::class)))
            ->createOptionAction(
                fn (Action $action): Action => $action
                    ->authorize(fn (): bool => Gate::allows('create', Theme::class))
                    ->before(fn () => Gate::authorize('create', Theme::class))
                    ->modalHeading(__('capell-admin::form.theme'))
                    ->modalWidth(Width::ScreenLarge)
                    ->successNotificationTitle(
                        fn (Action $action): string => __(
                            'capell-admin::notification.created_successfully',
                            ['name' => $this->modalHeadingText($action)],
                        ),
                    )
                    ->after(function (Action $action): void {
                        $action->success();
                    }),
            );
    }

    public function withEditForm(): self
    {
        return $this->fillEditOptionActionFormUsing(
            function (Select $component): array {
                $theme = $component->getSelectedRecord();

                return $theme instanceof Theme ? ThemesTable::editorRecordData($theme, $theme->attributesToArray()) : [];
            },
        )
            ->editOptionForm(fn (Schema $schema): Schema => ThemeForm::configure($schema->model($this->getSelectedRecord() ?? Theme::class)))
            ->editOptionAction(
                fn (self $component): Action => EditOptionAction::of($component)
                    ->authorize(fn (): bool => ($theme = $this->getSelectedRecord()) instanceof Theme && Gate::allows('update', $theme))
                    ->before(fn () => Gate::authorize('update', $this->getSelectedRecord() ?? Theme::class))
                    ->modalHeading(__('capell-admin::form.theme'))
                    ->modalWidth(Width::ScreenLarge)
                    ->successNotificationTitle(
                        fn (Action $action): string => __(
                            'capell-admin::notification.updated_successfully',
                            ['name' => $this->modalHeadingText($action)],
                        ),
                    )
                    ->after(function (Action $action): void {
                        $action->success();
                    }),
            );
    }

    private function modalHeadingText(Action $action): string
    {
        $heading = $action->getModalHeading();

        return $heading instanceof Htmlable ? $heading->toHtml() : $heading;
    }
}
