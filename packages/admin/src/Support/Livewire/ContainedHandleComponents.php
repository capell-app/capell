<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Livewire;

use Livewire\Drawer\Utils;
use Livewire\Mechanisms\HandleComponents\HandleComponents;
use Override;
use Throwable;

/**
 * Livewire's component handler, with two changes. A widget whose render() throws, including
 * from getViewData(), gets its failed-state view instead of failing the whole request. A save
 * the database stopped because of another one is tried again, or explained; see StoppedSave.
 */
final class ContainedHandleComponents extends HandleComponents
{
    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $updates
     * @param  array<int, mixed>  $calls
     * @return array<int, mixed>
     */
    #[Override]
    public function update($snapshot, $updates, $calls)
    {
        return WaitBeforeChanging::during(fn (): array => StoppedSave::handle(
            fn (array $calls): array => parent::update($snapshot, $updates, $calls),
            is_array($calls) ? $calls : [],
        ));
    }

    /**
     * @return array<int, mixed>
     */
    #[Override]
    protected function getView(mixed $component)
    {
        if (ContainWidgetRenderFailure::hasFailed($component)) {
            return [view('capell-admin::widgets.failed'), Utils::getPublicPropertiesDefinedOnSubclass($component)];
        }

        try {
            return ContainWidgetRenderFailure::whileRendering(fn (): mixed => parent::getView($component));
        } catch (Throwable $throwable) {
            throw_unless(ContainWidgetRenderFailure::fail($component, $throwable), $throwable);

            return [view('capell-admin::widgets.failed'), Utils::getPublicPropertiesDefinedOnSubclass($component)];
        }
    }
}
