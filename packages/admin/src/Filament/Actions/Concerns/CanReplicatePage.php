<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Actions\Concerns;

use Capell\Admin\Actions\ReplicatePageAction;
use Capell\Admin\Contracts\Extenders\PageCopyFormExtender;
use Capell\Admin\Data\Configurators\ConfiguratorContextData;
use Capell\Admin\Enums\ConfiguratorTypeEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Actions;
use Capell\Admin\Filament\Components\Forms\Page\TranslationsRepeater;
use Capell\Admin\Filament\Configurators\Pages\DefaultPageConfigurator;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\Configurators\ConfiguratorResolver;
use Capell\Admin\Support\Editor\StoredHtml\StoredHtmlDocument;
use Capell\Admin\Support\Filament\RawState;
use Capell\Admin\Support\Pages\PagePublishSentinel;
use Capell\Core\Exceptions\PageUrlCollisionException;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\Core\Support\PageTree\PageTreeLock;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Closure;
use DateTimeInterface;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\RichEditor;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

trait CanReplicatePage
{
    protected function replicatePageAction(Actions\Page\ReplicatePageAction|Actions\Table\ReplicatePageAction $action, Schema $schema): mixed
    {
        $result = $action->process(function (Page $record, array $data) use ($action, $schema): void {
            $rawState = RawState::array($schema->getRawState());
            $data['translations'] = is_array($rawState['translations'] ?? null) ? $rawState['translations'] : [];
            $data['translations'] = $this->translationsAsSaved($schema, $record, $data['translations']);

            // The copy's languages are created from this data, not through the form's own relationship.
            $data = TranslationsRepeater::withoutUnwritten($schema, $data);

            $removeExtras = ['slug_auto_update_disabled'];
            foreach (array_keys($data['translations']) as $key) {
                foreach ($removeExtras as $removeExtra) {
                    unset($data['translations'][$key][$removeExtra]);
                }
            }

            try {
                // One transaction for the copy and what extenders add to it, so a failure leaves nothing.
                // It takes its turn before it reads anything: a page added meanwhile would stop it halfway.
                $action->replica = PageTreeLock::run($record->getConnection(), function () use ($record, $data): Page {
                    $copy = ReplicatePageAction::run($record, $data);

                    foreach ($this->pageCopyExtenders() as $extender) {
                        $extender->copied($record, $copy, $data);
                    }

                    return $copy;
                });
            } catch (PageUrlCollisionException $pageUrlCollisionException) {
                foreach ($data['translations'] as $key => $translation) {
                    if ((int) $translation['language_id'] !== $pageUrlCollisionException->languageId) {
                        continue;
                    }

                    $slugLabel = __('capell-admin::form.slug');

                    throw ValidationException::withMessages([
                        $schema->getStatePath() . '.translations.' . $key . '.meta.slug' => __('validation.unique', ['attribute' => $slugLabel]),
                    ]);
                }

                throw $pageUrlCollisionException;
            }
        });

        try {
            return $result;
        } finally {
            $action->success();
        }
    }

    /**
     * The copy starts as a draft (see ReplicatePageAction) and the notification says what that means for this person.
     */
    protected function replicatePageSuccessTitle(): string
    {
        $replica = $this->getReplica();
        $visibleFrom = $replica?->getAttribute('visible_from');

        if (! $replica instanceof Model || ! $visibleFrom instanceof DateTimeInterface || ! PagePublishSentinel::isDraftValue($visibleFrom)) {
            return (string) __('capell-admin::message.replicate_success', ['name' => $this->getRecordTitle()]);
        }

        $actor = auth()->user();

        return $actor instanceof Authenticatable && PageReviewGuard::mayPublish($actor, $replica)
            ? (string) __('capell-admin::message.replicate_success_draft_unpublished')
            : (string) __('capell-admin::message.replicate_success_draft');
    }

    protected function replicaEditUrl(Page $replica): string
    {
        $type = $replica->blueprint()->first();
        $configuredResource = $type instanceof Blueprint ? ($type->admin['resource'] ?? null) : null;
        $resourceClass = AdminSurfaceLookup::resource(ResourceEnum::Page, $configuredResource);

        if ($resourceClass === '0') {
            $resourceClass = PageResource::class;
        }

        return $resourceClass::getUrl('edit', ['record' => $replica]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function replicatePageFillForm(Actions\Page\ReplicatePageAction|Actions\Table\ReplicatePageAction $action, Page $record): array
    {
        $data = $record->only($record->getFillable());

        $defaults = resolve(ReplicatePageAction::class)->getDefaults($record);
        $data['name'] = $defaults['name'];

        if ($action->mutateRecordDataUsing instanceof Closure) {
            $data = $action->evaluate($action->mutateRecordDataUsing, ['data' => $data]);
        }

        $data['translations'] = $defaults['translations'];

        return $data;
    }

    protected function replicatePageSchema(Schema $schema, Page $record): Schema
    {
        $configurator = resolve(ConfiguratorResolver::class)->resolveForRecord(
            $record,
            ConfiguratorTypeEnum::Page,
            DefaultPageConfigurator::getKey(),
        );

        $schema = $configurator::configure(
            $schema->operation('replicate'),
            new ConfiguratorContextData(target: ConfiguratorTypeEnum::Page, operation: 'replicate'),
        );

        $added = [];
        foreach ($this->pageCopyExtenders() as $extender) {
            array_push($added, ...$extender->fields($record));
        }

        return $added === [] ? $schema : $schema->components([...$added, ...$schema->getComponents(withHidden: true)]);
    }

    /** The window is filled from the page, so an extender's own fields still need their defaults. */
    protected function replicatePageAfterFormFilled(Page $record): void
    {
        $livewire = $this->getLivewire();
        $name = $livewire instanceof HasActions ? $livewire->getMountedActionSchemaName() : null;
        $schema = $name !== null && $livewire instanceof HasSchemas ? $livewire->getSchema($name) : null;

        if (! $schema instanceof Schema) {
            return;
        }

        $added = 0;
        foreach ($this->pageCopyExtenders() as $extender) {
            $added += count($extender->fields($record));
        }

        foreach (array_slice($schema->getComponents(withActions: false, withHidden: true), 0, $added) as $component) {
            if ($component instanceof Component) {
                $defaults = [];
                $component->hydrateState($defaults, shouldApplyStateCasts: false);
            }
        }
    }

    /** @return list<PageCopyFormExtender> */
    private function pageCopyExtenders(): array
    {
        $extenders = [];
        foreach (app()->tagged(PageCopyFormExtender::TAG) as $extender) {
            if ($extender instanceof PageCopyFormExtender) {
                $extenders[] = $extender;
            }
        }

        return $extenders;
    }

    /**
     * The languages as Save would store them. The raw form state holds a text editor's document, not the text,
     * but it also holds what the form does not show, so it stays underneath what the fields write.
     *
     * @param  array<array-key, mixed>  $rows
     * @return array<array-key, mixed>
     */
    private function translationsAsSaved(Schema $schema, Page $original, array $rows): array
    {
        foreach (TranslationsRepeater::inForm($schema)?->getItems() ?? [] as $key => $item) {
            $written = $item->getState(shouldCallHooksBefore: false);
            $row = is_array($rows[$key] ?? null) ? $rows[$key] : [];

            // A page type without a body has no editor to write the text, so the stored text is copied.
            if (! array_key_exists('content', $written) && is_array($row['content'] ?? null)) {
                $row['content'] = $original->translations()->where('language_id', $row['language_id'] ?? null)->first()?->content;
            }

            // A hidden twin of a field, as a package's edit-only section has, makes Filament write null for the
            // one that is shown. A field the person emptied is empty in the raw state too, so it stays empty.
            $meta = array_filter((array) ($written['meta'] ?? []), fn (mixed $value): bool => $value !== null);
            $row = [...$row, ...$written, 'meta' => [...(array) ($row['meta'] ?? []), ...$meta]];
            $stored = $original->translations()->where('language_id', $row['language_id'] ?? null)->first();
            $rows[$key] = $this->withTextEditorsAsSaved($item, $row, $stored);
        }

        return $rows;
    }

    /**
     * A field the copy window does not show writes nothing above, so its editor's document is still there.
     * Nobody changed it, so it gets the text the original stores, as Save leaves it. Where the original holds
     * no such text, the editor says what Save would store.
     *
     * @param  array<array-key, mixed>  $row
     * @return array<array-key, mixed>
     */
    private function withTextEditorsAsSaved(Schema $item, array $row, ?Translation $original): array
    {
        foreach ($item->getFlatComponents(withActions: false, withHidden: true) as $field) {
            $statePath = $field instanceof RichEditor ? $field->getStatePath() : null;

            if ($statePath === null) {
                continue;
            }

            $path = Str::after($statePath, $item->getStatePath() . '.');

            if (! is_array(data_get($row, $path))) {
                continue;
            }

            $stored = data_get($original, $path);

            data_set($row, $path, is_string($stored) && StoredHtmlDocument::fromStored($stored) === null ? $stored : $field->getState());
        }

        return $row;
    }
}
