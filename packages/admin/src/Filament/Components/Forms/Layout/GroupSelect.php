<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Layout;

use Capell\Admin\Filament\Concerns\OmitsRequiredDescriptionWhenFilled;
use Capell\Core\Enums\LayoutGroupEnum;
use Capell\Core\Models\Layout;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Support\Enums\Width;
use Illuminate\Validation\Rules\Unique;

class GroupSelect extends Select
{
    use OmitsRequiredDescriptionWhenFilled;

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-admin::form.group'))
            ->native()
            ->options(function (?string $state): array {
                $options = SiteAccess::current()->layoutGroups();

                if (is_string($state) && $state !== '' && ! isset($options[$state])) {
                    $options[$state] = $state;
                }

                return $options;
            })
            ->selectablePlaceholder(false)
            ->default(LayoutGroupEnum::Default->value)
            ->afterStateHydrated(function (Select $component, ?string $state): void {
                if (blank($state)) {
                    $component->state(LayoutGroupEnum::Default->value);
                }
            })
            ->required()
            ->createOptionForm(fn (): array => [
                TextInput::make('group')
                    ->hiddenLabel()
                    ->autofocus()
                    ->rules(['required', 'lowercase', 'alpha_dash:ascii'])
                    ->unique(table: Layout::class, modifyRuleUsing: fn (Unique $rule): Unique => $rule->withoutTrashed())
                    ->extraAlpineAttributes(function (TextInput $component): array {
                        $statePath = json_encode($component->getStatePath(true), JSON_THROW_ON_ERROR);
                        $handler = <<<'JS'
                            $event.target.value = String($event.target.value.toLowerCase())
                                .normalize('NFKD')
                                .replace(/[\u0300-\u036f]/g, '')
                                .trim()
                                .toLowerCase()
                                .replace(/[^a-z0-9 -]/g, '')
                                .replace(/\s+/g, '-')
                                .replace(/-+/g, '-');
                            $wire.$set(__STATE_PATH__, $event.target.value)
                        JS;

                        return [
                            'x-on:keyup' => str_replace('__STATE_PATH__', $statePath, $handler),
                        ];
                    }),
            ])
            ->createOptionAction(
                fn (Action $action): Action => $action
                    ->modalHeading(__('capell-admin::heading.add_group'))
                    ->modalWidth(Width::ScreenLarge)
                    ->successNotificationTitle(
                        fn (Action $action): string => __(
                            'capell-admin::notification.created_successfully',
                            ['name' => __('capell-admin::generic.group')],
                        ),
                    )
                    ->after(function (Action $action): void {
                        $action->success();
                    }),
            )
            ->createOptionUsing(function (Select $component, array $data): string|int {
                $group = $data['group'];
                $options = $component->getOptions();
                if ($group && ! isset($options[$group])) {
                    $options[$group] = $group;
                }

                $component->options($options);
                $component->state($group);

                return $group;
            });
    }
}
