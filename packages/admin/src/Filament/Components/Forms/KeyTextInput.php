<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms;

use Filament\Forms\Components\TextInput;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Override;

class KeyTextInput extends TextInput
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-admin::form.key'))
            ->hiddenLabel(fn (string $operation, ?Model $record): bool => ! NameKeyGroup::makesNew($operation, $record))
            ->prefix(function (self $component, string $operation, ?Model $record): ?string {
                if (NameKeyGroup::makesNew($operation, $record)) {
                    return null;
                }

                $label = $component->getLabel();

                return $label instanceof Htmlable ? $label->toHtml() : (string) $label;
            })
            ->helperText(fn (string $operation, ?Model $record): ?string => NameKeyGroup::makesNew($operation, $record)
                ? null
                : (string) __('capell-admin::generic.key_change_warning'))
            ->placeholder(__('capell-admin::generic.key_placeholder'))
            ->alphaDash()
            ->required()
            ->maxLength(128);
    }

    public static function getDefaultName(): ?string
    {
        return 'key';
    }
}
