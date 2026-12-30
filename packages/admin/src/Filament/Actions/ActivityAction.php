<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Actions;

use Capell\Admin\Filament\RelationManagers\ActivityHistoryRelationManager;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Livewire\Component;
use Override;

/**
 * What happened to one record, in a drawer from the "More" menu of its page.
 * Activity is a look back, so it never takes a tab beside what people work on.
 */
class ActivityAction extends Action
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->label(__('capell-admin::activity.relation_title'))
            ->groupedIcon(Heroicon::OutlinedClock)
            ->visible(static fn (Model $record, Component $livewire): bool => ActivityHistoryRelationManager::canViewForRecord($record, $livewire::class))
            ->slideOver()
            ->modalHeading(__('capell-admin::activity.relation_title'))
            ->modalContent(static function (Model $record, Component $livewire): View {
                /** @var view-string $view */
                $view = 'capell-admin::filament.actions.activity';

                return view($view, ['record' => $record, 'pageClass' => $livewire::class]);
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('capell-admin::button.close'));
    }

    #[Override]
    public static function getDefaultName(): string
    {
        return 'activity';
    }
}
