<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Redirects\Pages;

use Capell\Admin\Filament\Actions\CreateAction;
use Capell\Admin\Filament\Concerns\HasImportExportHeaderActions;
use Capell\Admin\Filament\Concerns\HasPrimaryHeaderAction;
use Capell\Admin\Filament\Exports\RedirectExporter;
use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Filament\Resources\Redirects\Actions\SuggestedRedirectsAction;
use Capell\Admin\Filament\Resources\Redirects\RedirectResource;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Core\Enums\RedirectStatusCodeEnum;
use Filament\Actions\ExportAction;
use Filament\Resources\Pages\ManageRecords;
use Filament\Widgets\WidgetConfiguration;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Gate;
use Override;

class ManageRedirects extends ManageRecords
{
    use HasImportExportHeaderActions;
    use HasPrimaryHeaderAction;

    /** @return class-string<RedirectResource> */
    #[Override]
    public static function getResource(): string
    {
        /** @var class-string<RedirectResource> $resource */
        $resource = AdminSurfaceLookup::resource('Redirect');

        return $resource;
    }

    #[Override]
    public function getSubheading(): string|Htmlable|null
    {
        return __('capell-admin::hints.redirects');
    }

    #[Override]
    public function mount(): void
    {
        $this->applyLegacyTabFilter();

        parent::mount();

        if (! request()->boolean('create_redirect')) {
            return;
        }

        $siteId = request()->integer('site_id');
        $languageId = request()->integer('language_id');
        $url = request()->string('url')->toString();
        $targetUrl = request()->string('target_url')->toString();

        $createRedirectData = [
            'site_id' => $siteId !== 0 ? $siteId : null,
            'language_id' => $languageId !== 0 ? $languageId : null,
            'url' => $url !== '' ? $url : null,
            'target_url' => $targetUrl !== '' ? $targetUrl : null,
            'status_code' => request()->integer('status_code', RedirectStatusCodeEnum::Permanent->value),
        ];

        $this->mountAction('create', $createRedirectData);

        if (! is_array($this->mountedActions)) {
            return;
        }

        $mountedActionIndex = array_key_last($this->mountedActions);

        if ($mountedActionIndex === null) {
            return;
        }

        $mountedActionData = $this->mountedActions[$mountedActionIndex]['data'] ?? [];

        if (! is_array($mountedActionData)) {
            $mountedActionData = [];
        }

        $this->mountedActions[$mountedActionIndex]['data'] = [
            ...$mountedActionData,
            ...array_filter(
                $createRedirectData,
                static fn (mixed $value): bool => $value !== null,
            ),
        ];
    }

    #[Override]
    public function getHeaderWidgetsColumns(): int|array
    {
        return 1;
    }

    /** @return list<WidgetConfiguration> */
    #[Override]
    protected function getHeaderWidgets(): array
    {
        return ListKit::headerWidgets(static::getResource());
    }

    protected function createAction(): CreateAction
    {
        // Old addresses are often added several in a row.
        return CreateAction::make()->createAnother();
    }

    #[Override]
    protected function getActions(): array
    {
        // Create stays the one visible button; HasPrimaryHeaderAction puts the rest in the Actions menu.
        return $this->prependImportHeaderAction([
            $this->createAction(),
            ExportAction::make()
                ->authorize(fn (): bool => Gate::allows('export', RedirectResource::getModel()))
                ->visible(fn (): bool => resolve(AdminSettings::class)->enable_import_export)
                ->exporter(RedirectExporter::class),
            SuggestedRedirectsAction::make(),
        ]);
    }

    /**
     * The list once had All, Active, Inactive and Never used tabs. A saved `?tab=` link now
     * applies the matching filter, the same one the stat tiles use.
     */
    private function applyLegacyTabFilter(): void
    {
        $filter = match (request()->string('tab')->toString()) {
            'active' => ['status' => ['value' => '1']],
            'inactive' => ['status' => ['value' => '0']],
            'unused' => ['hit_count_bucket' => ['value' => 'none']],
            default => null,
        };

        if ($filter === null || filled($this->tableFilters)) {
            return;
        }

        $this->tableFilters = $filter;
        $this->activeTab = null;
    }
}
