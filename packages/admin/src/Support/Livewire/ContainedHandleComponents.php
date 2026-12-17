<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Livewire;

use Livewire\Drawer\Utils;
use Livewire\Mechanisms\HandleComponents\HandleComponents;
use Override;
use Throwable;

/**
 * Livewire's component handler, with one change: a widget whose render() throws, including
 * from getViewData(), gets its failed-state view instead of failing the whole request.
 */
final class ContainedHandleComponents extends HandleComponents
{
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
