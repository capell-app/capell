<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Sites\Pages;

use Capell\Admin\Actions\Cache\QueueStaticSiteGenerationAction;
use Capell\Admin\Actions\Sites\BuildSiteDeletionImpactDescriptionAction;
use Capell\Admin\Data\Configurators\ConfiguratorContextData;
use Capell\Admin\Enums\ConfiguratorTypeEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Actions\DeleteAction;
use Capell\Admin\Filament\Actions\ForceDeleteAction;
use Capell\Admin\Filament\Actions\Page\ReplicateSiteAction;
use Capell\Admin\Filament\Actions\Site\CreateSiteAction;
use Capell\Admin\Filament\Actions\Site\ManageSitePermissionsAction;
use Capell\Admin\Filament\Concerns\FixFormDataWithMediaInsideState;
use Capell\Admin\Filament\Concerns\HasConfigurableFormActionPosition;
use Capell\Admin\Filament\Concerns\HasCreateActionOnEditPage;
use Capell\Admin\Filament\Concerns\HasExtensibleRecordHeading;
use Capell\Admin\Filament\Concerns\HasPrimaryHeaderAction;
use Capell\Admin\Filament\Concerns\SavesAllOrNothing;
use Capell\Admin\Filament\Pages\PeoplePage;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Admin\Filament\Resources\Sites\Widgets\SiteAlertsWidget;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\Media\RestoredPhotosMessage;
use Capell\Admin\Support\Notifications\DeletedRecordsMessage;
use Capell\Admin\Support\Schemas\AdminSchemaExtensionPipeline;
use Capell\Core\Actions\DeleteSiteAction;
use Capell\Core\Actions\PreviewSiteDeletionImpactAction;
use Capell\Core\Actions\RestoreSiteAction;
use Capell\Core\Models\Site;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\RestoreAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Attributes\On;
use Override;

/**
 * @property Site $record
 */
#[On('$refresh')]
class EditSite extends EditRecord
{
    use FixFormDataWithMediaInsideState;
    use HasConfigurableFormActionPosition;
    use HasCreateActionOnEditPage;
    use HasExtensibleRecordHeading;
    use HasPrimaryHeaderAction;
    use SavesAllOrNothing;

    /** @return class-string<SiteResource> */
    #[Override]
    public static function getResource(): string
    {
        /** @var class-string<SiteResource> $resource */
        $resource = AdminSurfaceLookup::resource(ResourceEnum::Site);

        return $resource;
    }

    #[Override]
    public function form(Schema $schema): Schema
    {
        $resource = static::getResource();

        return $resource::configuredForm($schema, ConfiguratorContextData::forEdit(
            ConfiguratorTypeEnum::Site,
        ));
    }

    public function getPageTitle(): string|Htmlable
    {
        if (filled(static::$title)) {
            return static::$title;
        }

        return new HtmlString(
            __(
                'capell-admin::heading.edit_site_record',
                [
                    'name' => e(Str::limit($this->recordTitleText(), 40)),
                ],
            ),
        );
    }

    #[Override]
    protected function getAllRelationManagers(): array
    {
        return resolve(AdminSchemaExtensionPipeline::class)
            ->siteRelationManagers($this->record, parent::getAllRelationManagers());
    }

    /** @return array<int, mixed> */
    #[Override]
    protected function getActions(): array
    {
        return $this->getBaseHeaderActions();
    }

    /** @return array<int, mixed> */
    protected function getBaseHeaderActions(): array
    {
        $extenderActions = resolve(AdminSchemaExtensionPipeline::class)->siteHeaderActions();

        return [
            ...$extenderActions,
            RestoreAction::make()
                ->successNotification(RestoredPhotosMessage::addTo(...))
                ->failureNotificationTitle(__('capell-admin::message.restore_cascade_denied'))
                ->using(fn (Site $record): bool => RestoreSiteAction::run($record)),
            DeleteAction::make()
                ->modalDescription(fn (Site $record): string => BuildSiteDeletionImpactDescriptionAction::run(
                    PreviewSiteDeletionImpactAction::run($record),
                ))
                ->using(fn (Site $record): bool => DeleteSiteAction::run($record))
                ->successNotification(DeletedRecordsMessage::afterOne(...)),
            ForceDeleteAction::make(),
            ActionGroup::make([
                ManageSitePermissionsAction::make(),
                Action::make('capellPeople')
                    ->label(__('capell-admin::people.open_from_site'))
                    ->groupedIcon('heroicon-o-users')
                    ->visible(static fn (): bool => PeoplePage::canAccess())
                    ->url(static fn (Site $record): string => PeoplePage::getUrl(['site' => $record->getKey()])),
                CreateSiteAction::make()
                    ->groupedIcon('heroicon-o-plus-circle')
                    ->redirectAfterCreate(),
                ReplicateSiteAction::make()
                    ->hidden($this->record->trashed()),
                Action::make('cache-site')
                    ->label(__('capell-admin::button.cache_site'))
                    ->record($this->getRecord())
                    ->groupedIcon('heroicon-o-arrow-path')
                    ->action(function (Site $record): void {
                        QueueStaticSiteGenerationAction::run($record);

                        Notification::make()
                            ->success()
                            ->title(__('capell-admin::message.cache_site_success'))
                            ->send();
                    }),
            ]),
        ];
    }

    /** @return array<int, mixed> */
    protected function getPositionedFormActions(): array
    {
        return [
            $this->getSaveFormAction(),
            $this->getCancelFormAction(),
        ];
    }

    /** @return array<int, mixed> */
    protected function getPositionedHeaderFormActions(): array
    {
        return [
            $this->getSaveFormAction()
                ->submit(null)
                ->action(function (): void {
                    $this->save();
                }),
            $this->getCancelFormAction(),
        ];
    }

    #[Override]
    protected function getHeaderWidgets(): array
    {
        return [
            SiteAlertsWidget::class,
        ];
    }

    #[Override]
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $stored = is_array($this->record->meta) ? $this->record->meta : [];
        $typed = is_array($data['meta'] ?? null) ? $data['meta'] : [];
        $data = $this->fixFormDataWithMediaInsideState($data);

        // The form holds a part of what is stored with a site. What it has no box for stays as it was.
        $data['meta'] = [...array_diff_key($stored, $typed), ...(is_array($data['meta'] ?? null) ? $data['meta'] : [])];

        return $data;
    }

    protected function afterSave(): void
    {
        $this->notifyEditRecordHeadingSaved();
    }

    private function recordTitleText(): string
    {
        $title = $this->getRecordTitle();

        return $title instanceof Htmlable ? $title->toHtml() : $title;
    }
}
