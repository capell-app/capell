<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Actions\Concerns;

use Capell\Admin\Actions\ReplicatePageAction;
use Capell\Admin\Data\Configurators\ConfiguratorContextData;
use Capell\Admin\Enums\ConfiguratorTypeEnum;
use Capell\Admin\Filament\Actions;
use Capell\Admin\Filament\Components\Forms\Page\TranslationsRepeater;
use Capell\Admin\Filament\Configurators\Pages\DefaultPageConfigurator;
use Capell\Admin\Support\Configurators\ConfiguratorResolver;
use Capell\Admin\Support\Filament\RawState;
use Capell\Admin\Support\Pages\PagePublishSentinel;
use Capell\Core\Exceptions\PageUrlCollisionException;
use Capell\Core\Models\Page;
use Closure;
use DateTimeInterface;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;

trait CanReplicatePage
{
    protected function replicatePageAction(Actions\Page\ReplicatePageAction|Actions\Table\ReplicatePageAction $action, Schema $schema): mixed
    {
        $result = $action->process(function (Page $record, array $data) use ($action, $schema): void {
            $rawState = RawState::array($schema->getRawState());
            $data['translations'] = is_array($rawState['translations'] ?? null) ? $rawState['translations'] : [];

            // The copy's languages are created from this data, not through the form's own relationship.
            $data = TranslationsRepeater::withoutUnwritten($schema, $data);

            $removeExtras = ['slug_auto_update_disabled'];
            foreach (array_keys($data['translations']) as $key) {
                foreach ($removeExtras as $removeExtra) {
                    unset($data['translations'][$key][$removeExtra]);
                }
            }

            try {
                $action->replica = ReplicatePageAction::run($record, $data);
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
     * A copy made by someone whose changes to a live page need review starts as a draft
     * (see ReplicatePageAction), and the notification says so.
     */
    protected function replicatePageSuccessTitle(): string
    {
        $replica = $this->getReplica();
        $visibleFrom = $replica?->getAttribute('visible_from');

        return $visibleFrom instanceof DateTimeInterface && PagePublishSentinel::isDraftValue($visibleFrom)
            ? (string) __('capell-admin::message.replicate_success_draft')
            : (string) __('capell-admin::message.replicate_success', ['name' => $this->getRecordTitle()]);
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

        return $configurator::configure(
            $schema->operation('replicate'),
            new ConfiguratorContextData(target: ConfiguratorTypeEnum::Page, operation: 'replicate'),
        );
    }
}
