<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Page;

use Capell\Admin\Enums\PageUrlTypeEnum;
use Capell\Core\Models\PageUrl;
use Filament\Forms\Components\Radio;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;

class UrlTypeRadio
{
    public static function make(string $name): Radio
    {
        return Radio::make($name)
            ->label(__('capell-admin::form.type'))
            ->columnSpanFull()
            ->default('default')
            ->afterStateHydrated(function (Radio $component, ?string $state): void {
                if ($state === null) {
                    $component->state('default');
                }
            })
            ->dehydrateStateUsing(fn (string $state): ?string => $state === 'default' ? null : $state)
            // Redirects are for people who manage them; Filament refuses a value that is not offered.
            ->options(fn (): array => Gate::allows('createRedirect', PageUrl::class)
                ? PageUrlTypeEnum::options()
                : Arr::except(PageUrlTypeEnum::options(), PageUrlTypeEnum::Redirect->value))
            ->descriptions([
                'alias' => __('capell-admin::generic.page_url_alias_info'),
                'redirect' => __('capell-admin::generic.page_url_redirect_info'),
            ]);
    }
}
