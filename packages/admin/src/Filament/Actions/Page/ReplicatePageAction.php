<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Actions\Page;

use Capell\Admin\Filament\Actions\Concerns\CanReplicatePage;
use Capell\Core\Models\Page;
use Filament\Actions\ReplicateAction;
use Filament\Support\Enums\Width;
use Override;

class ReplicatePageAction extends ReplicateAction
{
    use CanReplicatePage;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->slideOver()
            ->groupedIcon('heroicon-o-square-2-stack')
            ->modalWidth(Width::ScreenLarge)
            ->closeModalByClickingAway(false)
            ->successNotificationTitle(fn (self $action): string => $action->replicatePageSuccessTitle())
            ->successRedirectUrl(fn (self $action, Page $replica): string => $action->replicaEditUrl($replica))
            ->schema($this->replicatePageSchema(...))
            ->fillForm($this->replicatePageFillForm(...))
            ->action($this->replicatePageAction(...));
    }
}
