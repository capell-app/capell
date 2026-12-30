<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Concerns\Validate;

use Capell\Admin\Actions\ContentGraph\ValidateContentDeleteImpactAction;
use Capell\Admin\Filament\Contracts\ValidatesDelete;
use Capell\Core\Actions\GetResourceFromBlueprintAction;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * @phpstan-require-implements ValidatesDelete
 */
trait PageValidation
{
    /**
     * @param  Page  $record
     */
    public function validateDelete(Model $record): bool
    {
        if (! $record instanceof Page) {
            return true;
        }

        $blueprint = $record->blueprint;

        if (! $blueprint instanceof Blueprint) {
            return true;
        }

        if ($this->typeKeepsPage($record, $blueprint)) {
            Notification::make('page_not_deletable')
                ->warning()
                ->title(__(
                    'capell-admin::message.page_not_deletable',
                    ['name' => e($record->name)],
                ))
                ->body(__(
                    'capell-admin::message.page_page_type_not_deletable',
                    ['name' => e($blueprint->name)],
                ))
                ->send();

            return false;
        }

        if ($record->canonicalPages()->exists()) {
            Notification::make('page_not_deletable')
                ->warning()
                ->title(__(
                    'capell-admin::message.page_not_deletable',
                    ['name' => e($record->name)],
                ))
                ->body(__(
                    'capell-admin::message.canonical_page_not_deletable',
                    ['count' => SiteAccess::current()->scope($record->canonicalPages()->getQuery())->count()],
                ))
                ->actions([
                    Action::make('pages')
                        ->label(__('capell-admin::button.view_pages'))
                        ->button()
                        ->url(function () use ($record, $blueprint): ?string {
                            $resource = GetResourceFromBlueprintAction::run($blueprint);

                            if ($resource === null) {
                                return null;
                            }

                            return $resource::getUrl(
                                'index',
                                ['filters[filter][canonical_page_id]' => $record->id],
                            );
                        }),
                ])
                ->send();

            return false;
        }

        $deleteImpact = ValidateContentDeleteImpactAction::run($record);

        if (! $deleteImpact->allowed) {
            Notification::make('page_graph_dependencies_not_deletable')
                ->warning()
                ->title(__('capell-admin::message.content_graph_delete_blocked'))
                ->body(trans_choice('capell-admin::message.content_graph_delete_blocked_info', $deleteImpact->blockingCount, [
                    'count' => $deleteImpact->blockingCount,
                    'name' => e($record->name),
                ]))
                ->send();

            return false;
        }

        return true;
    }

    /**
     * The type protects a live page. One that is already deleted can go for good, or its site never could.
     * Capell and its packages store the setting in `meta`, for "Page not found" and the like; a value in `admin` wins.
     */
    private function typeKeepsPage(Page $page, Blueprint $type): bool
    {
        if ($page->trashed()) {
            return false;
        }

        if (isset($type->admin['deletable'])) {
            return $type->admin['deletable'] === false;
        }

        return ($type->meta['deletable'] ?? true) === false && ! $this->isSpareCopy($page);
    }

    /** An older published page of the same type serves the site in every language this one has. */
    private function isSpareCopy(Page $page): bool
    {
        $older = SiteAccess::current()->query($page::class)
            ->where('site_id', $page->site_id)
            ->where('blueprint_id', $page->blueprint_id)
            ->where($page->getKeyName(), '<', $page->getKey())
            ->publishedDate();

        foreach ($page->translations()->pluck('language_id') as $languageId) {
            $older->whereHas('translations', static fn (Builder $query): Builder => $query->where('language_id', $languageId));
        }

        return $older->exists();
    }
}
